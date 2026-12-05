<?php

namespace Fleetbase\ExtendedServiceRates\Orders;

use Fleetbase\ExtendedServiceRates\Models\OrderRating;
use Illuminate\Support\Facades\Config;

/**
 * Reads a Fleet-Ops order with raw queries (no Fleet-Ops class needed), every one with the company.
 * Columns: orders (uuid, company_uuid, customer_uuid, customer_type, purchase_rate_uuid, payload_uuid,
 * distance, meta, scheduled_at, created_at, deleted_at) and entities (payload_uuid, company_uuid, type,
 * weight, weight_unit, length, width, height, dimensions_unit, meta, deleted_at).
 */
final class FleetOpsOrderSource implements OrderSource
{
    /** What Fleet-Ops stores in orders.customer_type for a contact, though 0.9 stores it with a leading backslash. */
    public const CONTACT = 'Fleetbase\\FleetOps\\Models\\Contact';

    public function subject(string $company, string $orderUuid): ?RatingSubject
    {
        $db    = (new OrderRating())->getConnection();
        $table = Config::get('extended-service-rates.orders_table', 'orders');
        $order = $db->table(is_string($table) ? $table : 'orders')
            ->where('uuid', $orderUuid)
            ->where('company_uuid', $company)
            ->whereNull('deleted_at')
            ->first();
        if ($order === null) {
            return null;
        }

        $entities = [];
        if (is_string($order->payload_uuid ?? null) && $order->payload_uuid !== '') {
            $rows = $db->table('entities')
                // entities.company_uuid is nullable and Fleet-Ops does not always fill it; the order, found above by company, owns the payload
                ->where('payload_uuid', $order->payload_uuid)
                ->whereNull('deleted_at')
                ->orderBy('id')
                ->get(['type', 'weight', 'weight_unit', 'length', 'width', 'height', 'dimensions_unit', 'meta']);
            foreach ($rows as $row) {
                $entities[] = [
                    'type'            => $row->type,
                    'weight'          => $row->weight,
                    'weight_unit'     => $row->weight_unit,
                    'length'          => $row->length,
                    'width'           => $row->width,
                    'height'          => $row->height,
                    'dimensions_unit' => $row->dimensions_unit,
                    'attributes'      => self::decode($row->meta),
                ];
            }
        }

        $inputs = self::decode($order->meta)['extended_service_rates'] ?? [];

        return new RatingSubject(
            company: $company,
            orderUuid: $orderUuid,
            customerUuid: is_string($order->customer_uuid) ? $order->customer_uuid : null,
            customerIsContact: is_string($order->customer_type) && ltrim($order->customer_type, '\\') === self::CONTACT,
            scheduledAt: is_string($order->scheduled_at) ? $order->scheduled_at : null,
            createdAt: is_string($order->created_at) ? $order->created_at : null,
            // 0 is Fleet-Ops' "not computed" (places without coordinates), so it is unknown, not a trip of 0 m.
            distanceMeters: is_numeric($order->distance) && (int) $order->distance > 0 ? (int) $order->distance : null,
            entities: $entities,
            inputs: is_array($inputs) ? array_filter($inputs, 'is_string', ARRAY_FILTER_USE_KEY) : [],
            alreadyPurchased: $order->purchase_rate_uuid !== null && $order->purchase_rate_uuid !== '',
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function decode(mixed $json): array
    {
        $decoded = is_string($json) ? json_decode($json, true) : null;

        /** @var array<string, mixed> $array */
        $array = is_array($decoded) ? $decoded : [];

        return $array;
    }
}
