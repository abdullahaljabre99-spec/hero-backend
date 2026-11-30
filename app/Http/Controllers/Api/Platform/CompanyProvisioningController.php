<?php

namespace App\Http\Controllers\Api\Platform;

use App\Application\Actions\Platform\ProvisionCompanyAction;
use App\Domain\Company\Models\Company;
use App\Http\Controllers\Controller;
use App\Http\Requests\Platform\ProvisionCompanyRequest;
use App\Http\Resources\CompanyResource;

/**
 * Not public: requires an authenticated user holding the platform permission
 * `platform.companies.provision`. The initial password is never returned.
 */
class CompanyProvisioningController extends Controller
{
    public function store(ProvisionCompanyRequest $request, ProvisionCompanyAction $action)
    {
        $this->authorize('provision', Company::class);

        $result = $action->execute($request->validated('company'), $request->validated('admin'), $request->user()->id);

        return response()->json([
            'data' => [
                'company' => CompanyResource::make($result['company'])->resolve($request),
                'first_admin' => [
                    'id' => $result['admin']->id,
                    'name' => $result['admin']->name,
                    'email' => $result['admin']->email,
                    'phone' => $result['admin']->phone,
                    'address' => $result['admin']->address,
                ],
                'role' => ['id' => $result['role']->id, 'code' => $result['role']->code],
            ],
        ], 201);
    }
}
