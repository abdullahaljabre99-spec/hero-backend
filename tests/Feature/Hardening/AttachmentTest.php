<?php

use App\Application\Actions\Leave\SubmitLeaveRequestAction;
use App\Domain\Attachment\Models\RequestAttachment;
use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\Identity\Models\User;
use App\Domain\Leave\Exceptions\LeaveValidationException;
use App\Domain\Leave\Models\LeaveRequest;
use App\Domain\Leave\Models\LeaveType;
use App\Domain\Leave\Services\LeaveBalanceService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

require_once __DIR__.'/../SelfService/SelfServiceTestHelpers.php';

uses(RefreshDatabase::class);

/*
 * F-11 — secure attachment lifecycle: upload (type/size validated against the content, server-generated
 * key, private disk) -> claim by id -> authorized download. Clients can never supply a path.
 */

beforeEach(fn () => Storage::fake('hr_private'));

function pdf(string $name = 'certificate.pdf'): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF");
}

function f11Company(array $permissions = ['leave.requests.create', 'leave.requests.view']): array
{
    $company = Company::factory()->create();
    $user = actingUser();
    joinCompanyWith($user, $company, $permissions);

    return [$company, $user];
}

function f11LeaveSetup(Company $company, Employee $employee, bool $requiresAttachment = true): LeaveType
{
    defineLeaveWorkflow($company);
    $type = LeaveType::factory()->create(['company_id' => $company->id, 'attachment_required' => $requiresAttachment]);
    $svc = app(LeaveBalanceService::class);
    $svc->grantEntitlement($svc->findOrCreateAccount($company->id, $employee->id, $type->id, now()->year), 20);

    return $type;
}

function f11Submit(Company $company, Employee $employee, LeaveType $type, array $extra = [])
{
    return test()->postJson("/api/companies/{$company->id}/leave-requests", array_merge([
        'employee_id' => $employee->id, 'leave_type_id' => $type->id,
        'start_date' => now()->year.'-11-10', 'end_date' => now()->year.'-11-11',
    ], $extra));
}

/* ---------------------------------------------------------------- upload validation */

it('stores a valid upload on the private disk under a server-generated key and exposes no path', function () {
    [$company] = f11Company();

    $response = $this->post("/api/companies/{$company->id}/attachments", ['file' => pdf('../../etc/passwd.pdf')], ['Accept' => 'application/json'])->assertStatus(201);

    $row = RequestAttachment::firstOrFail();
    expect($row->storage_key)->toStartWith($company->id.'/')->and($row->storage_key)->toEndWith('.pdf')
        ->and($row->storage_key)->not->toContain('passwd')
        ->and($row->original_name)->not->toContain('/')
        ->and($row->mime_type)->toBe('application/pdf')
        ->and($row->attachable_type)->toBeNull();
    Storage::disk('hr_private')->assertExists($row->storage_key);

    $json = json_encode($response->json());
    expect($json)->not->toContain($row->storage_key)->and($json)->not->toContain('storage_key')->and($json)->not->toContain('hr_private');
    expect(config('filesystems.disks.hr_private.url'))->toBeNull();
});

it('rejects a missing file', function () {
    [$company] = f11Company();

    $this->postJson("/api/companies/{$company->id}/attachments", [])->assertStatus(422)->assertJsonValidationErrors(['file']);
});

it('rejects a disallowed type and a spoofed extension (content is what counts)', function () {
    [$company] = f11Company();

    $this->post("/api/companies/{$company->id}/attachments", ['file' => UploadedFile::fake()->createWithContent('run.exe', 'MZ binary')], ['Accept' => 'application/json'])->assertStatus(422);
    $this->post("/api/companies/{$company->id}/attachments", ['file' => UploadedFile::fake()->createWithContent('fake.pdf', "<?php echo 'x';")], ['Accept' => 'application/json'])->assertStatus(422);

    expect(RequestAttachment::count())->toBe(0)->and(Storage::disk('hr_private')->allFiles())->toBe([]);
});

it('rejects an oversized file', function () {
    [$company] = f11Company();
    config(['attachments.max_kb' => 10]);

    $big = UploadedFile::fake()->createWithContent('big.pdf', "%PDF-1.4\n".str_repeat('A', 20 * 1024));
    $this->post("/api/companies/{$company->id}/attachments", ['file' => $big], ['Accept' => 'application/json'])->assertStatus(422);

    expect(RequestAttachment::count())->toBe(0);
});

it('accepts a real PNG image', function () {
    [$company] = f11Company();

    $this->post("/api/companies/{$company->id}/attachments", ['file' => UploadedFile::fake()->image('scan.png', 20, 20)], ['Accept' => 'application/json'])->assertStatus(201);
});

it('denies uploads to a company member without any request-creating permission', function () {
    $company = Company::factory()->create();
    joinCompany(actingUser(), $company);

    $this->post("/api/companies/{$company->id}/attachments", ['file' => pdf()], ['Accept' => 'application/json'])->assertStatus(403);
    expect(RequestAttachment::count())->toBe(0);
});

