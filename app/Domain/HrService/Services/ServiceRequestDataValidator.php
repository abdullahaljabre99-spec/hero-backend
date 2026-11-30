<?php

namespace App\Domain\HrService\Services;

use App\Domain\HrService\Enums\ServiceFieldType;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Validates submitted service data against the field definitions snapshotted on
 * the request. Only keys the company defined are accepted (no arbitrary
 * client-supplied keys are stored); required-ness is enforced at submission, so
 * a draft may be saved partially.
 */
class ServiceRequestDataValidator
{
    /**
     * @param  list<array<string, mixed>>  $schema
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public function validate(array $schema, array $data, bool $enforceRequired): array
    {
        $rules = [];
        $labels = [];

        foreach ($schema as $field) {
            $key = (string) $field['key'];
            $labels["data.{$key}"] = (string) ($field['label'] ?? $key);
            $required = $enforceRequired && (bool) ($field['required'] ?? false);

            $rules["data.{$key}"] = array_merge(
                [$required ? 'required' : 'nullable'],
                $this->typeRules($field),
            );
        }

        $unknown = array_diff(array_keys($data), array_map(fn ($f) => (string) $f['key'], $schema));
        if ($unknown !== []) {
            throw ValidationException::withMessages(
                ['data' => ['Unknown service fields: '.implode(', ', $unknown).'.']],
            );
        }

        $validator = Validator::make(['data' => $data], $rules, [], $labels);
        $validator->validate();

        $known = [];
        foreach ($schema as $field) {
            $key = (string) $field['key'];
            if (array_key_exists($key, $data)) {
                $known[$key] = $data[$key];
            }
        }

        return $known;
    }

    /**
     * @param  array<string, mixed>  $field
     * @return list<mixed>
     */
    private function typeRules(array $field): array
    {
        $type = ServiceFieldType::tryFrom((string) ($field['type'] ?? '')) ?? ServiceFieldType::String;

        return match ($type) {
            ServiceFieldType::String => ['string', 'max:255'],
            ServiceFieldType::Text => ['string', 'max:5000'],
            ServiceFieldType::Number => ['numeric'],
            ServiceFieldType::Integer => ['integer'],
            ServiceFieldType::Date => ['date'],
            ServiceFieldType::Boolean => ['boolean'],
            ServiceFieldType::Select => [Rule::in($field['options'] ?? [])],
        };
    }
}
