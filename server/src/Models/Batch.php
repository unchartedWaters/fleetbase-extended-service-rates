<?php

namespace Fleetbase\ExtendedServiceRates\Models;

/**
 * One customer's billed period: its lines, total and the Ledger invoice made from it.
 *
 * @property string                     $customer_uuid
 * @property string                     $period_start
 * @property string                     $period_end    the first day after the period
 * @property string                     $currency
 * @property int                        $total
 * @property list<array<string, mixed>> $lines
 * @property string|null                $invoice_uuid
 */
final class Batch extends RatingModel
{
    protected $table = 'extended_service_rates_batches';

    protected $fillable = [
        'company_uuid',
        'customer_uuid',
        'period_start',
        'period_end',
        'currency',
        'total',
        'lines',
        'invoice_uuid',
    ];

    /** @var array<string, string> */
    protected $casts = ['lines' => 'array', 'total' => 'integer'];
}
