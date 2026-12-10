<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** What the paper application form needs on top of the original loans table. Additive only. */
    public function up(): void
    {
        Schema::table('loans', function (Blueprint $table) {
            $table->unsignedSmallInteger('tenure_periods')->nullable();
            $table->date('loan_date')->nullable();
            $table->string('amount_words', 200)->nullable();
            $table->string('place', 100)->nullable();
            $table->unsignedTinyInteger('approved_levels')->default(0);
            $table->unsignedBigInteger('created_by')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('loans', function (Blueprint $table) {
            $table->dropColumn(['tenure_periods', 'loan_date', 'amount_words', 'place', 'approved_levels', 'created_by']);
        });
    }
};
