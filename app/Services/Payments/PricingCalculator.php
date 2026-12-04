<?php

namespace App\Services\Payments;

class PricingCalculator
{
    /**
     * Per-student per-term rates in NGN.
     * Enterprise is custom quoted (0 means custom invoice / sales follow-up).
     */
    public const PLAN_RATES = [
        'standard'   => 500,
        'premium'    => 1000,
        'enterprise' => 0,
    ];

    public const DEFAULT_STUDENT_COUNT = 100;
    public const TERMS_PER_YEAR        = 3;
    public const YEARLY_DISCOUNT_RATE  = 0.10; // 10% off

    /**
     * Calculate the authoritative NGN total for a subscription.
     *
     * @return array{
     *     rate_per_student: int,
     *     student_count: int,
     *     billing_cycle: string,
     *     subtotal: float,
     *     discount: float,
     *     total: float,
     *     is_custom_quote: bool
     * }
     */
    public function calculate(string $plan, string $billingCycle, ?int $studentCount = null): array
    {
        $rate  = self::PLAN_RATES[$plan] ?? 0;
        $count = ($studentCount && $studentCount > 0) ? $studentCount : self::DEFAULT_STUDENT_COUNT;

        if ($rate <= 0) {
            return [
                'rate_per_student' => 0,
                'student_count'    => $count,
                'billing_cycle'    => $billingCycle,
                'subtotal'         => 0.0,
                'discount'         => 0.0,
                'total'            => 0.0,
                'is_custom_quote'  => true,
            ];
        }

        if ($billingCycle === 'yearly') {
            $subtotal = (float) ($rate * $count * self::TERMS_PER_YEAR);
            $discount = round($subtotal * self::YEARLY_DISCOUNT_RATE, 2);
            $total    = round($subtotal - $discount, 2);
        } else {
            $subtotal = (float) ($rate * $count);
            $discount = 0.0;
            $total    = $subtotal;
        }

        return [
            'rate_per_student' => $rate,
            'student_count'    => $count,
            'billing_cycle'    => $billingCycle,
            'subtotal'         => $subtotal,
            'discount'         => $discount,
            'total'            => $total,
            'is_custom_quote'  => false,
        ];
    }
}
