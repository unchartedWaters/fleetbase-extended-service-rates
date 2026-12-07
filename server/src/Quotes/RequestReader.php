<?php

namespace Fleetbase\ExtendedServiceRates\Quotes;

use Fleetbase\ExtendedServiceRates\Models\OrderRating;
use Fleetbase\ExtendedServiceRates\Orders\RatingSubject;
use Illuminate\Http\Request;

/**
 * Reads the order form's quote request (Fleet-Ops service-quotes/preliminary, or the public API
 * quote query) into a RatingSubject. The company is the authenticated one (the session Fleetbase
 * fills from the API credential or the console login), never a request field.
 */
final class RequestReader
{
    /** Null when the request cannot be priced here: no company, or a payload only Fleet-Ops can read. */
    public function read(Request $request): ?RatingSubject
    {
        $company = $this->company($request);
        $payload = $request->input('payload');
        if ($company === null || (is_scalar($payload) && $payload !== '')) {
            return null;
        }

        $customer     = $request->input('customer');
        $customerUuid = $request->input('customer_uuid') ?? (is_array($customer) ? ($customer['uuid'] ?? null) : $customer);
        $customerType = $request->input('customer_type') ?? (is_array($customer) ? ($customer['type'] ?? null) : null);
        $customerUuid = is_string($customerUuid) && $customerUuid !== '' ? $customerUuid : null;
        $isContact    = is_string($customerType) ? stripos($customerType, 'contact') !== false : str_starts_with((string) $customerUuid, 'contact_');

        if ($customerUuid !== null && str_starts_with($customerUuid, 'contact_')) {
            // the order form may send the contact's public id; customers are stored by uuid
            $uuid         = (new OrderRating())->getConnection()->table('contacts')->where('public_id', $customerUuid)->where('company_uuid', $company)->whereNull('deleted_at')->value('uuid');
            $customerUuid = is_string($uuid) ? $uuid : $customerUuid;
        }
        $entities    = $request->input('payload.entities', $request->input('entities'));
        $distance    = $request->input('distance');
        $scheduledAt = $request->input('scheduled_at');
        $inputs      = $request->input('meta.extended_service_rates', $request->input('order.meta.extended_service_rates'));
        // The console's quote request names no customer, so the order form panel sends it with its inputs.
        if ($customerUuid === null && is_array($inputs) && is_string($inputs['customer'] ?? null) && $inputs['customer'] !== '') {
            $customerUuid = $inputs['customer'];
            $isContact    = true;
        }
        if (is_array($inputs)) {
            unset($inputs['customer']);
        }

        return new RatingSubject(
            company: $company,
            orderUuid: null,
            customerUuid: $customerUuid,
            customerIsContact: $isContact,
            scheduledAt: is_string($scheduledAt) && $scheduledAt !== '' ? $scheduledAt : null,
            // An unscheduled order is picked up when it is placed, which is now.
            createdAt: gmdate('Y-m-d H:i:s'),
            distanceMeters: is_numeric($distance) ? (int) round((float) $distance) : null,
            entities: is_array($entities) ? array_map(self::attributesFromMeta(...), self::entityArrays($entities)) : [],
            inputs: is_array($inputs) ? array_filter($inputs, 'is_string', ARRAY_FILTER_USE_KEY) : [],
        );
    }

    /**
     * @param array<mixed> $entities
     *
     * @return list<array<string, mixed>>
     */
    private static function entityArrays(array $entities): array
    {
        $list = [];
        foreach ($entities as $entity) {
            if (is_array($entity)) {
                $list[] = array_filter($entity, 'is_string', ARRAY_FILTER_USE_KEY);
            }
        }

        return $list;
    }

    /**
     * The console sends an entity's custom attributes as `meta`; rating reads them as `attributes`.
     *
     * @param array<string, mixed> $entity
     *
     * @return array<string, mixed>
     */
    private static function attributesFromMeta(array $entity): array
    {
        if (!isset($entity['attributes']) && is_array($entity['meta'] ?? null)) {
            $entity['attributes'] = $entity['meta'];
        }

        return $entity;
    }

    public function company(Request $request): ?string
    {
        $company = $request->hasSession() ? $request->session()->get('company') : null;
        $company ??= $request->user()?->company_uuid; // @phpstan-ignore-line the auth user model is Fleetbase's

        return is_string($company) && $company !== '' ? $company : null;
    }
}