/* ---------------------------------------------------------------- required attachment on leave */

it('does not let a client-supplied path satisfy a required leave attachment', function () {
    [$company] = f11Company();
    $employee = Employee::factory()->for($company)->create(['status' => 'active']);
    $type = f11LeaveSetup($company, $employee);

    f11Submit($company, $employee, $type, ['attachment_path' => '/var/www/storage/anything.pdf'])
        ->assertStatus(422)->assertJsonPath('error', 'missing_mandatory_attachment');
    f11Submit($company, $employee, $type, ['attachment_id' => 999999])->assertStatus(422)->assertJsonPath('error', 'invalid_attachment');

    expect(LeaveRequest::count())->toBe(0);
});

it('accepts a required leave attachment only as a verified upload and binds it to the request', function () {
    [$company] = f11Company();
    $employee = Employee::factory()->for($company)->create(['status' => 'active']);
    $type = f11LeaveSetup($company, $employee);
    $id = $this->post("/api/companies/{$company->id}/attachments", ['file' => pdf()], ['Accept' => 'application/json'])->json('data.id');

    $leaveId = f11Submit($company, $employee, $type, ['attachment_id' => $id])->assertStatus(201)->json('data.id');

    $attachment = RequestAttachment::findOrFail($id);
    expect($attachment->attachable_type)->toBe(LeaveRequest::class)->and($attachment->attachable_id)->toBe($leaveId)
        ->and($attachment->owner_employee_id)->toBe($employee->id)
        ->and(LeaveRequest::find($leaveId)->attachment_path)->toBeNull();

    // the same file cannot be reused by a second request
    f11Submit($company, $employee, $type, ['attachment_id' => $id, 'start_date' => now()->year.'-12-01', 'end_date' => now()->year.'-12-01'])
        ->assertStatus(422)->assertJsonPath('error', 'invalid_attachment');
});

it('refuses an attachment uploaded by someone else or in another company', function () {
    [$company, $me] = f11Company();
    $employee = Employee::factory()->for($company)->create(['status' => 'active']);
    $type = f11LeaveSetup($company, $employee);

    $colleague = User::factory()->create(['company_id' => $company->id]);
    $theirs = RequestAttachment::create(['uuid' => (string) Str::uuid(), 'company_id' => $company->id, 'uploaded_by_user_id' => $colleague->id,
        'disk' => 'hr_private', 'storage_key' => $company->id.'/x.pdf', 'original_name' => 'x.pdf', 'mime_type' => 'application/pdf', 'size_bytes' => 10, 'sha256' => str_repeat('a', 64)]);
    Storage::disk('hr_private')->put($theirs->storage_key, 'x');

    f11Submit($company, $employee, $type, ['attachment_id' => $theirs->id])->assertStatus(422)->assertJsonPath('error', 'invalid_attachment');

    $otherCompany = Company::factory()->create();
    $foreignUser = User::factory()->create(['company_id' => $otherCompany->id]);
    $foreign = RequestAttachment::create(['uuid' => (string) Str::uuid(), 'company_id' => $otherCompany->id, 'uploaded_by_user_id' => $me->id,
        'disk' => 'hr_private', 'storage_key' => $otherCompany->id.'/y.pdf', 'original_name' => 'y.pdf', 'mime_type' => 'application/pdf', 'size_bytes' => 10, 'sha256' => str_repeat('b', 64)]);
    Storage::disk('hr_private')->put($foreign->storage_key, 'y');

    f11Submit($company, $employee, $type, ['attachment_id' => $foreign->id])->assertStatus(422)->assertJsonPath('error', 'invalid_attachment');
    expect($foreignUser->id)->not->toBeNull();
});

it('keeps the legacy action argument from satisfying the requirement', function () {
    $company = Company::factory()->create();
    $employee = Employee::factory()->for($company)->create(['status' => 'active']);
    $type = f11LeaveSetup($company, $employee);
    $user = User::factory()->create(['company_id' => $company->id]);

    expect(fn () => app(SubmitLeaveRequestAction::class)->execute(
        companyId: $company->id, employeeId: $employee->id, leaveTypeId: $type->id,
        startDate: Carbon::parse(now()->year.'-11-10'), endDate: Carbon::parse(now()->year.'-11-10'),
        halfDayStart: false, halfDayEnd: false, reason: null, attachmentPath: 'whatever.pdf', submittedByUserId: $user->id,
    ))->toThrow(LeaveValidationException::class);
});

/* ---------------------------------------------------------------- download authorization */

