<?php

namespace Fleetbase\ExtendedServiceRates\Providers;

use Fleetbase\ExtendedServiceRates\Invoices\InvoiceGateway;
use Fleetbase\ExtendedServiceRates\Invoices\LedgerInvoices;
use Fleetbase\ExtendedServiceRates\Invoices\Registration as Invoices;
use Fleetbase\ExtendedServiceRates\Orders\FleetOpsOrderSource;
use Fleetbase\ExtendedServiceRates\Orders\FleetOpsQuoteSink;
use Fleetbase\ExtendedServiceRates\Orders\OrderPricer;
use Fleetbase\ExtendedServiceRates\Orders\OrderSource;
use Fleetbase\ExtendedServiceRates\Orders\QuotePricer;
use Fleetbase\ExtendedServiceRates\Orders\QuoteSink;
use Fleetbase\ExtendedServiceRates\Orders\Registration as Orders;
use Fleetbase\ExtendedServiceRates\Quotes\Registration as Quotes;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;

/** What the provider adds to Fleet-Ops' order flow: the three bindings, then the three hooks. */
final class Wiring
{
    public static function bind(Container $app): void
    {
        $app->bind(OrderSource::class, FleetOpsOrderSource::class);
        $app->bind(QuotePricer::class, OrderPricer::class);
        $app->bind(QuoteSink::class, FleetOpsQuoteSink::class);
        // null without Ledger
        $app->bind(InvoiceGateway::class, static fn () => LedgerInvoices::make());
    }

    public static function boot(Dispatcher $events): void
    {
        Orders::register($events);
        Quotes::register($events);
        Invoices::register();
    }
}
