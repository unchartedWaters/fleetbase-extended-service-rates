<?php

namespace Fleetbase\ExtendedServiceRates\Models;

/**
 * How an order was priced: priced (with the quote bought for it), failed (with the problem) or
 * skipped (with the reason in problem_key). One row per order.
 *
 * @property string                                                                                                                    $order_uuid
 * @property string                                                                                                                    $status
 * @property string|null                                                                                                               $quote_uuid
 * @property list<array{billing_code: string, name: string, quantity: int, unit_amount: int, amount: int, sources: list<string>}>|null $batch_lines     a batch customer's price, in place of a quote
 * @property string|null                                                                                                               $currency        of batch_lines
 * @property list<string>|null                                                                                                         $priced_charges  manual charges inside batch_lines
 * @property string|null                                                                                                               $problem_key
 * @property array<string, mixed>|null                                                                                                 $problem_params
 * @property array<string, mixed>|null                                                                                                 $source
 * @property string|null                                                                                                               $profile_key
 * @property int|null                                                                                                                  $profile_version
 */
final class OrderRating extends RatingModel
{
    public const PRICED = 'priced';

    public const FAILED = 'failed';

    public const SKIPPED = 'skipped';

    protected $table = 'extended_service_rates_order_ratings';

    protected $fillable = [
        'company_uuid',
        'order_uuid',
        'status',
        'quote_uuid',
        'batch_lines',
        'currency',
        'priced_charges',
        'problem_key',
        'problem_params',
        'source',
        'profile_key',
        'profile_version',
    ];

    /** @var array<string, string> */
    protected $casts = ['batch_lines' => 'array', 'priced_charges' => 'array', 'problem_params' => 'array', 'source' => 'array', 'profile_version' => 'integer'];
}
