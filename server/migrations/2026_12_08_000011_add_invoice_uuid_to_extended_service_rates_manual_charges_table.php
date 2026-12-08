<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * The invoice a charge added after pricing was billed on; null when the charge went into the order's
     * price or the order had no invoice.
     */
    public function up(): void
    {
        Schema::table('extended_service_rates_manual_charges', function (Blueprint $table) {
            $table->char('invoice_uuid', 36)->nullable()->after('note');
        });
    }

    public function down(): void
    {
        Schema::table('extended_service_rates_manual_charges', function (Blueprint $table) {
            $table->dropColumn('invoice_uuid');
        });
    }
};