function f11Attached(Company $company, $uploader, Employee $employee): array
{
    $attachment = RequestAttachment::create(['uuid' => (string) Str::uuid(), 'company_id' => $company->id, 'uploaded_by_user_id' => $uploader->id,
        'owner_employee_id' => $employee->id, 'disk' => 'hr_private', 'storage_key' => $company->id.'/doc.pdf', 'original_name' => 'doc.pdf',
        'mime_type' => 'application/pdf', 'size_bytes' => 12, 'sha256' => str_repeat('c', 64)]);
    Storage::disk('hr_private')->put($attachment->storage_key, '%PDF-1.4 hello');
    $type = LeaveType::factory()->create(['company_id' => $company->id]);
    $leave = LeaveRequest::factory()->create(['company_id' => $company->id, 'employee_id' => $employee->id, 'leave_type_id' => $type->id]);
    $attachment->forceFill(['attachable_type' => LeaveRequest::class, 'attachable_id' => $leave->id, 'attached_at' => now()])->save();

    return [$attachment, $leave];
}

it('lets the uploader and a holder of the request view permission download, with safe headers', function () {
    [$company, $uploader] = f11Company(['leave.requests.create']);
    $employee = Employee::factory()->for($company)->create();
    [$attachment] = f11Attached($company, $uploader, $employee);

    $response = $this->get("/api/companies/{$company->id}/attachments/{$attachment->id}/download")->assertOk();
    expect($response->headers->get('Cache-Control'))->toContain('no-store')->and($response->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($response->headers->get('Content-Disposition'))->toContain('attachment')->and($response->headers->get('Content-Disposition'))->not->toContain('doc.pdf');

    $viewer = actingUser();
    joinCompanyWith($viewer, $company, ['leave.requests.view']);
    $this->get("/api/companies/{$company->id}/attachments/{$attachment->id}/download")->assertOk();
});

it('denies download to a company member without the view permission', function () {
    [$company, $uploader] = f11Company(['leave.requests.create']);
    $employee = Employee::factory()->for($company)->create();
    [$attachment] = f11Attached($company, $uploader, $employee);

    $other = actingUser();
    joinCompany($other, $company);
    $this->get("/api/companies/{$company->id}/attachments/{$attachment->id}/download")->assertStatus(403);

    $withOther = actingUser();
    joinCompanyWith($withOther, $company, ['overtime.assignments.view', 'employees.view']);
    $this->get("/api/companies/{$company->id}/attachments/{$attachment->id}/download")->assertStatus(403);
});

it('denies cross-company download through either company route', function () {
    [$companyA, $uploader] = f11Company(['leave.requests.create']);
    $employee = Employee::factory()->for($companyA)->create();
    [$attachment] = f11Attached($companyA, $uploader, $employee);

    $companyB = Company::factory()->create();
    $spy = actingUser();
    joinCompanyWith($spy, $companyB, ['leave.requests.view', 'leave.requests.create']);

    $this->get("/api/companies/{$companyB->id}/attachments/{$attachment->id}/download")->assertStatus(403);
    $this->get("/api/companies/{$companyA->id}/attachments/{$attachment->id}/download")->assertStatus(403);
});

it('hides an unattached upload from everyone except its uploader', function () {
    [$company, $uploader] = f11Company(['leave.requests.create', 'leave.requests.view']);
    $id = $this->post("/api/companies/{$company->id}/attachments", ['file' => pdf()], ['Accept' => 'application/json'])->json('data.id');

    $admin = actingUser();
    joinCompanyWith($admin, $company, ['leave.requests.view']);
    $this->get("/api/companies/{$company->id}/attachments/{$id}/download")->assertStatus(403);
});

/* ---------------------------------------------------------------- self-service */

it('lets an employee upload and attach a document for their own leave and download only their own', function () {
    $company = Company::factory()->create();
    $me = lcEmployee($company);
    $colleague = lcEmployee($company);
    $type = f11LeaveSetup($company, $me);
    ssActor($company, null, $me);

    $id = $this->post(ssUrl('attachments'), ['file' => pdf()], ['Accept' => 'application/json'])->assertStatus(201)->json('data.id');
    $this->postJson(ssUrl('leave-requests'), [
        'leave_type_id' => $type->id, 'start_date' => now()->year.'-11-10', 'end_date' => now()->year.'-11-11', 'attachment_id' => $id,
    ])->assertCreated();
    $this->get(ssUrl("attachments/{$id}/download"))->assertOk();

    ssActor($company, null, $colleague);
    $this->get(ssUrl("attachments/{$id}/download"))->assertStatus(404);
});

it('rejects a self-service leave that sends only a path for a required attachment', function () {
    $company = Company::factory()->create();
    $me = lcEmployee($company);
    $type = f11LeaveSetup($company, $me);
    ssActor($company, null, $me);

    $this->postJson(ssUrl('leave-requests'), [
        'leave_type_id' => $type->id, 'start_date' => now()->year.'-11-10', 'end_date' => now()->year.'-11-11', 'attachment_path' => 'C:\\secret.pdf',
    ])->assertStatus(422)->assertJsonPath('error', 'missing_mandatory_attachment');
});
