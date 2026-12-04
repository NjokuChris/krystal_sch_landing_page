<?php

test('registration screen can be rendered', function () {
    $response = $this->get('/register');

    $response->assertStatus(200);
});

test('new users are automatically logged in and redirected to organisation setup', function () {
    $response = $this->post('/register', [
        'name' => 'Test User',
        'email' => 'test@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
    ]);

    $this->assertAuthenticated();
    $response->assertRedirect(route('organisation.create'));
});

test('selected plan from landing page carries over through registration to onboarding', function () {
    $response = $this->post('/register', [
        'name' => 'Principal Ada',
        'email' => 'ada@school.edu.ng',
        'password' => 'password',
        'password_confirmation' => 'password',
        'plan' => 'premium',
    ]);

    $this->assertAuthenticated();
    $response->assertRedirect(route('organisation.create', ['plan' => 'premium']));
});
