<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Payment;
use App\Services\Payments\FlutterwaveService;
use App\Services\Payments\PaymentFulfillmentService;
use App\Services\Payments\PaystackService;
use App\Services\Payments\PricingCalculator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Throwable;

class PaymentController extends Controller
{
    public function __construct(
        private readonly PaystackService $paystack,
        private readonly FlutterwaveService $flutterwave,
        private readonly PricingCalculator $pricing,
        private readonly PaymentFulfillmentService $fulfillment,
    ) {}

    /**
     * Initialize a live Paystack or Flutterwave checkout session from /bills.
     */
    public function initialize(Request $request): SymfonyResponse
    {
        $validated = $request->validate([
            'gateway'       => ['required', 'string', 'in:paystack,flutterwave'],
            'payment_id'    => ['nullable', 'integer', 'exists:payments,id'],
            'plan'          => ['nullable', 'string', 'in:standard,premium,enterprise'],
            'billing_cycle' => ['nullable', 'string', 'in:termly,yearly'],
            'student_count' => ['nullable', 'integer', 'min:1'],
        ]);

        $user = $request->user();
        $org  = $user->organisation;

        if (! $org) {
            return redirect()->route('organisation.create')
                ->with('payment_error', 'Please set up your school organisation before making a payment.');
        }

        $gateway = $validated['gateway'];

        if ($gateway === Payment::PROVIDER_PAYSTACK && ! $this->paystack->isConfigured()) {
            return redirect()->route('bills')
                ->with('payment_error', 'Paystack is not configured yet. Add PAYSTACK_SECRET_KEY to your server environment.');
        }

        if ($gateway === Payment::PROVIDER_FLUTTERWAVE && ! $this->flutterwave->isConfigured()) {
            return redirect()->route('bills')
                ->with('payment_error', 'Flutterwave is not configured yet. Add FLW_SECRET_KEY to your server environment.');
        }

        if (! empty($validated['payment_id'])) {
            $payment = Payment::where('id', $validated['payment_id'])
                ->where('organisation_id', $org->id)
                ->firstOrFail();

            if ($payment->isPaid()) {
                return redirect()->route('bills')
                    ->with('status', 'This invoice has already been paid.');
            }

            if (! $payment->isPayableOnline()) {
                return redirect()->route('bills')
                    ->with('payment_error', 'This invoice cannot be paid online. Please contact support for custom Enterprise billing.');
            }

            // Generate a fresh reference on each online attempt so gateways never reject duplicates
            $payment->update([
                'reference' => Payment::generateReference(),
                'provider'  => $gateway,
                'status'    => Payment::STATUS_PENDING,
                'metadata'  => array_merge($payment->metadata ?? [], [
                    'source' => 'bills',
                ]),
            ]);
        } else {
            $plan         = $validated['plan'] ?? $org->plan;
            $billingCycle = $validated['billing_cycle'] ?? $org->billing_cycle;
            $studentCount = $validated['student_count'] ?? $org->student_count;
            $calc         = $this->pricing->calculate($plan, $billingCycle, $studentCount);

            if ($calc['is_custom_quote'] || $calc['total'] <= 0) {
                return redirect()->route('bills')
                    ->with('payment_error', 'Enterprise plans use custom invoicing. Please contact sales or request a quote.');
            }

            $payment = Payment::create([
                'user_id'         => $user->id,
                'organisation_id' => $org->id,
                'reference'       => Payment::generateReference(),
                'provider'        => $gateway,
                'plan'            => $plan,
                'billing_cycle'   => $billingCycle,
                'student_count'   => $calc['student_count'],
                'amount'          => $calc['total'],
                'currency'        => 'NGN',
                'status'          => Payment::STATUS_PENDING,
                'description'     => sprintf(
                    '%s Plan (%s) — %d students',
                    ucfirst($plan),
                    ucfirst($billingCycle),
                    $calc['student_count']
                ),
                'metadata'        => [
                    'source'   => 'bills',
                    'subtotal' => $calc['subtotal'],
                    'discount' => $calc['discount'],
                ],
            ]);
        }

        try {
            $payment->loadMissing('organisation');

            if ($gateway === Payment::PROVIDER_PAYSTACK) {
                $init = $this->paystack->initialize(
                    payment: $payment,
                    user: $user,
                    callbackUrl: route('payments.callback.paystack'),
                );
            } else {
                $init = $this->flutterwave->initialize(
                    payment: $payment,
                    user: $user,
                    redirectUrl: route('payments.callback.flutterwave'),
                );
            }

            return Inertia::location($init['authorization_url']);
        } catch (Throwable $e) {
            Log::error('Payment initialization failed', [
                'gateway'    => $gateway,
                'payment_id' => $payment->id,
                'error'      => $e->getMessage(),
            ]);

            return redirect()->route('bills')
                ->with('payment_error', $e->getMessage());
        }
    }

