<?php

use App\Domain\Company\Models\Company;
use App\Domain\Lifecycle\Models\DocumentType;
use App\Domain\Lifecycle\Models\EmployeeDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;

require_once __DIR__.'/LifecycleTestHelpers.php';

uses(RefreshDatabase::class);

beforeEach(fn () => $this->travelTo('2026-03-15'));

function docPayload(int $employeeId, int $typeId, array $overrides = []): array
{
    return $overrides + [
        'employee_id' => $employeeId,
        'document_type_id' => $typeId,
        'number' => 'P-1234567',
        'issue_date' => '2025-01-10',
        'expiry_date' => '2030-01-10',
        'file_reference' => 'docs/passport-1.pdf',
        'notes' => 'scanned copy',
    ];
}

test('document types are company-configurable and unique per company only', function () {
    $company = Company::factory()->create();
    $other = Company::factory()->create();
    lcUser($company, ['document_types.manage']);
    DocumentType::factory()->create(['company_id' => $other->id, 'code' => 'residency']);

    $this->postJson(lcUrl($company, 'document-types'), ['code' => 'residency', 'name' => 'Residency Permit', 'requires_expiry_date' => true, 'expiry_warning_days' => 45])
        ->assertStatus(201)->assertJsonPath('data.requires_expiry_date', true)->assertJsonPath('data.expiry_warning_days', 45);

    // Same code again in the same company is refused.
    $this->postJson(lcUrl($company, 'document-types'), ['code' => 'residency', 'name' => 'Dup'])->assertStatus(422);

    // A company defines whatever catalogue it wants.
    $this->postJson(lcUrl($company, 'document-types'), ['code' => 'forklift_license', 'name' => 'Forklift License'])->assertStatus(201);

    expect(DocumentType::where('company_id', $company->id)->count())->toBe(2);
});

test('a document type can be updated and deactivated but never removed, and inactive types are refused', function () {
    $company = Company::factory()->create();
    lcUser($company, ['document_types.manage', 'employee_documents.manage']);
    $type = DocumentType::factory()->create(['company_id' => $company->id]);
    $employee = lcEmployee($company);

    $this->putJson(lcUrl($company, "document-types/{$type->id}"), ['name' => 'Passport (renamed)', 'is_active' => false])
        ->assertStatus(200)->assertJsonPath('data.is_active', false);

    $this->postJson(lcUrl($company, 'employee-documents'), docPayload($employee->id, $type->id))
        ->assertStatus(409)->assertJsonPath('error', 'document_type_inactive');

    $this->getJson(lcUrl($company, 'document-types?is_active=0'))->assertJsonCount(1, 'data');
    $this->deleteJson(lcUrl($company, "document-types/{$type->id}"))->assertStatus(405);
});

test('an employee document is created with number, dates, file reference and notes', function () {
    $company = Company::factory()->create();
    lcUser($company, ['employee_documents.manage']);
    $employee = lcEmployee($company);
    $type = DocumentType::factory()->create(['company_id' => $company->id]);

    $this->postJson(lcUrl($company, 'employee-documents'), docPayload($employee->id, $type->id))
        ->assertStatus(201)
        ->assertJsonPath('data.status', 'active')
        ->assertJsonPath('data.number', 'P-1234567')
        ->assertJsonPath('data.issue_date', '2025-01-10')
        ->assertJsonPath('data.expiry_date', '2030-01-10')
        ->assertJsonPath('data.file_reference', 'docs/passport-1.pdf');
});

test('a type that requires an expiry date refuses a document without one, and dates must be ordered', function () {
    $company = Company::factory()->create();
    lcUser($company, ['employee_documents.manage']);
    $employee = lcEmployee($company);
    $type = DocumentType::factory()->create(['company_id' => $company->id, 'requires_expiry_date' => true]);

    $this->postJson(lcUrl($company, 'employee-documents'), docPayload($employee->id, $type->id, ['expiry_date' => null]))
        ->assertStatus(422)->assertJsonPath('error', 'document_expiry_required');

    $this->postJson(lcUrl($company, 'employee-documents'), docPayload($employee->id, $type->id, ['issue_date' => '2026-01-01', 'expiry_date' => '2025-01-01']))
        ->assertStatus(422)->assertJsonPath('error', 'document_invalid_dates');
});

