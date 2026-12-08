<?php

namespace Fleetbase\ExtendedServiceRates\Http\Controllers\Internal\v1;

use Fleetbase\ExtendedServiceRates\Admin\Charges;
use Fleetbase\ExtendedServiceRates\Invoices\LedgerInvoices;
use Fleetbase\ExtendedServiceRates\Support\Authorizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * An order's manual charges: listed, added and removed. Adding and removing need "manage
 * manual-charge" (or the extension's wildcard). Listing is also open to "manage rating-profile" and
 * "manage rate-list", which already read every customer's prices; "see extension" alone is not.
 */
class ManualChargeController extends ConsoleController
{
    public function index(Request $request, string $order): JsonResponse
    {
        $refused = Authorizer::refusal($request, Authorizer::CHARGES, Authorizer::PROFILES, Authorizer::RATE_LISTS);
        if ($refused !== null) {
            return $refused;
        }

        return $this->respond(fn () => $this->charges()->list($order) + ['offered' => $this->charges()->offered($order)]);
    }

    public function store(Request $request, string $order): JsonResponse
    {
        $refused = Authorizer::refusal($request, Authorizer::CHARGES);
        if ($refused !== null) {
            return $refused;
        }

        return $this->respond(function () use ($request, $order): array {
            /** @var array<string, mixed> $input */
            $input = $request->only(['charge_key', 'timezone', 'quantity', 'amount', 'line_name', 'note']);

            return $this->charges()->add($order, $input, $this->user());
        }, 201);
    }

    public function destroy(Request $request, string $uuid): JsonResponse
    {
        $refused = Authorizer::refusal($request, Authorizer::CHARGES);
        if ($refused !== null) {
            return $refused;
        }

        return $this->respond(fn () => $this->charges()->remove($uuid, $this->user()));
    }

    private function charges(): Charges
    {
        return new Charges($this->company(), null, LedgerInvoices::make());
    }
}