    /**
     * Handle redirect callback from Paystack checkout and verify the transaction server-side.
     */
    public function paystackCallback(Request $request): RedirectResponse
    {
        $reference = (string) ($request->query('reference') ?? $request->query('trxref') ?? '');

        if ($reference === '') {
            return redirect()->route('bills')
                ->with('payment_error', 'Missing Paystack transaction reference.');
        }

        $payment = Payment::with('organisation')->where('reference', $reference)->first();

        if (! $payment) {
            return redirect()->route('bills')
                ->with('payment_error', "Payment record not found for reference {$reference}.");
        }

        if ($payment->user_id !== $request->user()->id && ! $request->user()->is_admin) {
            abort(403);
        }

        $destination = ($payment->metadata['source'] ?? null) === 'onboarding' ? 'dashboard' : 'bills';

        if ($payment->isPaid()) {
            return redirect()->route($destination)
                ->with('payment_success', true)
                ->with('status', "Payment {$payment->reference} is already confirmed.");
        }

        try {
            $verification = $this->paystack->verify($reference);

            if (
                $verification['verified']
                && strtoupper($verification['currency']) === strtoupper($payment->currency)
                && $verification['amount'] + 0.01 >= $payment->amount
            ) {
                $this->fulfillment->markPaid(
                    payment: $payment,
                    providerReference: $verification['provider_reference'],
                    channel: $verification['channel'],
                    gatewayResponse: $verification['raw'],
                    paidAt: $verification['paid_at'],
                );

                return redirect()->route($destination)
                    ->with('payment_success', true)
                    ->with('status', sprintf(
                        'Paystack payment of ₦%s confirmed! Reference: %s',
                        number_format($payment->amount, 2),
                        $payment->reference
                    ));
            }

            $status = $verification['status'] === 'abandoned'
                ? Payment::STATUS_CANCELLED
                : Payment::STATUS_FAILED;

            $this->fulfillment->markFailed($payment, $status, $verification['raw']);

            return redirect()->route('bills')
                ->with('payment_error', 'Paystack payment was not completed: '.$verification['message']);
        } catch (Throwable $e) {
            Log::error('Paystack callback verification error', [
                'reference' => $reference,
                'error'     => $e->getMessage(),
            ]);

            return redirect()->route('bills')
                ->with('payment_error', 'Could not verify Paystack payment right now. If you were debited, your payment will confirm automatically via webhook.');
        }
    }