test('a document without an expiry requirement may omit the expiry date', function () {
    $company = Company::factory()->create();
    lcUser($company, ['employee_documents.manage']);
    $employee = lcEmployee($company);
    $type = DocumentType::factory()->create(['company_id' => $company->id, 'requires_expiry_date' => false]);

    $this->postJson(lcUrl($company, 'employee-documents'), docPayload($employee->id, $type->id, ['expiry_date' => null]))->assertStatus(201);
});

test('an active document may only have file reference and notes updated; number and dates are immutable', function () {
    $company = Company::factory()->create();
    lcUser($company, ['employee_documents.manage']);
    $doc = EmployeeDocument::factory()->create(['company_id' => $company->id, 'number' => 'ORIG-1']);

    $this->patchJson(lcUrl($company, "employee-documents/{$doc->id}"), [
        'notes' => 'rescanned', 'file_reference' => 'docs/new.pdf', 'number' => 'CHANGED', 'expiry_date' => '2099-01-01',
    ])->assertStatus(200)->assertJsonPath('data.notes', 'rescanned');

    $fresh = $doc->fresh();
    expect($fresh->number)->toBe('ORIG-1')->and($fresh->expiry_date->toDateString())->toBe('2027-01-01')->and($fresh->file_reference)->toBe('docs/new.pdf');
});

test('replacing a document keeps the previous version as history and links the new one', function () {
    $company = Company::factory()->create();
    lcUser($company, ['employee_documents.manage']);
    $doc = EmployeeDocument::factory()->create(['company_id' => $company->id, 'number' => 'OLD-1']);

    $response = $this->postJson(lcUrl($company, "employee-documents/{$doc->id}/replace"), [
        'number' => 'NEW-2', 'issue_date' => '2026-03-01', 'expiry_date' => '2031-03-01',
    ])->assertStatus(201)->assertJsonPath('data.number', 'NEW-2')->assertJsonPath('data.status', 'active');

    $old = $doc->fresh();
    expect($old->status->value)->toBe('replaced')
        ->and($old->number)->toBe('OLD-1')
        ->and($old->replaced_by_document_id)->toBe($response->json('data.id'))
        ->and(EmployeeDocument::where('employee_id', $doc->employee_id)->count())->toBe(2);

    $this->patchJson(lcUrl($company, "employee-documents/{$doc->id}"), ['notes' => 'x'])->assertStatus(409)->assertJsonPath('error', 'document_not_active');
    $this->postJson(lcUrl($company, "employee-documents/{$doc->id}/replace"), ['number' => 'X'])->assertStatus(409);
});

test('a document is expired only after its expiry date and stays as history', function () {
    $company = Company::factory()->create();
    lcUser($company, ['employee_documents.manage']);
    $valid = EmployeeDocument::factory()->create(['company_id' => $company->id, 'expiry_date' => '2026-12-31']);
    $lapsed = EmployeeDocument::factory()->create(['company_id' => $company->id, 'issue_date' => '2025-01-01', 'expiry_date' => '2026-03-01']);

    $this->postJson(lcUrl($company, "employee-documents/{$valid->id}/expire"))->assertStatus(409)->assertJsonPath('error', 'document_not_expirable');
    $this->postJson(lcUrl($company, "employee-documents/{$lapsed->id}/expire"))->assertStatus(200)->assertJsonPath('data.status', 'expired');

    expect(EmployeeDocument::find($lapsed->id))->not->toBeNull();
});

test('the document expiry sweep is idempotent, company-scoped and ignores documents without expiry', function () {
    $company = Company::factory()->create();
    $other = Company::factory()->create();
    lcUser($company, ['employee_documents.manage']);
    $due = EmployeeDocument::factory()->create(['company_id' => $company->id, 'issue_date' => '2025-01-01', 'expiry_date' => '2026-01-01']);
    $noExpiry = EmployeeDocument::factory()->create(['company_id' => $company->id, 'expiry_date' => null]);
    $foreign = EmployeeDocument::factory()->create(['company_id' => $other->id, 'issue_date' => '2025-01-01', 'expiry_date' => '2026-01-01']);

    $this->postJson(lcUrl($company, 'employee-documents/expire-due'))->assertJsonPath('data.expired_count', 1);
    $this->postJson(lcUrl($company, 'employee-documents/expire-due'))->assertJsonPath('data.expired_count', 0);

    expect($due->fresh()->status->value)->toBe('expired')->and($noExpiry->fresh()->status->value)->toBe('active')->and($foreign->fresh()->status->value)->toBe('active');
});

