<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Organisation;
use App\Models\Payment;
use App\Services\Payments\FlutterwaveService;
use App\Services\Payments\PaystackService;
use App\Services\Payments\PricingCalculator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Throwable;

class OrganisationController extends Controller
{
    public function __construct(
        private readonly PaystackService $paystack,
        private readonly FlutterwaveService $flutterwave,
        private readonly PricingCalculator $pricing,
    ) {}

    /**
     * Show the create organisation wizard.
     * Redirect to dashboard if user already has an organisation.
     */
    public function create(Request $request): Response|RedirectResponse
    {
        if ($request->user()->organisation) {
            return redirect()->route('dashboard');
        }

        $plan        = (string) $request->query('plan', '');
        $initialPlan = in_array($plan, ['standard', 'premium', 'enterprise'], true) ? $plan : 'standard';

        return Inertia::render('organisation/create', [
            'initialPlan'  => $initialPlan,
            'gateways'     => [
                'paystack'    => $this->paystack->isConfigured(),
                'flutterwave' => $this->flutterwave->isConfigured(),
            ],
            'bankTransfer' => config('services.bank_transfer'),
        ]);
    }

    /**
     * Store the new organisation and create/launch the corresponding payment flow.
     */
    public function store(Request $request): SymfonyResponse
    {
        // Prevent duplicate
        if ($request->user()->organisation) {
            return redirect()->route('dashboard');
        }

        // Normalize optional custom domain (strip protocol, paths, whitespace)
        if ($request->filled('custom_domain')) {
            $cleanedDomain = strtolower(trim((string) $request->input('custom_domain')));
            $cleanedDomain = preg_replace('#^https?://#i', '', $cleanedDomain);
            $cleanedDomain = rtrim(explode('/', $cleanedDomain)[0], '/');
            $request->merge(['custom_domain' => $cleanedDomain]);
        }

        $validated = $request->validate([
            'school_name'        => ['required', 'string', 'max:255'],
            'domain_type'        => ['nullable', 'string', 'in:subdomain,custom'],
            'subdomain'          => ['nullable', 'string', 'max:100', 'regex:/^[a-zA-Z0-9-]+$/'],
            'custom_domain'      => ['nullable', 'required_if:domain_type,custom', 'string', 'max:255', 'regex:/^(?:[a-zA-Z0-9-]+\.)+[a-zA-Z]{2,}$/'],
            'school_type'        => ['required', 'string', 'in:nursery,primary,secondary,nursery_primary,primary_secondary,nursery_primary_secondary,university,other'],
            'plan'               => ['required', 'string', 'in:standard,premium,enterprise'],
            'billing_cycle'      => ['required', 'string', 'in:termly,yearly'],
            'payment_method'     => ['nullable', 'string', 'in:card,paystack,flutterwave,bank_transfer,pay_later'],
            'payment_gateway'    => ['nullable', 'string', 'in:paystack,flutterwave'],
            'transfer_reference' => ['nullable', 'string', 'max:120'],
            'address'            => ['nullable', 'string', 'max:255'],
            'city'               => ['nullable', 'string', 'max:100'],
            'state'              => ['nullable', 'string', 'max:100'],
            'phone'              => ['nullable', 'string', 'max:30'],
            'website'            => ['nullable', 'string', 'max:255'],
            'student_count'      => ['nullable', 'integer', 'min:1'],
        ]);

        if (empty($validated['subdomain'])) {
            $validated['subdomain'] = Str::slug($validated['school_name']);
        }
        $validated['subdomain'] = strtolower($validated['subdomain']);

        $customDomain = ($validated['domain_type'] ?? 'subdomain') === 'custom'
            ? ($validated['custom_domain'] ?? null)
            : null;

        $rawMethod = $validated['payment_method'] ?? 'pay_later';
        $gateway   = $validated['payment_gateway'] ?? null;

        if ($rawMethod === 'card') {
            $gateway = $gateway ?: ($this->paystack->isConfigured()
                ? Payment::PROVIDER_PAYSTACK
                : ($this->flutterwave->isConfigured() ? Payment::PROVIDER_FLUTTERWAVE : Payment::PROVIDER_PAYSTACK));
        } elseif (in_array($rawMethod, [Payment::PROVIDER_PAYSTACK, Payment::PROVIDER_FLUTTERWAVE], true)) {
            $gateway = $rawMethod;
        }

        $isOnlineCheckout = in_array($rawMethod, ['card', Payment::PROVIDER_PAYSTACK, Payment::PROVIDER_FLUTTERWAVE], true);
        $calc             = $this->pricing->calculate(
            $validated['plan'],
            $validated['billing_cycle'],
            isset($validated['student_count']) ? (int) $validated['student_count'] : null
        );

        // Determine organisation status based on payment option
        $orgStatus = match (true) {
            $calc['is_custom_quote']         => 'active',
            $rawMethod === 'bank_transfer'   => 'pending_verification',
            $rawMethod === 'pay_later'       => 'active',
            $isOnlineCheckout                => 'pending_payment',
            default                          => 'active',
        };

        $storedPaymentMethod = $isOnlineCheckout ? $gateway : $rawMethod;

        $organisation = Organisation::create([
            'user_id'        => $request->user()->id,
            'school_name'    => $validated['school_name'],
            'subdomain'      => $validated['subdomain'],
            'custom_domain'  => $customDomain,
            'school_type'    => $validated['school_type'],
            'plan'           => $validated['plan'],
            'billing_cycle'  => $validated['billing_cycle'],
            'payment_method' => $storedPaymentMethod,
            'address'        => $validated['address'] ?? null,
            'city'           => $validated['city'] ?? null,
            'state'          => $validated['state'] ?? null,
            'phone'          => $validated['phone'] ?? null,
            'website'        => $validated['website'] ?? null,
            'student_count'  => $validated['student_count'] ?? null,
            'status'         => $orgStatus,
        ]);

        ActivityLog::record(
            event: 'organisation_created',
            description: "{$request->user()->name} created organisation: {$organisation->school_name}.",
            userId: $request->user()->id,
            subjectType: Organisation::class,
            subjectId: $organisation->id,
            properties: [
                'plan'           => $organisation->plan,
                'billing_cycle'  => $organisation->billing_cycle,
                'payment_method' => $storedPaymentMethod,
            ],
        );

        $description = sprintf(
            '%s Plan (%s) — %d students',
            ucfirst($organisation->plan),
            ucfirst($organisation->billing_cycle),
            $calc['student_count']
        );

        // ── 1. Custom Enterprise Plan ───────────────────────────────────────
        if ($calc['is_custom_quote']) {
            Payment::create([
                'user_id'         => $request->user()->id,
                'organisation_id' => $organisation->id,
                'reference'       => Payment::generateReference('KRY-ENT'),
                'provider'        => Payment::PROVIDER_PAY_LATER,
                'plan'            => $organisation->plan,
                'billing_cycle'   => $organisation->billing_cycle,
                'student_count'   => $calc['student_count'],
                'amount'          => 0,
                'currency'        => 'NGN',
                'status'          => Payment::STATUS_UNPAID,
                'description'     => 'Enterprise Custom Plan — Quote Pending',
                'due_at'          => now()->addDays(14),
                'metadata'        => ['source' => 'onboarding', 'custom_quote' => true],
            ]);

            return redirect()->route('dashboard')
                ->with('status', 'Your Enterprise school profile is ready! Our sales team will send your tailored invoice.')
                ->with('payment_success', true);
        }

        // ── 2. Direct Bank Transfer ─────────────────────────────────────────
        if ($rawMethod === Payment::PROVIDER_BANK_TRANSFER) {
            Payment::create([
                'user_id'            => $request->user()->id,
                'organisation_id'    => $organisation->id,
                'reference'          => Payment::generateReference('KRY-TRF'),
                'provider'           => Payment::PROVIDER_BANK_TRANSFER,
                'provider_reference' => $validated['transfer_reference'] ?? null,
                'plan'               => $organisation->plan,
                'billing_cycle'      => $organisation->billing_cycle,
                'student_count'      => $calc['student_count'],
                'amount'             => $calc['total'],
                'currency'           => 'NGN',
                'status'             => Payment::STATUS_PENDING_VERIFICATION,
                'channel'            => 'bank_transfer',
                'description'        => $description,
                'metadata'           => [
                    'source'   => 'onboarding',
                    'subtotal' => $calc['subtotal'],
                    'discount' => $calc['discount'],
                ],
            ]);

            return redirect()->route('bills')
                ->with('status', 'School registered! Complete your bank transfer using the account details below and submit your transfer reference for verification.');
        }

        // ── 3. Pay Later / 14-Day Term Invoice ──────────────────────────────
        if ($rawMethod === Payment::PROVIDER_PAY_LATER) {
            Payment::create([
                'user_id'         => $request->user()->id,
                'organisation_id' => $organisation->id,
                'reference'       => Payment::generateReference('KRY-INV'),
                'provider'        => Payment::PROVIDER_PAY_LATER,
                'plan'            => $organisation->plan,
                'billing_cycle'   => $organisation->billing_cycle,
                'student_count'   => $calc['student_count'],
                'amount'          => $calc['total'],
                'currency'        => 'NGN',
                'status'          => Payment::STATUS_UNPAID,
                'channel'         => 'invoice',
                'description'     => $description,
                'due_at'          => now()->addDays(14),
                'metadata'        => [
                    'source'   => 'onboarding',
                    'subtotal' => $calc['subtotal'],
                    'discount' => $calc['discount'],
                ],
            ]);

            return redirect()->route('dashboard')
                ->with('status', 'Your school is set up with a 14-day term invoice! You can settle it anytime on the Pay Bills page.')
                ->with('payment_success', true);
        }

        // ── 4. Live Online Checkout (Paystack or Flutterwave) ───────────────
        $payment = Payment::create([
            'user_id'         => $request->user()->id,
            'organisation_id' => $organisation->id,
            'reference'       => Payment::generateReference(),
            'provider'        => $gateway,
            'plan'            => $organisation->plan,
            'billing_cycle'   => $organisation->billing_cycle,
            'student_count'   => $calc['student_count'],
            'amount'          => $calc['total'],
            'currency'        => 'NGN',
            'status'          => Payment::STATUS_PENDING,
            'description'     => $description,
            'metadata'        => [
                'source'   => 'onboarding',
                'subtotal' => $calc['subtotal'],
                'discount' => $calc['discount'],
            ],
        ]);

        $payment->setRelation('organisation', $organisation);

        $gatewayConfigured = $gateway === Payment::PROVIDER_PAYSTACK
            ? $this->paystack->isConfigured()
            : $this->flutterwave->isConfigured();

        if (! $gatewayConfigured) {
            $envVar = $gateway === Payment::PROVIDER_PAYSTACK ? 'PAYSTACK_SECRET_KEY' : 'FLW_SECRET_KEY';

            return redirect()->route('bills')
                ->with('payment_error', sprintf(
                    'Your school was registered, but %s checkout is not configured yet (%s missing in .env). You can complete payment from this page once configured.',
                    ucfirst($gateway),
                    $envVar
                ));
        }

        try {
            if ($gateway === Payment::PROVIDER_PAYSTACK) {
                $init = $this->paystack->initialize(
                    payment: $payment,
                    user: $request->user(),
                    callbackUrl: route('payments.callback.paystack'),
                );
            } else {
                $init = $this->flutterwave->initialize(
                    payment: $payment,
                    user: $request->user(),
                    redirectUrl: route('payments.callback.flutterwave'),
                );
            }

            return Inertia::location($init['authorization_url']);
        } catch (Throwable $e) {
            Log::error('Onboarding payment initialization failed', [
                'gateway'    => $gateway,
                'payment_id' => $payment->id,
                'error'      => $e->getMessage(),
            ]);

            return redirect()->route('bills')
                ->with('payment_error', 'Your school was created, but we could not launch the payment gateway: '.$e->getMessage().' Please retry payment below.');
        }
    }
}
