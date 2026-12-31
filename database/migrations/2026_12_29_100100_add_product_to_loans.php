<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** The product a loan was made under, and what it said at that time. Older loans have none. */
return new class extends Migration
{
    private const TABLES = ['loans', 'group_loans'];

    public function up(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->foreignId('loan_type_id')->nullable()->constrained()->restrictOnDelete();
                $table->foreignId('loan_product_id')->nullable()->constrained()->restrictOnDelete();
                $table->json('product_snapshot')->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $name) {
            if (DB::table($name)->whereNotNull('loan_product_id')->exists()) {
                throw new RuntimeException('Loans have been made under a loan product; this migration cannot be rolled back.');
            }
        }
        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropConstrainedForeignId('loan_product_id');
                $table->dropConstrainedForeignId('loan_type_id');
                $table->dropColumn('product_snapshot');
            });
        }
    }
};
