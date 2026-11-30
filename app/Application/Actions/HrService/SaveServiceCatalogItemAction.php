<?php

namespace App\Application\Actions\HrService;

use App\Domain\HrService\Models\ServiceCatalogItem;
use Illuminate\Support\Facades\DB;

/**
 * Creates/updates a company-defined catalog item. The code is immutable after
 * creation; requests already filed keep their own snapshot, so editing the
 * definition never rewrites history. Items are deactivated, never deleted.
 */
class SaveServiceCatalogItemAction
{
    /**
     * @param  array<string, mixed>  $data  validated input (no company/ownership keys)
     */
    public function create(int $companyId, array $data, int $actorUserId): ServiceCatalogItem
    {
        return DB::transaction(fn () => ServiceCatalogItem::create([
            'company_id' => $companyId,
            'code' => $data['code'],
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'fields_schema' => $this->normalizeSchema($data['fields_schema'] ?? []),
            'attachment_policy' => $data['attachment_policy'] ?? 'none',
            'responsible_department_id' => $data['responsible_department_id'] ?? null,
            'sla_hours' => $data['sla_hours'] ?? null,
            'workflow_definition_id' => $data['workflow_definition_id'] ?? null,
            'is_active' => $data['is_active'] ?? true,
            'created_by_user_id' => $actorUserId,
        ])->fresh());
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(ServiceCatalogItem $item, array $data): ServiceCatalogItem
    {
        return DB::transaction(function () use ($item, $data) {
            $locked = ServiceCatalogItem::withoutGlobalScopes()
                ->where('company_id', $item->company_id)
                ->lockForUpdate()
                ->findOrFail($item->id);

            $attributes = array_intersect_key($data, array_flip([
                'name', 'description', 'attachment_policy', 'responsible_department_id', 'sla_hours', 'workflow_definition_id', 'is_active',
            ]));

            if (array_key_exists('fields_schema', $data)) {
                $attributes['fields_schema'] = $this->normalizeSchema($data['fields_schema'] ?? []);
            }

            $locked->fill($attributes)->save();

            return $locked->fresh();
        });
    }

    /**
     * @param  list<array<string, mixed>>  $schema
     * @return list<array<string, mixed>>
     */
    private function normalizeSchema(array $schema): array
    {
        return array_values(array_map(fn (array $field) => array_filter([
            'key' => $field['key'],
            'label' => $field['label'],
            'type' => $field['type'],
            'required' => (bool) ($field['required'] ?? false),
            'options' => $field['type'] === 'select' ? array_values($field['options'] ?? []) : null,
        ], fn ($v) => $v !== null), $schema));
    }
}
