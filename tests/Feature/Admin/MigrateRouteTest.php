<?php

declare(strict_types=1);

use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Artisan;

/*
 * /admin/migrate runs the pending migrations from the browser. It changes the
 * database for everyone, so it is an administrator's and nobody else's.
 */

beforeEach(function () {
    $this->seed(RoleSeeder::class);
});

function panelUser(string $role): User
{
    $user = User::factory()->create();
    $user->assignRole($role);

    return $user;
}

it('runs migrate with --force for an administrator and shows the output', function () {
    Artisan::shouldReceive('call')->once()->with('migrate', ['--force' => true])->andReturn(0);
    Artisan::shouldReceive('output')->once()->andReturn("Nothing to migrate.\n");

    $this->actingAs(panelUser('admin'))
        ->get(route('admin.migrate'))
        ->assertOk()
        ->assertHeader('Content-Type', 'text/plain; charset=UTF-8')
        ->assertSee('Nothing to migrate.');
});

it('answers 500 with the reason when a migration fails', function () {
    Artisan::shouldReceive('call')->once()->andThrow(new RuntimeException('table already exists'));

    $this->actingAs(panelUser('admin'))
        ->get(route('admin.migrate'))
        ->assertStatus(500)
        ->assertSee('table already exists');
});

it('refuses a content editor', function () {
    Artisan::shouldReceive('call')->never();

    $this->actingAs(panelUser('content_editor'))
        ->get(route('admin.migrate'))
        ->assertForbidden();
});

it('sends a guest to the login page', function () {
    Artisan::shouldReceive('call')->never();

    $this->get(route('admin.migrate'))->assertRedirect(route('admin.login'));
});
