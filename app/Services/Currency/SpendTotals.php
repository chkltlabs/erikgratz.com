<?php

declare(strict_types=1);

namespace App\Services\Currency;

use App\Models\Spend;

final readonly class SpendTotals
{
    private function __construct(
        public float $paid,
        public float $unpaid,
        public float $net,
    ) {}

    /**
     * Paid and unpaid track expenses. Income reduces only the net total.
     *
     * @param  iterable<Spend>  $spends
     */
    public static function inUsd(iterable $spends): self
    {
        $paidCents = $unpaidCents = $incomeCents = 0;

        foreach ($spends as $spend) {
            foreach ($spend->payments as $payment) {
                $cents = (int) round($payment->amountInUsd() * 100);

                if ($spend->is_income) {
                    $incomeCents += $cents;
                } elseif ($payment->is_paid) {
                    $paidCents += $cents;
                } else {
                    $unpaidCents += $cents;
                }
            }
        }

        return new self(
            paid: $paidCents / 100,
            unpaid: $unpaidCents / 100,
            net: ($paidCents + $unpaidCents - $incomeCents) / 100,
        );
    }
}
