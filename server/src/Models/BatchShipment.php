<?php

namespace Fleetbase\ExtendedServiceRates\Models;

/**
 * An order billed in a batch. An order is in at most one.
 *
 * @property string $batch_uuid
 * @property string $order_uuid
 */
final class BatchShipment extends RatingModel
{
    protected const PARENTS = ['batch_uuid' => Batch::class];

    protected $table = 'extended_service_rates_batch_shipments';

    protected $fillable = ['company_uuid', 'batch_uuid', 'order_uuid'];
}
