<?php

namespace Fleetbase\ExtendedServiceRates\Billing;

/**
 * One customer's invoice for a period. It adds up the lines each shipment was already priced with
 * (nothing is priced again) and adds the customer's fixed fees once each. Lines join when billing
 * code, name and unit amount match; a percentage or subtotal fee becomes one line holding the sum of
 * what each shipment was charged.
 *
 * Charges are manual charges not yet billed, one line each, taken the same way.
 *
 * Pass only shipments not yet billed. One dated before this period (finished late) is billed now;
 * one dated after it waits. `shipments` says which ones were taken, so they can be marked billed.
 */
final class BatchInvoice
{
    /**
     * @param list<array{billing_code: string, name: string, quantity: int, unit_amount: int, amount: int}> $lines
     * @param list<string>                                                                                  $shipments
     * @param list<string>                                                                                  $charges
     */
    private function __construct(
        public readonly BillingPeriod $period,
        public readonly ?string $currency,
        public readonly array $lines,
        public readonly int $total,
        public readonly array $shipments,
        public readonly array $charges,
    ) {
    }

    /**
     * @param list<array{id: string, at: \DateTimeInterface, currency: string, lines: list<array{billing_code: string, name: string, quantity: int, unit_amount: int, sources: list<string>}>}> $shipments
     * @param list<array{billing_code: string, name: string, amount: int}>                                                                                                                      $fixedFees
     * @param string|null                                                                                                                                                                       $currency  the fixed fees' currency
     * @param list<array{id: string, at: \DateTimeInterface, currency: string, lines: list<array{billing_code: string, name: string, quantity: int, unit_amount: int, sources: list<string>}>}> $charges
     */
    public static function build(BillingPeriod $period, array $shipments, array $fixedFees = [], ?string $currency = null, array $charges = []): self
    {
        if ($fixedFees !== [] && $currency === null) {
            throw new \InvalidArgumentException('Fixed fees need their currency.');
        }
        $lines = [];
        $taken = [];
        $added = [];
        foreach ([...$shipments, ...$charges] as $position => $shipment) {
            if ($shipment['at'] >= $period->end) {
                continue;
            }
            if (isset($taken[$shipment['id']]) || isset($added[$shipment['id']])) {
                throw new \InvalidArgumentException("Shipment {$shipment['id']} was passed twice.");
            }
            $currency ??= $shipment['currency'];
            if ($shipment['currency'] !== $currency) {
                throw new \InvalidArgumentException('One invoice cannot mix currencies.');
            }
            if ($position < count($shipments)) {
                $taken[$shipment['id']] = $shipment['id'];
            } else {
                $added[$shipment['id']] = $shipment['id'];
            }

            foreach ($shipment['lines'] as $line) {
                self::wholeNumber($line['quantity']);
                self::wholeNumber($line['unit_amount']);
                $source = $line['sources'][0] ?? '';
                // A percentage names what it is a percentage of, which differs on every shipment.
                $named  = preg_match('/^(.*) \([^()]*% of [^()]*\)$/', $line['name'], $parts) === 1;
                $name   = $named ? $parts[1] : $line['name'];
                $summed = $named || str_starts_with($source, 'subtotal_fee:');
                $key    = serialize([$line['billing_code'], $summed ? $source : $name, $summed ? null : $line['unit_amount']]);
                $lines[$key] ??= ['billing_code' => $line['billing_code'], 'name' => $name, 'quantity' => 0, 'unit_amount' => 0, 'amount' => 0];
                $lines[$key]['amount'] += $line['quantity'] * $line['unit_amount'];
                $lines[$key]['quantity']    = $summed ? 1 : $lines[$key]['quantity'] + $line['quantity'];
                $lines[$key]['unit_amount'] = $summed ? $lines[$key]['amount'] : $line['unit_amount'];
            }
        }

        $lines = array_values($lines);
        foreach ($fixedFees as $fee) {
            self::wholeNumber($fee['amount']);
            $lines[] = ['billing_code' => $fee['billing_code'], 'name' => $fee['name'], 'quantity' => 1, 'unit_amount' => $fee['amount'], 'amount' => $fee['amount']];
        }

        return new self($period, $currency, $lines, array_sum(array_column($lines, 'amount')), array_values($taken), array_values($added));
    }

    private static function wholeNumber(mixed $value): void
    {
        if (!is_int($value)) {
            throw new \InvalidArgumentException('Amounts and quantities are whole numbers of minor units.');
        }
    }
}
