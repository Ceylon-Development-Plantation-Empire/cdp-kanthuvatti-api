<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('collection_sheet_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('collection_sheet_id')->constrained()->cascadeOnDelete();
            $table->foreignId('loan_installment_id')->constrained()->restrictOnDelete();
            $table->decimal('expected_amount', 14, 2);
            $table->unique(['collection_sheet_id', 'loan_installment_id'], 'sheet_lines_sheet_installment_unique');
            $table->timestamps();
        });
        Schema::table('loan_payments', function (Blueprint $table) {
            $table->foreign('collection_sheet_line_id')->references('id')->on('collection_sheet_lines')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('loan_payments', function (Blueprint $table) {
            $table->dropForeign(['collection_sheet_line_id']);
        });
        Schema::dropIfExists('collection_sheet_lines');
    }
};
