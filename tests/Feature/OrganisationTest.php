<?php

use App\Models\Organisation;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Support\Facades\Http;

test('guests are redirected to login when visiting organisation create', function () {
    $this->get(route('organisation.create'))->assertRedirect('/login');
});

test('users without organisation can view create organisation wizard', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(route('organisation.create'))
        ->assertOk();
});

test('users with organisation are redirected to dashboard from organisation create', function () {
    $user = User::factory()->create();
    Organisation::create([
        'user_id' => $user->id,
        'school_name' => 'Existing School',
        'school_type' => 'secondary',
        'plan' => 'premium',
        'billing_cycle' => 'yearly',
    ]);

    $this->actingAs($user)
        ->get(route('organisation.create'))
        ->assertRedirect(route('dashboard'));
});

test('users can create an organisation with pay later and are redirected to dashboard', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user)->post(route('organisation.store'), [
        'school_name'    => 'Krystal High School',
        'subdomain'      => 'krystal-high',
        'school_type'    => 'secondary',
        'plan'           => 'standard',
        'billing_cycle'  => 'termly',
        'payment_method' => 'pay_later',
        'student_count'  => 250,
        'phone'          => '+2348012345678',
        'city'           => 'Lagos',
        'state'          => 'Lagos',
    ]);

    $response->assertRedirect(route('dashboard'));

    $this->assertDatabaseHas('organisations', [
        'user_id'        => $user->id,
        'school_name'    => 'Krystal High School',
        'subdomain'      => 'krystal-high',
        'payment_method' => 'pay_later',
        'plan'           => 'standard',
        'status'         => 'active',
    ]);

    $this->assertDatabaseHas('payments', [
        'user_id'  => $user->id,
        'provider' => Payment::PROVIDER_PAY_LATER,
        'status'   => Payment::STATUS_UNPAID,
        'amount'   => 125000.00, // 250 * 500
    ]);

    $this->assertDatabaseHas('activity_logs', [
        'event' => 'organisation_created',
        'user_id' => $user->id,
    ]);
});

test('users selecting paystack during onboarding are redirected to paystack checkout', function () {
    config()->set('services.paystack.secret_key', 'sk_test_dummy_key');

    Http::fake([
        'https://api.paystack.co/transaction/initialize' => Http::response([
            'status'  => true,
            'message' => 'Authorization URL created',
            'data'    => [
                'authorization_url' => 'https://checkout.paystack.com/test-session',
                'access_code'       => 'acc_test_123',
                'reference'         => 'KRY-PAY-TEST',
            ],
        ], 200),
    ]);

    $user = User::factory()->create();

    $response = $this->actingAs($user)->post(route('organisation.store'), [
        'school_name'    => 'Krystal Academy',
        'subdomain'      => 'krystal-academy',
        'school_type'    => 'primary',
        'plan'           => 'premium',
        'billing_cycle'  => 'termly',
        'payment_method' => 'paystack',
        'student_count'  => 100,
    ]);

    $response->assertRedirect('https://checkout.paystack.com/test-session');

    $this->assertDatabaseHas('organisations', [
        'user_id' => $user->id,
        'status'  => 'pending_payment',
    ]);

    $this->assertDatabaseHas('payments', [
        'user_id'  => $user->id,
        'provider' => Payment::PROVIDER_PAYSTACK,
        'status'   => Payment::STATUS_PENDING,
        'amount'   => 100000.00,
    ]);
});

test('users cannot create duplicate organisations', function () {
    $user = User::factory()->create();
    Organisation::create([
        'user_id' => $user->id,
        'school_name' => 'Existing School',
        'school_type' => 'primary',
        'plan' => 'standard',
        'billing_cycle' => 'termly',
    ]);

    $response = $this->actingAs($user)->post(route('organisation.store'), [
        'school_name' => 'Second School',
        'school_type' => 'secondary',
        'plan' => 'premium',
        'billing_cycle' => 'yearly',
    ]);

    $response->assertRedirect(route('dashboard'));
    expect(Organisation::where('user_id', $user->id)->count())->toBe(1);
});

test('users can enroll with a custom domain and combined nursery primary secondary school type', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user)->post(route('organisation.store'), [
        'school_name'    => 'Orbit Stars Montessori School',
        'domain_type'    => 'custom',
        'custom_domain'  => 'https://portal.orbitstars.edu.ng/',
        'school_type'    => 'nursery_primary_secondary',
        'plan'           => 'standard',
        'billing_cycle'  => 'termly',
        'payment_method' => 'pay_later',
        'student_count'  => 150,
    ]);

    $response->assertRedirect(route('dashboard'));

    $this->assertDatabaseHas('organisations', [
        'user_id'       => $user->id,
        'school_name'   => 'Orbit Stars Montessori School',
        'custom_domain' => 'portal.orbitstars.edu.ng',
        'school_type'   => 'nursery_primary_secondary',
    ]);
});
