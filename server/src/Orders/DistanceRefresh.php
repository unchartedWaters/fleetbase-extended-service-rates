<?php

namespace Fleetbase\ExtendedServiceRates\Orders;

use Illuminate\Database\Eloquent\Model;

/**
 * Makes Fleet-Ops work out the order's driving distance before it is priced. OrderReady is
 * dispatched with only a preliminary distance; Fleet-Ops' own listeners set the accurate one in
 * other queued jobs that may run after this one. Calling the same Order::setDistanceAndTime here
 * makes the priced distance the same whichever job runs first. Never throws: rating then uses
 * whatever distance the order has.
 */
final class DistanceRefresh
{
    public function __construct(
        private readonly string $orderClass = 'Fleetbase\\FleetOps\\Models\\Order',
        private readonly string $utilsClass = 'Fleetbase\\FleetOps\\Support\\Utils',
    ) {
    }

    /**
     * Gives an order without a distance one from its pickup to its dropoff. For finished orders:
     * setDistanceAndTime would measure from wherever the driver is now. Never throws.
     */
    public function fillMissing(string $company, string $orderUuid): void
    {
        if (!is_subclass_of($this->orderClass, Model::class) || !is_callable([$this->utilsClass, 'getDrivingDistanceAndTime'])) {
            return;
        }
        try {
            $order = $this->orderClass::query()->withoutGlobalScopes()->where('uuid', $orderUuid)->where('company_uuid', $company)->first();
            if (!$order instanceof Model) {
                return;
            }
            $stored = $order->getAttribute('distance');
            if (is_numeric($stored) && $stored > 0) {
                return;
            }
            $payload = $order->getAttribute('payload');
            $from    = data_get($payload, 'pickup.location');
            $to      = data_get($payload, 'dropoff.location');
            if ($from === null || $to === null) {
                return;
            }
            $distance = data_get($this->utilsClass::getDrivingDistanceAndTime($from, $to, ['company_uuid' => $company]), 'distance');
            if (is_numeric($distance)) {
                $order->updateQuietly(['distance' => (int) round((float) $distance)]);
            }
        } catch (\Throwable $failure) {
            Failure::log($failure, $orderUuid);
        }
    }

    public function refresh(string $company, string $orderUuid): void
    {
        if (!is_subclass_of($this->orderClass, Model::class)) {
            return;
        }
        try {
            $order = $this->orderClass::query()->withoutGlobalScopes()->where('uuid', $orderUuid)->where('company_uuid', $company)->first();
            if ($order instanceof Model && method_exists($order, 'setDistanceAndTime')) {
                $order->setDistanceAndTime();
            }
        } catch (\Throwable $failure) {
            Failure::log($failure, $orderUuid);
        }
    }
}
