<?php

namespace Fleetbase\ExtendedServiceRates\Http\Controllers\Internal\v1;

use Fleetbase\ExtendedServiceRates\Admin\OrderFormOptions;
use Fleetbase\ExtendedServiceRates\Admin\ServicePrices;
use Fleetbase\ExtendedServiceRates\Admin\Settings;
use Fleetbase\ExtendedServiceRates\Orders\QuotePricer;
use Fleetbase\ExtendedServiceRates\Quotes\RequestReader;
use Fleetbase\ExtendedServiceRates\Support\Authorizer;
use Illuminate\Container\Container;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The company's rating settings, and the options the console's order form offers.
 */
class SettingsController extends ConsoleController
{
    public function show(Request $request): JsonResponse
    {
        $refused = Authorizer::refusal($request, Authorizer::PROFILES);
        if ($refused !== null) {
            return $refused;
        }

        return $this->respond(fn () => (new Settings($this->company()))->show());
    }

    public function update(Request $request): JsonResponse
    {
        $refused = Authorizer::refusal($request, Authorizer::PROFILES);
        if ($refused !== null) {
            return $refused;
        }

        return $this->respond(fn () => (new Settings($this->company()))->save(array_intersect_key($request->all(), ['default_profile' => 0, 'order_rating_enabled' => 0])));
    }

    public function orderFormOptions(Request $request): JsonResponse
    {
        $refused = Authorizer::refusal($request, Authorizer::SEE);
        if ($refused !== null) {
            return $refused;
        }
        $customer = $request->query('customer');

        return $this->respond(fn () => (new OrderFormOptions($this->company()))->for(is_string($customer) ? $customer : null));
    }

    /**
     * What each service adds to the order being filled in. The body is the order form's quote request
     * (payload, distance, scheduled_at, meta.extended_service_rates).
     */
    public function servicePrices(Request $request): JsonResponse
    {
        $refused = Authorizer::refusal($request, Authorizer::SEE);
        if ($refused !== null) {
            return $refused;
        }

        return $this->respond(function () use ($request): array {
            $subject = (new RequestReader())->read($request);
            if ($subject === null || $subject->company !== $this->company()) {
                return ['prices' => []];
            }
            $keys = [];
            foreach ((new OrderFormOptions($subject->company))->for($subject->customerUuid)['attributes'] as $attribute) {
                if ($attribute['service']) {
                    $keys[] = $attribute['key'];
                }
            }

            return ['prices' => (new ServicePrices(Container::getInstance()->make(QuotePricer::class)))->for($subject, $keys)];
        });
    }
}