    /**
     * Handle redirect callback from Flutterwave checkout and verify the transaction server-side.
     */
    public function flutterwaveCallback(Request $request): RedirectResponse
    {
        $txRef         = (string) ($request->query('tx_ref') ?? '');
        $transactionId = $request->query('transaction_id') ? (string) $request->query('transaction_id') : null;
        $queryStatus   = strtolower((string) ($request->query('status') ?? ''));

        if ($txRef === '') {
            return redirect()->route('bills')
                ->with('payment_error', 'Missing Flutterwave transaction reference.');
        }

        $payment = Payment::with('organisation')->where('reference', $txRef)->first();

        if (! $payment) {
            return redirect()->route('bills')
                ->with('payment_error', "Payment record not found for reference {$txRef}.");
        }

        if ($payment->user_id !== $request->user()->id && ! $request->user()->is_admin) {
            abort(403);
        }

        $destination = ($payment->metadata['source'] ?? null) === 'onboarding' ? 'dashboard' : 'bills';

        if ($payment->isPaid()) {
            return redirect()->route($destination)
                ->with('payment_success', true)
                ->with('status', "Payment {$payment->reference} is already confirmed.");
        }

        if ($queryStatus === 'cancelled') {
            $this->fulfillment->markFailed($payment, Payment::STATUS_CANCELLED, ['query' => $request->query()]);

            return redirect()->route('bills')
                ->with('payment_error', 'Flutterwave payment was cancelled. You can retry anytime below.');
        }

        try {
            $verification = $this->flutterwave->verify($transactionId, $txRef);

            if (
                $verification['verified']
                && strtoupper($verification['currency']) === strtoupper($payment->currency)
                && $verification['amount'] + 0.01 >= $payment->amount
            ) {
                $this->fulfillment->markPaid(
                    payment: $payment,
                    providerReference: $verification['provider_reference'],
                    channel: $verification['channel'],
                    gatewayResponse: $verification['raw'],
                    paidAt: $verification['paid_at'],
                );

                return redirect()->route($destination)
                    ->with('payment_success', true)
                    ->with('status', sprintf(
                        'Flutterwave payment of ₦%s confirmed! Reference: %s',
                        number_format($payment->amount, 2),
                        $payment->reference
                    ));
            }

            $this->fulfillment->markFailed($payment, Payment::STATUS_FAILED, $verification['raw']);

            return redirect()->route('bills')
                ->with('payment_error', 'Flutterwave payment could not be verified: '.$verification['message']);
        } catch (Throwable $e) {
            Log::error('Flutterwave callback verification error', [
                'tx_ref' => $txRef,
                'error'  => $e->getMessage(),
            ]);

            return redirect()->route('bills')
                ->with('payment_error', 'Could not verify Flutterwave payment right now. If you were debited, your payment will confirm automatically via webhook.');
        }
    }

