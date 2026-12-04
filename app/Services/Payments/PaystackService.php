<?php

namespace App\Services\Payments;

use App\Models\Payment;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class PaystackService
{
    public function isConfigured(): bool
    {
        return filled(config('services.paystack.secret_key'));
    }

    /**
     * Initialize a Paystack hosted checkout session.
     *
     * @return array{authorization_url: string, access_code: string, reference: string}
     */
    public function initialize(Payment $payment, User $user, string $callbackUrl): array
    {
        if (! $this->isConfigured()) {
            throw new RuntimeException('Paystack secret key is not configured. Please add PAYSTACK_SECRET_KEY in your .env file.');
        }

        $baseUrl   = rtrim((string) config('services.paystack.base_url', 'https://api.paystack.co'), '/');
        $secretKey = (string) config('services.paystack.secret_key');

        $payload = [
            'email'        => $user->email,
            'amount'       => (int) round($payment->amount * 100), // Paystack expects kobo
            'currency'     => $payment->currency ?: 'NGN',
            'reference'    => $payment->reference,
            'callback_url' => $callbackUrl,
            'channels'     => ['card', 'bank', 'ussd', 'bank_transfer'],
            'metadata'     => [
                'payment_id'      => $payment->id,
                'organisation_id' => $payment->organisation_id,
                'user_id'         => $user->id,
                'plan'            => $payment->plan,
                'billing_cycle'   => $payment->billing_cycle,
                'custom_fields'   => [
                    [
                        'display_name'  => 'School',
                        'variable_name' => 'school_name',
                        'value'         => $payment->organisation?->school_name ?? 'Krystal School',
                    ],
                    [
                        'display_name'  => 'Plan',
                        'variable_name' => 'plan',
                        'value'         => ucfirst($payment->plan).' ('.ucfirst($payment->billing_cycle).')',
                    ],
                ],
            ],
        ];

        $response = Http::withToken($secretKey)
            ->acceptJson()
            ->timeout(20)
            ->post("{$baseUrl}/transaction/initialize", $payload);

        $body = $response->json();

        if (! $response->successful() || ! ($body['status'] ?? false) || empty($body['data']['authorization_url'])) {
            $message = $body['message'] ?? 'Unable to initialize Paystack checkout.';
            throw new RuntimeException("Paystack error: {$message}");
        }

        return [
            'authorization_url' => $body['data']['authorization_url'],
            'access_code'       => $body['data']['access_code'] ?? '',
            'reference'         => $body['data']['reference'] ?? $payment->reference,
        ];
    }

    /**
     * Verify a transaction directly with Paystack's API.
     *
     * @return array{
     *     verified: bool,
     *     status: string,
     *     reference: string,
     *     provider_reference: string|null,
     *     amount: float,
     *     currency: string,
     *     channel: string|null,
     *     paid_at: string|null,
     *     raw: array<string, mixed>,
     *     message: string
     * }
     */
    public function verify(string $reference): array
    {
        if (! $this->isConfigured()) {
            throw new RuntimeException('Paystack secret key is not configured.');
        }

        $baseUrl   = rtrim((string) config('services.paystack.base_url', 'https://api.paystack.co'), '/');
        $secretKey = (string) config('services.paystack.secret_key');

        $response = Http::withToken($secretKey)
            ->acceptJson()
            ->timeout(20)
            ->get("{$baseUrl}/transaction/verify/".urlencode($reference));

        $body = $response->json() ?? [];
        $data = $body['data'] ?? [];

        if (! $response->successful() || ! ($body['status'] ?? false)) {
            return [
                'verified'           => false,
                'status'             => 'failed',
                'reference'          => $reference,
                'provider_reference' => null,
                'amount'             => 0.0,
                'currency'           => 'NGN',
                'channel'            => null,
                'paid_at'            => null,
                'raw'                => $body,
                'message'            => $body['message'] ?? 'Paystack verification failed.',
            ];
        }

        $gatewayStatus = strtolower((string) ($data['status'] ?? 'failed'));
        $amountNgn     = isset($data['amount']) ? ((float) $data['amount'] / 100) : 0.0;

        return [
            'verified'           => $gatewayStatus === 'success',
            'status'             => $gatewayStatus,
            'reference'          => (string) ($data['reference'] ?? $reference),
            'provider_reference' => isset($data['id']) ? (string) $data['id'] : null,
            'amount'             => $amountNgn,
            'currency'           => (string) ($data['currency'] ?? 'NGN'),
            'channel'            => $data['channel'] ?? 'card',
            'paid_at'            => $data['paid_at'] ?? null,
            'raw'                => $data,
            'message'            => (string) ($data['gateway_response'] ?? $body['message'] ?? 'Verified'),
        ];
    }

    /**
     * Validate Paystack's HMAC-SHA512 webhook signature.
     */
    public function verifyWebhookSignature(string $rawPayload, ?string $signature): bool
    {
        $secretKey = (string) config('services.paystack.secret_key');

        if ($secretKey === '' || empty($signature)) {
            return false;
        }

        $expected = hash_hmac('sha512', $rawPayload, $secretKey);

        return hash_equals($expected, $signature);
    }
}
