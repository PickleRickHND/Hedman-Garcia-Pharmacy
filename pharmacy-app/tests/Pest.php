<?php

// Silenciar deprecations de PHP 8.5 sobre PDO::MYSQL_ATTR_SSL_CA
// provocadas por el config de Laravel framework. Solo en tests.
error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);

use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->beforeEach(function () {
        $this->seed(RoleSeeder::class);
    })
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Helpers
|--------------------------------------------------------------------------
*/

function createUserWithRole(string $role, array $attributes = []): User
{
    $user = User::factory()->create($attributes);
    $user->assignRole($role);

    return $user;
}

function loginAs(string $role): User
{
    $user = createUserWithRole($role);
    test()->actingAs($user);

    return $user;
}

/**
 * Autentica un usuario con el rol dado contra el guard de Sanctum
 * (para los tests de la API REST headless que consume Angular).
 */
function apiAs(string $role, array $attributes = []): User
{
    $user = createUserWithRole($role, $attributes);
    Sanctum::actingAs($user);

    return $user;
}

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});
