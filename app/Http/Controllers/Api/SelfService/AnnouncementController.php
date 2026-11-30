<?php

namespace App\Http\Controllers\Api\SelfService;

use App\Application\Actions\Notification\PublishAnnouncementAction;
use App\Domain\Company\Models\Company;
use App\Domain\Notification\Models\Announcement;
use App\Http\Controllers\Api\SelfService\Concerns\ResolvesSelfService;
use App\Http\Controllers\Controller;
use App\Http\Requests\SelfService\PublishAnnouncementRequest;
use App\Http\Resources\AnnouncementResource;
use Illuminate\Http\JsonResponse;

class AnnouncementController extends Controller
{
    use ResolvesSelfService;

    public function index(Company $company): JsonResponse
    {
        $this->authorize('viewAny', [Announcement::class, $company]);

        return AnnouncementResource::collection(
            Announcement::forCompany($company->id)->orderByDesc('id')->paginate($this->perPage())
        )->response();
    }

    public function show(Company $company, int $announcement): JsonResponse
    {
        $model = Announcement::forCompany($company->id)->with('audiences')->findOrFail($announcement);
        $this->authorize('view', $model);

        return (new AnnouncementResource($model))->response();
    }

    public function store(PublishAnnouncementRequest $request, Company $company, PublishAnnouncementAction $action): JsonResponse
    {
        $this->authorize('create', [Announcement::class, $company]);

        $d = $request->validated();
        $announcement = $action->execute(
            $company->id, $d['title'], $d['body'], $d['audience_type'] === 'all',
            [
                'branch_ids' => $d['branch_ids'] ?? [], 'department_ids' => $d['department_ids'] ?? [],
                'section_ids' => $d['section_ids'] ?? [], 'employee_ids' => $d['employee_ids'] ?? [],
            ],
            $request->user()->id,
        );

        return (new AnnouncementResource($announcement->load('audiences')))->response()->setStatusCode(201);
    }
}
