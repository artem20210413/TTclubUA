<?php

use App\Models\User;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'copywriter', 'guard_name' => 'web']);
});

it('ignores roles when a member updates their own profile', function () {
    $member = User::factory()->create();
    $this->actingAs($member);

    $this->postJson('/api/user', ['name' => 'Нове імʼя', 'roles' => ['admin']])
        ->assertStatus(200);

    $member->refresh();
    expect($member->name)->toBe('Нове імʼя')
        ->and($member->hasRole('admin'))->toBeFalse()
        ->and($member->roles)->toBeEmpty();
});

it('does not let an admin change roles through the own-profile endpoint', function () {
    $admin = User::factory()->create();
    $admin->assignRole('admin');
    $this->actingAs($admin);

    $this->postJson('/api/user', ['roles' => ['copywriter']])->assertStatus(200);

    $admin->refresh();
    expect($admin->hasRole('admin'))->toBeTrue()
        ->and($admin->hasRole('copywriter'))->toBeFalse();
});

it('forbids a non-admin from changing roles via the admin update endpoint', function () {
    $member = User::factory()->create();
    $this->actingAs($member);

    $this->postJson("/api/user/{$member->id}/update", ['roles' => ['admin']])
        ->assertStatus(403);

    expect($member->fresh()->hasRole('admin'))->toBeFalse();
});

it('rejects an unknown role on the admin update endpoint', function () {
    $admin = User::factory()->create();
    $admin->assignRole('admin');
    $this->actingAs($admin);

    $target = User::factory()->create();

    $this->postJson("/api/user/{$target->id}/update", ['roles' => ['superuser']])
        ->assertStatus(422)
        ->assertJsonValidationErrors('roles.0');
});

it('keeps the admin role when an admin edits their own roles', function () {
    $admin = User::factory()->create();
    $admin->assignRole('admin');
    $this->actingAs($admin);

    $this->postJson("/api/user/{$admin->id}/update", ['roles' => ['copywriter']])
        ->assertStatus(200);

    $admin->refresh();
    expect($admin->hasRole('admin'))->toBeTrue()
        ->and($admin->hasRole('copywriter'))->toBeTrue();
});
