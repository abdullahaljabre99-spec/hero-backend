<?php

namespace Tests\Support;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Laravel\Sanctum\Sanctum;

/**
 * The exact `User` model namespace (and how it links to `company_id`/
 * `employee_id`) was not supplied as source in this chat's evidence — only
 * referenced conceptually (DECISIONS.md: "User::hasRole()/User::hasPermission()
 * centralized on the model"). This helper resolves the most likely
 * candidates defensively rather than hard-coding a guess that would make
 * every Leave feature test fail with a class-not-found error if wrong.
 *
 * If neither candidate exists in the real repository, replace
 * CANDIDATE_USER_CLASSES with the actual FQCN — a one-line fix, isolated to
 * this file, that does not touch any domain/application code.
 */
class LeaveTestSupport
{
    private const CANDIDATE_USER_CLASSES = [
        \App\Domain\Identity\Models\User::class,
        User::class,
    ];

    public static function resolveUserClass(): string
    {
        foreach (self::CANDIDATE_USER_CLASSES as $class) {
            if (class_exists($class)) {
                return $class;
            }
        }

        throw new \RuntimeException(
            'No known User model class found. Update Tests\\Support\\LeaveTestSupport::CANDIDATE_USER_CLASSES '.
            'with the real User model FQCN for this repository.'
        );
    }

    public static function actingAsUserForCompany(int $companyId, array $attributes = []): Model
    {
        $userClass = self::resolveUserClass();

        /** @var Model $user */
        $user = $userClass::factory()->create(array_merge(['company_id' => $companyId], $attributes));

        Sanctum::actingAs($user);

        return $user;
    }
}
