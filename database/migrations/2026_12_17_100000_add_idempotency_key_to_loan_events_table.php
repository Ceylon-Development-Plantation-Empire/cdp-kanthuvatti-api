<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A retry of a disbursement carries the key of the first try and finds that event instead of making a second.
        Schema::table('loan_events', function (Blueprint $table) {
            $table->string('idempotency_key', 100)->nullable()->unique()->after('effective_on');
        });
    }

    public function down(): void
    {
        Schema::table('loan_events', function (Blueprint $table) {
            $table->dropColumn('idempotency_key');
        });
    }
};