    /**
     * Record a direct bank transfer reference submitted by a school for admin verification.
     */
    public function submitBankTransfer(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'payment_id'         => ['nullable', 'integer', 'exists:payments,id'],
            'transfer_reference' => ['required', 'string', 'max:120'],
            'sender_name'        => ['nullable', 'string', 'max:120'],
        ]);

        $user = $request->user();
        $org  = $user->organisation;

        if (! $org) {
            return redirect()->route('organisation.create');
        }

        if (! empty($validated['payment_id'])) {
            $payment = Payment::where('id', $validated['payment_id'])
                ->where('organisation_id', $org->id)
                ->firstOrFail();

            if ($payment->isPaid()) {
                return redirect()->route('bills')->with('status', 'This invoice is already paid.');
            }

            $payment->update([
                'provider'           => Payment::PROVIDER_BANK_TRANSFER,
                'provider_reference' => $validated['transfer_reference'],
                'status'             => Payment::STATUS_PENDING_VERIFICATION,
                'channel'            => 'bank_transfer',
                'metadata'           => array_merge($payment->metadata ?? [], [
                    'sender_name'  => $validated['sender_name'] ?? $user->name,
                    'submitted_at' => now()->toISOString(),
                ]),
            ]);
        } else {
            $calc = $this->pricing->calculate($org->plan, $org->billing_cycle, $org->student_count);

            $payment = Payment::create([
                'user_id'            => $user->id,
                'organisation_id'    => $org->id,
                'reference'          => Payment::generateReference('KRY-TRF'),
                'provider'           => Payment::PROVIDER_BANK_TRANSFER,
                'provider_reference' => $validated['transfer_reference'],
                'plan'               => $org->plan,
                'billing_cycle'      => $org->billing_cycle,
                'student_count'      => $calc['student_count'],
                'amount'             => $calc['total'],
                'currency'           => 'NGN',
                'status'             => Payment::STATUS_PENDING_VERIFICATION,
                'channel'            => 'bank_transfer',
                'description'        => sprintf(
                    'Bank Transfer — %s Plan (%s)',
                    ucfirst($org->plan),
                    ucfirst($org->billing_cycle)
                ),
                'metadata'           => [
                    'sender_name'  => $validated['sender_name'] ?? $user->name,
                    'submitted_at' => now()->toISOString(),
                ],
            ]);
        }

        ActivityLog::record(
            event: 'payment_transfer_submitted',
            description: "{$user->name} submitted bank transfer ref {$validated['transfer_reference']} for {$org->school_name}.",
            userId: $user->id,
            subjectType: Payment::class,
            subjectId: $payment->id,
        );

        return redirect()->route('bills')
            ->with('status', 'Bank transfer reference submitted! Our team will verify and activate your subscription shortly.');
    }

    /**
     * Paystack webhook endpoint (CSRF-exempt).
     */
    public function paystackWebhook(Request $request): Response
    {
        $rawPayload = $request->getContent();
        $signature  = $request->header('x-paystack-signature');

        if (! $this->paystack->verifyWebhookSignature($rawPayload, $signature)) {
            Log::warning('Invalid Paystack webhook signature rejected.');

            return response('Invalid signature', 401);
        }

        $payload = json_decode($rawPayload, true) ?? [];
        $event   = $payload['event'] ?? '';
        $data    = $payload['data'] ?? [];

        if ($event === 'charge.success' && ! empty($data['reference'])) {
            $payment = Payment::with('organisation')->where('reference', $data['reference'])->first();

            if ($payment && ! $payment->isPaid()) {
                $amountNgn = isset($data['amount']) ? ((float) $data['amount'] / 100) : 0.0;
                $currency  = strtoupper((string) ($data['currency'] ?? 'NGN'));

                if ($currency === strtoupper($payment->currency) && $amountNgn + 0.01 >= $payment->amount) {
                    $this->fulfillment->markPaid(
                        payment: $payment,
                        providerReference: isset($data['id']) ? (string) $data['id'] : null,
                        channel: $data['channel'] ?? 'card',
                        gatewayResponse: $data,
                        paidAt: $data['paid_at'] ?? null,
                    );
                }
            }
        }

        return response('Webhook processed', 200);
    }

    /**
     * Flutterwave webhook endpoint (CSRF-exempt).
     */
    public function flutterwaveWebhook(Request $request): Response
    {
        $signature = $request->header('verif-hash');

        if (! $this->flutterwave->verifyWebhookSignature($signature)) {
            Log::warning('Invalid Flutterwave webhook signature rejected.');

            return response('Invalid signature', 401);
        }

        $payload = $request->all();
        $event   = $payload['event'] ?? '';
        $data    = $payload['data'] ?? [];

        if (
            in_array($event, ['charge.completed', 'charge.success'], true)
            && strtolower((string) ($data['status'] ?? '')) === 'successful'
            && ! empty($data['tx_ref'])
        ) {
            $payment = Payment::with('organisation')->where('reference', $data['tx_ref'])->first();

            if ($payment && ! $payment->isPaid()) {
                try {
                    $txId         = isset($data['id']) ? (string) $data['id'] : null;
                    $verification = $this->flutterwave->verify($txId, $payment->reference);

                    if (
                        $verification['verified']
                        && strtoupper($verification['currency']) === strtoupper($payment->currency)
                        && $verification['amount'] + 0.01 >= $payment->amount
                    ) {
                        $this->fulfillment->markPaid(
                            payment: $payment,
                            providerReference: $verification['provider_reference'],
                            channel: $verification['channel'],
                            gatewayResponse: $verification['raw'],
                            paidAt: $verification['paid_at'],
                        );
                    }
                } catch (Throwable $e) {
                    Log::error('Flutterwave webhook re-verification failed', [
                        'tx_ref' => $data['tx_ref'],
                        'error'  => $e->getMessage(),
                    ]);
                }
            }
        }

        return response('Webhook processed', 200);
    }

    /**
     * Admin endpoint to approve a pending manual bank transfer / invoice payment.
     */
    public function approve(Request $request, Payment $payment): RedirectResponse
    {
        if ($payment->isPaid()) {
            return back()->with('status', 'Payment is already marked as paid.');
        }

        $this->fulfillment->approveManualPayment($payment, $request->user());

        return back()->with('status', "Payment {$payment->reference} approved and organisation activated.");
    }
}
