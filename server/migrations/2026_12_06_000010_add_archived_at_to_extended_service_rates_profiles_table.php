<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * A profile that is archived is hidden from the pickers and can't be chosen as the default or by a
     * customer; its versions are kept.
     */
    public function up(): void
    {
        Schema::table('extended_service_rates_profiles', function (Blueprint $table) {
            $table->timestamp('archived_at')->nullable()->after('current_version');
        });
    }

    public function down(): void
    {
        Schema::table('extended_service_rates_profiles', function (Blueprint $table) {
            $table->dropColumn('archived_at');
        });
    }
};
