<?php

namespace App\Services\Payments;

use App\Models\ActivityLog;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class PaymentFulfillmentService
{
    /**
     * Idempotently mark a verified gateway payment as paid and activate the school organisation.
     */
    public function markPaid(
        Payment $payment,
        ?string $providerReference = null,
        ?string $channel = null,
        array $gatewayResponse = [],
        ?string $paidAt = null
    ): Payment {
        return DB::transaction(function () use ($payment, $providerReference, $channel, $gatewayResponse, $paidAt) {
            /** @var Payment $locked */
            $locked = Payment::whereKey($payment->id)->lockForUpdate()->firstOrFail();

            if ($locked->isPaid()) {
                return $locked;
            }

            $locked->update([
                'status'             => Payment::STATUS_PAID,
                'provider_reference' => $providerReference ?? $locked->provider_reference,
                'channel'            => $channel ?? $locked->channel,
                'paid_at'            => $paidAt ? now()->parse($paidAt) : now(),
                'gateway_response'   => $gatewayResponse ?: $locked->gateway_response,
            ]);

            if ($locked->organisation) {
                $locked->organisation->update([
                    'status'         => 'active',
                    'plan'           => $locked->plan,
                    'billing_cycle'  => $locked->billing_cycle,
                    'payment_method' => $locked->provider,
                ]);
            }

            ActivityLog::record(
                event: 'payment_completed',
                description: sprintf(
                    'Payment %s (₦%s via %s) confirmed for %s.',
                    $locked->reference,
                    number_format($locked->amount, 2),
                    ucfirst(str_replace('_', ' ', $locked->provider)),
                    $locked->organisation?->school_name ?? 'Organisation'
                ),
                userId: $locked->user_id,
                subjectType: Payment::class,
                subjectId: $locked->id,
                properties: [
                    'reference'          => $locked->reference,
                    'provider'           => $locked->provider,
                    'provider_reference' => $locked->provider_reference,
                    'amount'             => $locked->amount,
                    'currency'           => $locked->currency,
                ],
            );

            return $locked->fresh('organisation');
        });
    }

    /**
     * Mark a payment as failed or cancelled without altering an already paid record.
     */
    public function markFailed(Payment $payment, string $status = Payment::STATUS_FAILED, array $gatewayResponse = []): Payment
    {
        if ($payment->isPaid()) {
            return $payment;
        }

        $payment->update([
            'status'           => $status,
            'gateway_response' => $gatewayResponse ?: $payment->gateway_response,
        ]);

        ActivityLog::record(
            event: 'payment_failed',
            description: sprintf(
                'Payment %s (%s) was marked as %s.',
                $payment->reference,
                ucfirst(str_replace('_', ' ', $payment->provider)),
                $status
            ),
            userId: $payment->user_id,
            subjectType: Payment::class,
            subjectId: $payment->id,
            properties: ['reference' => $payment->reference, 'status' => $status],
        );

        return $payment->fresh();
    }

    /**
     * Allow an administrator to approve a manual bank transfer or invoice payment.
     */
    public function approveManualPayment(Payment $payment, User $admin): Payment
    {
        $paid = $this->markPaid(
            payment: $payment,
            providerReference: $payment->provider_reference ?: 'MANUAL-'.now()->format('YmdHis'),
            channel: $payment->provider,
            gatewayResponse: [
                'approved_by'    => $admin->id,
                'approved_email' => $admin->email,
                'approved_at'    => now()->toISOString(),
            ],
        );

        ActivityLog::record(
            event: 'payment_approved',
            description: "Admin {$admin->name} approved manual payment {$paid->reference}.",
            userId: $admin->id,
            subjectType: Payment::class,
            subjectId: $paid->id,
        );

        return $paid;
    }
}
