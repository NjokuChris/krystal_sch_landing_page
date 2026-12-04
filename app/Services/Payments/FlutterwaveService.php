<?php

namespace App\Services\Payments;

use App\Models\Payment;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class FlutterwaveService
{
    public function isConfigured(): bool
    {
        return filled(config('services.flutterwave.secret_key'));
    }

    /**
     * Initialize a Flutterwave Standard hosted checkout session.
     *
     * @return array{authorization_url: string, reference: string}
     */
    public function initialize(Payment $payment, User $user, string $redirectUrl): array
    {
        if (! $this->isConfigured()) {
            throw new RuntimeException('Flutterwave secret key is not configured. Please add FLW_SECRET_KEY in your .env file.');
        }

        $baseUrl   = rtrim((string) config('services.flutterwave.base_url', 'https://api.flutterwave.com/v3'), '/');
        $secretKey = (string) config('services.flutterwave.secret_key');

        $payload = [
            'tx_ref'          => $payment->reference,
            'amount'          => round($payment->amount, 2),
            'currency'        => $payment->currency ?: 'NGN',
            'redirect_url'    => $redirectUrl,
            'payment_options' => 'card,banktransfer,ussd',
            'customer'        => [
                'email'       => $user->email,
                'name'        => $user->name,
                'phonenumber' => $payment->organisation?->phone ?: '',
            ],
            'customizations'  => [
                'title'       => config('app.name', 'Krystal School App'),
                'description' => $payment->description ?: ucfirst($payment->plan).' Plan Subscription',
                'logo'        => url('/favicon.png'),
            ],
            'meta'            => [
                'payment_id'      => $payment->id,
                'organisation_id' => $payment->organisation_id,
                'user_id'         => $user->id,
                'plan'            => $payment->plan,
                'billing_cycle'   => $payment->billing_cycle,
            ],
        ];

        $response = Http::withToken($secretKey)
            ->acceptJson()
            ->timeout(20)
            ->post("{$baseUrl}/payments", $payload);

        $body = $response->json();

        if (! $response->successful() || ($body['status'] ?? '') !== 'success' || empty($body['data']['link'])) {
            $message = $body['message'] ?? 'Unable to initialize Flutterwave checkout.';
            throw new RuntimeException("Flutterwave error: {$message}");
        }

        return [
            'authorization_url' => $body['data']['link'],
            'reference'         => $payment->reference,
        ];
    }

    /**
     * Verify a Flutterwave transaction by its transaction ID or tx_ref.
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
    public function verify(?string $transactionId, string $expectedReference): array
    {
        if (! $this->isConfigured()) {
            throw new RuntimeException('Flutterwave secret key is not configured.');
        }

        $baseUrl   = rtrim((string) config('services.flutterwave.base_url', 'https://api.flutterwave.com/v3'), '/');
        $secretKey = (string) config('services.flutterwave.secret_key');

        $endpoint = filled($transactionId)
            ? "{$baseUrl}/transactions/".urlencode($transactionId).'/verify'
            : "{$baseUrl}/transactions/verify_by_reference?tx_ref=".urlencode($expectedReference);

        $response = Http::withToken($secretKey)
            ->acceptJson()
            ->timeout(20)
            ->get($endpoint);

        $body = $response->json() ?? [];
        $data = $body['data'] ?? [];

        if (! $response->successful() || ($body['status'] ?? '') !== 'success') {
            return [
                'verified'           => false,
                'status'             => 'failed',
                'reference'          => $expectedReference,
                'provider_reference' => $transactionId,
                'amount'             => 0.0,
                'currency'           => 'NGN',
                'channel'            => null,
                'paid_at'            => null,
                'raw'                => $body,
                'message'            => $body['message'] ?? 'Flutterwave verification failed.',
            ];
        }

        $gatewayStatus = strtolower((string) ($data['status'] ?? 'failed'));
        $txRef         = (string) ($data['tx_ref'] ?? '');
        $isSuccessful  = $gatewayStatus === 'successful' && $txRef === $expectedReference;

        return [
            'verified'           => $isSuccessful,
            'status'             => $gatewayStatus,
            'reference'          => $txRef ?: $expectedReference,
            'provider_reference' => isset($data['id']) ? (string) $data['id'] : ($data['flw_ref'] ?? $transactionId),
            'amount'             => (float) ($data['amount'] ?? 0),
            'currency'           => (string) ($data['currency'] ?? 'NGN'),
            'channel'            => $data['payment_type'] ?? 'card',
            'paid_at'            => $data['created_at'] ?? null,
            'raw'                => $data,
            'message'            => (string) ($data['processor_response'] ?? $body['message'] ?? 'Verified'),
        ];
    }

    /**
     * Validate Flutterwave's verif-hash webhook header.
     */
    public function verifyWebhookSignature(?string $signature): bool
    {
        $secretHash = (string) config('services.flutterwave.secret_hash');

        if ($secretHash === '' || empty($signature)) {
            return false;
        }

        return hash_equals($secretHash, $signature);
    }
}
