<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * What has been billed: one batch per customer and period, and each order in at most one batch.
     */
    public function up(): void
    {
        Schema::create('extended_service_rates_batches', function (Blueprint $table) {
            $table->uuid('uuid')->primary();
            $table->char('company_uuid', 36);
            $table->char('customer_uuid', 36);
            $table->date('period_start');
            $table->date('period_end');
            $table->string('currency', 3);
            $table->bigInteger('total');
            $table->json('lines');
            $table->string('invoice_uuid', 191)->nullable();
            $table->timestamps();

            $table->foreign('company_uuid', 'ep_batches_company_fk')
                ->references('uuid')->on('companies')->cascadeOnDelete();
            $table->unique(['company_uuid', 'customer_uuid', 'period_start'], 'ep_batches_period_unique');
        });

        Schema::create('extended_service_rates_batch_shipments', function (Blueprint $table) {
            $table->uuid('uuid')->primary();
            $table->char('company_uuid', 36);
            $table->uuid('batch_uuid');
            $table->char('order_uuid', 36);
            $table->timestamps();

            $table->foreign('company_uuid', 'ep_batch_shipments_company_fk')
                ->references('uuid')->on('companies')->cascadeOnDelete();
            $table->foreign('batch_uuid', 'ep_batch_shipments_batch_fk')
                ->references('uuid')->on('extended_service_rates_batches')->cascadeOnDelete();
            $table->unique('order_uuid', 'ep_batch_shipments_order_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('extended_service_rates_batch_shipments');
        Schema::dropIfExists('extended_service_rates_batches');
    }
};
