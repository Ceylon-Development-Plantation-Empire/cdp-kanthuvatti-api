<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('loan_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('loan_id')->constrained()->restrictOnDelete();
            $table->string('receipt_no', 40)->unique();
            $table->enum('payment_type', ['repayment', 'fee', 'group_cover', 'reversal']);
            $table->decimal('amount', 14, 2);
            $table->date('collected_on');
            $table->foreignId('payer_member_id')->nullable()->constrained('members')->restrictOnDelete();
            // The foreign key is added with the collection sheet tables.
            $table->unsignedBigInteger('collection_sheet_line_id')->nullable();
            $table->foreignId('reversal_of_id')->nullable()->constrained('loan_payments')->restrictOnDelete();
            $table->foreignId('collected_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('entered_by')->constrained('users')->restrictOnDelete();
            $table->string('reason', 500)->nullable();
            $table->string('idempotency_key', 100)->nullable()->unique();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('loan_payments');
    }
};