test('expiring documents use the configured window and report nothing when none is configured', function () {
    $company = Company::factory()->create();
    lcUser($company, ['employee_documents.manage', 'lifecycle_settings.manage']);
    $soon = EmployeeDocument::factory()->create(['company_id' => $company->id, 'issue_date' => '2025-01-01', 'expiry_date' => '2026-04-10']);
    EmployeeDocument::factory()->create(['company_id' => $company->id, 'expiry_date' => '2029-01-01']);

    $this->getJson(lcUrl($company, 'employee-documents?expiring=1'))->assertJsonCount(0, 'data');

    $this->putJson(lcUrl($company, 'lifecycle-settings'), ['document_expiry_warning_days' => 30])->assertStatus(200);
    $this->getJson(lcUrl($company, 'employee-documents?expiring=1'))->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $soon->id);
});

test('employee documents are tenant-isolated', function () {
    $company = Company::factory()->create();
    $other = Company::factory()->create();
    lcUser($company, ['employee_documents.manage', 'employee_documents.view']);
    $ownEmployee = lcEmployee($company);
    $ownType = DocumentType::factory()->create(['company_id' => $company->id]);
    $foreignEmployee = lcEmployee($other);
    $foreignType = DocumentType::factory()->create(['company_id' => $other->id]);
    $foreignDoc = EmployeeDocument::factory()->create(['company_id' => $other->id]);

    $this->postJson(lcUrl($company, 'employee-documents'), docPayload($foreignEmployee->id, $ownType->id))->assertStatus(422);
    $this->postJson(lcUrl($company, 'employee-documents'), docPayload($ownEmployee->id, $foreignType->id))->assertStatus(422);
    $this->getJson(lcUrl($company, "employee-documents/{$foreignDoc->id}"))->assertStatus(404);
    $this->patchJson(lcUrl($company, "employee-documents/{$foreignDoc->id}"), ['notes' => 'x'])->assertStatus(404);
    $this->putJson(lcUrl($company, "document-types/{$foreignType->id}"), ['name' => 'x'])->assertStatus(404);
    $this->getJson(lcUrl($company, 'employee-documents'))->assertJsonCount(0, 'data');
});

test('document endpoints require authentication and the right permission, and other companies\' users are refused', function () {
    $company = Company::factory()->create();
    $other = Company::factory()->create();
    $employee = lcEmployee($company);
    $type = DocumentType::factory()->create(['company_id' => $company->id]);
    $doc = EmployeeDocument::factory()->create(['company_id' => $company->id]);

    $this->getJson(lcUrl($company, 'employee-documents'))->assertStatus(401);

    lcUser($company, ['employee_documents.view']);
    $this->getJson(lcUrl($company, 'employee-documents'))->assertStatus(200);
    $this->getJson(lcUrl($company, 'document-types'))->assertStatus(200);
    $this->postJson(lcUrl($company, 'employee-documents'), docPayload($employee->id, $type->id))->assertStatus(403);
    $this->patchJson(lcUrl($company, "employee-documents/{$doc->id}"), ['notes' => 'x'])->assertStatus(403);
    $this->postJson(lcUrl($company, 'document-types'), ['code' => 'x', 'name' => 'x'])->assertStatus(403);

    lcUser($other, ['employee_documents.view', 'employee_documents.manage', 'document_types.manage']);
    $this->getJson(lcUrl($company, 'employee-documents'))->assertStatus(403);
    $this->getJson(lcUrl($company, 'document-types'))->assertStatus(403);
    $this->postJson(lcUrl($company, 'document-types'), ['code' => 'y', 'name' => 'y'])->assertStatus(403);
});
