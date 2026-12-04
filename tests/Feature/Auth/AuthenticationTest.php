<?php

use App\Models\User;

test('login screen can be rendered', function () {
    $response = $this->get('/login');

    $response->assertStatus(200);
});

test('users without organisation are redirected to organisation create after login', function () {
    $user = User::factory()->create(['is_admin' => false]);

    $response = $this->post('/login', [
        'email' => $user->email,
        'password' => 'password',
    ]);

    $this->assertAuthenticated();
    $response->assertRedirect(route('organisation.create'));
});

test('admin users are redirected to admin dashboard after login', function () {
    $admin = User::factory()->create(['is_admin' => true]);

    $response = $this->post('/login', [
        'email' => $admin->email,
        'password' => 'password',
    ]);

    $this->assertAuthenticated();
    $response->assertRedirect(route('admin.dashboard', absolute: false));
});

test('users with organisation are redirected to dashboard after login', function () {
    $user = User::factory()->create();
    \App\Models\Organisation::create([
        'user_id' => $user->id,
        'school_name' => 'Test School',
        'school_type' => 'primary',
        'plan' => 'standard',
        'billing_cycle' => 'termly',
    ]);

    $response = $this->post('/login', [
        'email' => $user->email,
        'password' => 'password',
    ]);

    $this->assertAuthenticated();
    $response->assertRedirect(route('dashboard', absolute: false));
});

test('users can not authenticate with invalid password', function () {
    $user = User::factory()->create();

    $this->post('/login', [
        'email' => $user->email,
        'password' => 'wrong-password',
    ]);

    $this->assertGuest();
});

test('users can logout', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user)->post('/logout');

    $this->assertGuest();
    $response->assertRedirect('/');
});
