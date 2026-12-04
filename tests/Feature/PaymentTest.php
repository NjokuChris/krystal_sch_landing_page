<?php

use App\Models\Organisation;
use App\Models\Payment;
use App\Models\User;
use App\Services\Payments\PricingCalculator;
use Illuminate\Support\Facades\Http;

function createUserWithOrg(array $orgOverrides = []): array
{
    $user = User::factory()->create();
    $org  = Organisation::create(array_merge([
        'user_id'        => $user->id,
        'school_name'    => 'St Louis College',
        'subdomain'      => 'st-louis',
        'school_type'    => 'secondary',
        'plan'           => 'standard',
        'billing_cycle'  => 'termly',
        'payment_method' => 'pay_later',
        'student_count'  => 200,
        'status'         => 'pending_payment',
    ], $orgOverrides));

    return [$user, $org];
}

test('pricing calculator computes termly, yearly discount, and enterprise quote accurately', function () {
    $calc = new PricingCalculator();

    $termly = $calc->calculate('standard', 'termly', 200);
    expect($termly['total'])->toBe(100000.0)
        ->and($termly['discount'])->toBe(0.0)
        ->and($termly['is_custom_quote'])->toBeFalse();

    // 200 * 1000 * 3 = 600,000; 10% discount = 60,000; total = 540,000
    $yearly = $calc->calculate('premium', 'yearly', 200);
    expect($yearly['subtotal'])->toBe(600000.0)
        ->and($yearly['discount'])->toBe(60000.0)
        ->and($yearly['total'])->toBe(540000.0);

    $enterprise = $calc->calculate('enterprise', 'yearly', 500);
    expect($enterprise['is_custom_quote'])->toBeTrue()
        ->and($enterprise['total'])->toBe(0.0);
});

test('paystack callback verifies transaction and activates organisation', function () {
    config()->set('services.paystack.secret_key', 'sk_test_paystack');

    [$user, $org] = createUserWithOrg();

    $payment = Payment::create([
        'user_id'         => $user->id,
        'organisation_id' => $org->id,
        'reference'       => 'KRY-PAY-VERIFY-1',
        'provider'        => Payment::PROVIDER_PAYSTACK,
        'plan'            => 'standard',
        'billing_cycle'   => 'termly',
        'student_count'   => 200,
        'amount'          => 100000.00,
        'currency'        => 'NGN',
        'status'          => Payment::STATUS_PENDING,
        'metadata'        => ['source' => 'onboarding'],
    ]);

    Http::fake([
        'https://api.paystack.co/transaction/verify/KRY-PAY-VERIFY-1' => Http::response([
            'status'  => true,
            'message' => 'Verification successful',
            'data'    => [
                'id'               => 987654321,
                'status'           => 'success',
                'reference'        => 'KRY-PAY-VERIFY-1',
                'amount'           => 10000000, // kobo
                'currency'         => 'NGN',
                'channel'          => 'card',
                'gateway_response' => 'Successful',
                'paid_at'          => now()->toISOString(),
            ],
        ], 200),
    ]);

    $response = $this->actingAs($user)
        ->get(route('payments.callback.paystack', ['reference' => 'KRY-PAY-VERIFY-1']));

    $response->assertRedirect(route('dashboard'))
        ->assertSessionHas('payment_success', true);

    expect($payment->fresh()->status)->toBe(Payment::STATUS_PAID)
        ->and($payment->fresh()->provider_reference)->toBe('987654321')
        ->and($org->fresh()->status)->toBe('active')
        ->and($org->fresh()->outstandingBalance())->toBe(0.0);
});

test('flutterwave checkout initializes from bills and callback verifies payment', function () {
    config()->set('services.flutterwave.secret_key', 'FLWSECK_TEST-dummy');

    [$user, $org] = createUserWithOrg();

    $invoice = Payment::create([
        'user_id'         => $user->id,
        'organisation_id' => $org->id,
        'reference'       => 'KRY-INV-FLW-1',
        'provider'        => Payment::PROVIDER_PAY_LATER,
        'plan'            => 'standard',
        'billing_cycle'   => 'termly',
        'student_count'   => 200,
        'amount'          => 100000.00,
        'currency'        => 'NGN',
        'status'          => Payment::STATUS_UNPAID,
    ]);

    Http::fake([
        'https://api.flutterwave.com/v3/payments' => Http::response([
            'status'  => 'success',
            'message' => 'Hosted Link',
            'data'    => [
                'link' => 'https://checkout.flutterwave.com/v3/hosted/pay/test-flw',
            ],
        ], 200),
    ]);

    $initResponse = $this->actingAs($user)->post(route('payments.initialize'), [
        'gateway'    => 'flutterwave',
        'payment_id' => $invoice->id,
    ]);

    $initResponse->assertRedirect('https://checkout.flutterwave.com/v3/hosted/pay/test-flw');

    $freshRef = $invoice->fresh()->reference;

    Http::fake([
        "https://api.flutterwave.com/v3/transactions/555111/verify" => Http::response([
            'status'  => 'success',
            'message' => 'Transaction fetched successfully',
            'data'    => [
                'id'                 => 555111,
                'tx_ref'             => $freshRef,
                'status'             => 'successful',
                'amount'             => 100000,
                'currency'           => 'NGN',
                'payment_type'       => 'card',
                'processor_response' => 'Approved',
                'created_at'         => now()->toISOString(),
            ],
        ], 200),
    ]);

    $callbackResponse = $this->actingAs($user)->get(route('payments.callback.flutterwave', [
        'tx_ref'         => $freshRef,
        'transaction_id' => '555111',
        'status'         => 'successful',
    ]));

    $callbackResponse->assertRedirect(route('bills'))
        ->assertSessionHas('payment_success', true);

    expect($invoice->fresh()->status)->toBe(Payment::STATUS_PAID)
        ->and($invoice->fresh()->provider)->toBe(Payment::PROVIDER_FLUTTERWAVE)
        ->and($org->fresh()->status)->toBe('active');
});

