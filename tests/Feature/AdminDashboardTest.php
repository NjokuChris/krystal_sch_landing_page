<?php

use App\Models\Organisation;
use App\Models\User;

test('non-admin users cannot access admin dashboard', function () {
    $user = User::factory()->create(['is_admin' => false]);

    $this->actingAs($user)
        ->get('/admin')
        ->assertForbidden();
});

test('admin users can access admin dashboard overview', function () {
    $admin = User::factory()->create(['is_admin' => true]);

    $this->actingAs($admin)
        ->get('/admin')
        ->assertOk();
});

test('admin users can access users management', function () {
    $admin = User::factory()->create(['is_admin' => true]);

    $this->actingAs($admin)
        ->get('/admin/users')
        ->assertOk();
});

test('admin users can access demo requests', function () {
    $admin = User::factory()->create(['is_admin' => true]);

    $this->actingAs($admin)
        ->get('/admin/demo-requests')
        ->assertOk();
});

test('admin users can access activity log', function () {
    $admin = User::factory()->create(['is_admin' => true]);

    $this->actingAs($admin)
        ->get('/admin/activity-log')
        ->assertOk();
});

test('admin users can view and manage enrolled schools', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    $owner = User::factory()->create(['is_admin' => false]);

    $org = Organisation::create([
        'user_id'       => $owner->id,
        'school_name'   => 'Orbit Stars Montessori School',
        'subdomain'     => 'orbit-stars',
        'school_type'   => 'nursery_primary_secondary',
        'plan'          => 'standard',
        'billing_cycle' => 'termly',
        'status'        => 'pending_payment',
    ]);

    // Non-admin blocked
    $this->actingAs($owner)->get('/admin/schools')->assertForbidden();

    // Admin views list
    $this->actingAs($admin)->get('/admin/schools')->assertOk();

    // Admin updates status
    $this->actingAs($admin)
        ->patch("/admin/schools/{$org->id}/status", ['status' => 'active'])
        ->assertRedirect();

    expect($org->fresh()->status)->toBe('active');

    // Admin edits school details
    $this->actingAs($admin)
        ->patch("/admin/schools/{$org->id}", [
            'school_name'   => 'Orbit Stars Montessori',
            'subdomain'     => 'orbit-stars',
            'custom_domain' => 'portal.orbitstars.edu.ng',
            'plan'          => 'premium',
            'billing_cycle' => 'yearly',
            'student_count' => 300,
            'status'        => 'active',
        ])
        ->assertRedirect();

    $org->refresh();
    expect($org->plan)->toBe('premium')
        ->and($org->custom_domain)->toBe('portal.orbitstars.edu.ng')
        ->and($org->student_count)->toBe(300);
});

