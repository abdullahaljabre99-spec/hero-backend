<?php

namespace App\Http\Controllers\Api;

use App\Application\Actions\Company\CreateCompanyAction;
use App\Application\Services\Audit\AuditLogger;
use App\Application\Services\Tenancy\CompanyAccessGuard;
use App\Domain\Company\Models\Company;
use App\Http\Controllers\Controller;
use App\Http\Requests\Company\StoreCompanyRequest;
use App\Http\Requests\Company\UpdateCompanyRequest;
use App\Http\Resources\CompanyResource;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class CompanyController extends Controller
{
    public function index(Request $request, CompanyAccessGuard $guard)
    {
        $this->authorize('viewAny', Company::class);
        $filters = $request->validate([
            'search' => ['sometimes', 'string', 'max:100'],
            'status' => ['sometimes', Rule::in(['active', 'inactive'])],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $user = $request->user();

        // Non-platform users only ever see their own company.
        return CompanyResource::collection(
            Company::query()->with('settings')
                ->withCount('users')
                ->when(! $guard->isPlatformUser($user), fn ($q) => $q->where('id', $user->company_id))
                ->when(isset($filters['search']), function ($query) use ($filters): void {
                    $search = '%'.$filters['search'].'%';
                    $query->where(function ($query) use ($search): void {
                        $query->where('name', 'like', $search)
                            ->orWhere('code', 'like', $search);
                    });
                })
                ->when(isset($filters['status']), fn ($query) => $query->where('status', $filters['status']))
                ->orderBy('name')
                ->paginate($filters['per_page'] ?? 25)
                ->withQueryString()
        );
    }

    public function store(StoreCompanyRequest $request, CreateCompanyAction $action)
    {
        $this->authorize('create', Company::class);

        $company = $action->execute($request->validated());

        return CompanyResource::make($company)
            ->response()
            ->setStatusCode(201);
    }

    public function show(Company $company)
    {
        $this->authorize('view', $company);

        return CompanyResource::make($company->load('settings')->loadCount('users'));
    }

    public function update(UpdateCompanyRequest $request, Company $company)
    {
        $this->authorize('update', $company);

        $data = $request->validated();

        // Activating/deactivating a tenant is a platform operation: `company.manage` is not enough.
        if (array_key_exists('status', $data) && $data['status'] !== $company->status) {
            $this->authorize('updateStatus', $company);
        }

        $company->update($data);

        return CompanyResource::make($company->fresh('settings'));
    }

    public function destroy(Request $request, Company $company, AuditLogger $logger)
    {
        $this->authorize('delete', $company);

        if ($company->subscriptions()->exists()) {
            throw new ConflictHttpException('لا يمكن حذف شركة مرتبطة باشتراكات. قم بإلغاء الاشتراك أولاً أو استخدم التعطيل في حال وجود فواتير أو سجلات مالية.');
        }

        if ($company->invoices()->exists() || $company->payments()->exists()) {
            throw new ConflictHttpException('لا يمكن حذف شركة لها فواتير أو مدفوعات؛ استخدم تعطيل الشركة حفاظاً على السجل المالي.');
        }

        DB::transaction(function () use ($company, $logger): void {
            $snapshot = $company->only(['id', 'name', 'code', 'status']);

            $company->users()->update(['company_id' => null]);
            $company->delete();

            $logger->record(
                'platform.company.deleted',
                'company',
                (int) $snapshot['id'],
                null,
                $snapshot,
                null,
            );
        });

        return response()->noContent();
    }
}
