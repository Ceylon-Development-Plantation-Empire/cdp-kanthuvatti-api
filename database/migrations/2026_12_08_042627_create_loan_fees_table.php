<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('loan_fees', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('loan_id');
            $table->foreignId('product_fee_id')->nullable();
            $table->decimal('amount', 14, 2);
            $table->decimal('gst_amount', 14, 2)->default(0);
            $table->enum('collect_mode', ['upfront', 'deduct']);
            $table->string('receipt_no')->nullable();
            $table->date('collected_at')->nullable();
            $table->unsignedBigInteger('collected_by')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('loan_fees');
    }
};
