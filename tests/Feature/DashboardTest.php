<?php

use App\Models\ActivityLog;
use App\Models\Organisation;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

test('guests are redirected to the login page', function () {
    $this->get('/dashboard')->assertRedirect('/login');
});

test('authenticated users without organisation are redirected to organisation create', function () {
    $user = User::factory()->create();

    $this->actingAs($user);

    $this->get('/dashboard')->assertRedirect(route('organisation.create'));
});

test('authenticated school clients only see their own school dashboard and never other users logins or registrations', function () {
    $otherUser = User::factory()->create([
        'name'  => 'Other Client',
        'email' => 'other-client@example.com',
    ]);

    ActivityLog::record(
        event: 'login',
        description: 'Other Client logged in.',
        userId: $otherUser->id,
    );

    $user = User::factory()->create();
    Organisation::create([
        'user_id'       => $user->id,
        'school_name'   => 'Test School',
        'subdomain'     => 'test-school',
        'school_type'   => 'primary',
        'plan'          => 'standard',
        'billing_cycle' => 'termly',
    ]);

    $this->actingAs($user)
        ->get('/dashboard')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('dashboard')
            ->where('isAdminView', false)
            ->where('stats', null)
            ->has('recentLogins', 0)
            ->has('recentRegistrations', 0)
            ->where('schoolSummary.school_name', 'Test School')
        )
        ->assertDontSee('other-client@example.com');
});

test('authenticated admin users can visit the dashboard and see platform overview', function () {
    $user = User::factory()->create(['is_admin' => true]);

    $this->actingAs($user)
        ->get('/dashboard')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('dashboard')
            ->where('isAdminView', true)
            ->has('stats')
            ->has('recentRegistrations')
        );
});