test('paystack webhook verifies signature and fulfills payment idempotently', function () {
    $secret = 'sk_test_webhook_secret';
    config()->set('services.paystack.secret_key', $secret);

    [$user, $org] = createUserWithOrg();

    $payment = Payment::create([
        'user_id'         => $user->id,
        'organisation_id' => $org->id,
        'reference'       => 'KRY-PAY-WH-1',
        'provider'        => Payment::PROVIDER_PAYSTACK,
        'plan'            => 'standard',
        'billing_cycle'   => 'termly',
        'student_count'   => 200,
        'amount'          => 100000.00,
        'currency'        => 'NGN',
        'status'          => Payment::STATUS_PENDING,
    ]);

    $payload = json_encode([
        'event' => 'charge.success',
        'data'  => [
            'id'        => 444222,
            'reference' => 'KRY-PAY-WH-1',
            'amount'    => 10000000,
            'currency'  => 'NGN',
            'channel'   => 'bank_transfer',
            'paid_at'   => now()->toISOString(),
        ],
    ]);

    // Invalid signature is rejected
    $this->call('POST', route('webhooks.paystack'), [], [], [], [
        'CONTENT_TYPE'             => 'application/json',
        'HTTP_X_PAYSTACK_SIGNATURE' => 'invalid-signature',
    ], $payload)->assertStatus(401);

    // Valid HMAC-SHA512 signature is accepted
    $validSig = hash_hmac('sha512', $payload, $secret);

    $this->call('POST', route('webhooks.paystack'), [], [], [], [
        'CONTENT_TYPE'             => 'application/json',
        'HTTP_X_PAYSTACK_SIGNATURE' => $validSig,
    ], $payload)->assertOk();

    expect($payment->fresh()->status)->toBe(Payment::STATUS_PAID)
        ->and($org->fresh()->status)->toBe('active');
});

test('flutterwave webhook verifies hash, re-verifies via api, and fulfills payment', function () {
    config()->set('services.flutterwave.secret_key', 'FLWSECK_TEST-secret');
    config()->set('services.flutterwave.secret_hash', 'my-flw-webhook-hash');

    [$user, $org] = createUserWithOrg();

    $payment = Payment::create([
        'user_id'         => $user->id,
        'organisation_id' => $org->id,
        'reference'       => 'KRY-PAY-FLW-WH-1',
        'provider'        => Payment::PROVIDER_FLUTTERWAVE,
        'plan'            => 'standard',
        'billing_cycle'   => 'termly',
        'student_count'   => 200,
        'amount'          => 100000.00,
        'currency'        => 'NGN',
        'status'          => Payment::STATUS_PENDING,
    ]);

    $body = [
        'event' => 'charge.completed',
        'data'  => [
            'id'     => 777888,
            'tx_ref' => 'KRY-PAY-FLW-WH-1',
            'status' => 'successful',
        ],
    ];

    // Wrong hash rejected
    $this->postJson(route('webhooks.flutterwave'), $body, [
        'verif-hash' => 'wrong-hash',
    ])->assertStatus(401);

    Http::fake([
        'https://api.flutterwave.com/v3/transactions/777888/verify' => Http::response([
            'status' => 'success',
            'data'   => [
                'id'           => 777888,
                'tx_ref'       => 'KRY-PAY-FLW-WH-1',
                'status'       => 'successful',
                'amount'       => 100000,
                'currency'     => 'NGN',
                'payment_type' => 'ussd',
                'created_at'   => now()->toISOString(),
            ],
        ], 200),
    ]);

    $this->postJson(route('webhooks.flutterwave'), $body, [
        'verif-hash' => 'my-flw-webhook-hash',
    ])->assertOk();

    expect($payment->fresh()->status)->toBe(Payment::STATUS_PAID)
        ->and($org->fresh()->status)->toBe('active');
});

test('school can submit bank transfer reference and admin can approve it', function () {
    [$user, $org] = createUserWithOrg(['status' => 'pending_verification']);
    $admin = User::factory()->create(['is_admin' => true]);

    $this->actingAs($user)->post(route('payments.bank-transfer'), [
        'transfer_reference' => 'NIP-99887766',
        'sender_name'        => 'St Louis Bursar',
    ])->assertRedirect(route('bills'));

    $payment = Payment::where('organisation_id', $org->id)->firstOrFail();

    expect($payment->status)->toBe(Payment::STATUS_PENDING_VERIFICATION)
        ->and($payment->provider_reference)->toBe('NIP-99887766');

    // Non-admin cannot approve
    $this->actingAs($user)
        ->post(route('admin.payments.approve', $payment))
        ->assertForbidden();

    // Admin approves
    $this->actingAs($admin)
        ->post(route('admin.payments.approve', $payment))
        ->assertRedirect();

    expect($payment->fresh()->status)->toBe(Payment::STATUS_PAID)
        ->and($org->fresh()->status)->toBe('active');
});
