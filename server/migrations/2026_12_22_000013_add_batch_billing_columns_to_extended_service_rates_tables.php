<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * Which customers are billed by the period (none until set), and the price kept for their orders,
     * which have no bought quote to keep it in.
     */
    public function up(): void
    {
        Schema::table('extended_service_rates_customers', function (Blueprint $table) {
            $table->string('billing_schedule', 20)->nullable()->after('overrides');
        });
        Schema::table('extended_service_rates_order_ratings', function (Blueprint $table) {
            $table->json('batch_lines')->nullable()->after('quote_uuid');
            $table->string('currency', 3)->nullable()->after('batch_lines');
            $table->json('priced_charges')->nullable()->after('currency');
        });
    }

    public function down(): void
    {
        Schema::table('extended_service_rates_customers', function (Blueprint $table) {
            $table->dropColumn('billing_schedule');
        });
        Schema::table('extended_service_rates_order_ratings', function (Blueprint $table) {
            $table->dropColumn(['batch_lines', 'currency', 'priced_charges']);
        });
    }
};
