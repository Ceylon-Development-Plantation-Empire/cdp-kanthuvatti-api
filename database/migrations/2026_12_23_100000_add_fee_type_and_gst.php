<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('repayment_plans', function (Blueprint $table) {
            $table->string('fee_type', 10)->default('percentage')->after('fee_rate_max');
            $table->decimal('fee_amount', 14, 2)->nullable()->after('fee_type');
            $table->boolean('gst_applicable')->default(false)->after('fee_round_to');
            $table->decimal('gst_rate', 5, 2)->nullable()->after('gst_applicable');
        });
        // The GST part of a fee payment; the payment's amount is the charge and the GST together.
        Schema::table('loan_payments', function (Blueprint $table) {
            $table->decimal('gst_amount', 14, 2)->default(0)->after('amount');
        });
    }

    public function down(): void
    {
        Schema::table('repayment_plans', fn (Blueprint $table) => $table->dropColumn(['fee_type', 'fee_amount', 'gst_applicable', 'gst_rate']));
        Schema::table('loan_payments', fn (Blueprint $table) => $table->dropColumn('gst_amount'));
    }
};
