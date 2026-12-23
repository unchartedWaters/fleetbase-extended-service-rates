<?php

namespace Fleetbase\ExtendedServiceRates\Orders;

/**
 * The Fleet-Ops, Ledger and core columns the raw queries in server/src read, by table
 * (FleetOpsOrderSource, StoreContext, ItemEnricher, RequestReader, RateListStore, Admin/*,
 * PriceOrderOnReady). .github/fleetbase-compat/check_install.sh checks them against a booted
 * Fleetbase. Add a column here when a raw query starts using it. Tables starting with ledger_
 * exist only when Ledger is installed.
 */
final class RequiredColumns
{
    public const TABLES = [
        'order_configs'        => ['uuid', 'company_uuid', 'meta'],
        'orders'               => ['uuid', 'status', 'order_config_uuid', 'public_id', 'company_uuid', 'customer_uuid', 'customer_type', 'purchase_rate_uuid', 'payload_uuid', 'distance', 'meta', 'scheduled_at', 'created_at', 'deleted_at'],
        'entities'             => ['id', 'payload_uuid', 'type', 'weight', 'weight_unit', 'length', 'width', 'height', 'dimensions_unit', 'meta', 'deleted_at'],
        'contacts'             => ['uuid', 'public_id', 'company_uuid', 'type', 'name', 'deleted_at'],
        'users'                => ['uuid', 'name'],
        'purchase_rates'       => ['id', 'uuid', 'company_uuid', 'payload_uuid', 'service_quote_uuid', 'meta', 'created_at', 'deleted_at'],
        'service_quotes'       => ['uuid', 'company_uuid', 'amount', 'currency', 'meta', 'deleted_at'],
        'service_quote_items'  => ['id', 'service_quote_uuid', 'code', 'details', 'amount', 'deleted_at'],
        'ledger_invoices'      => ['uuid', 'company_uuid', 'order_uuid', 'deleted_at'],
        'ledger_invoice_items' => ['id', 'uuid', 'invoice_uuid', 'meta', 'deleted_at'],
    ];
}
