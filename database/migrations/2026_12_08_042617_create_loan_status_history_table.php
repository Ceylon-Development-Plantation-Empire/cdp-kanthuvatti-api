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
        Schema::create('loan_status_history', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('loan_id');
            $table->enum('from_status', ['draft', 'submitted', 'awaiting_signed_copies', 'in_approval', 'approved', 'disbursed', 'closed', 'rejected', 'cancelled', 'written_off']);
            $table->enum('to_status', ['draft', 'submitted', 'awaiting_signed_copies', 'in_approval', 'approved', 'disbursed', 'closed', 'rejected', 'cancelled', 'written_off']);
            $table->text('reason')->nullable();
            $table->unsignedBigInteger('changed_by');
            $table->timestamp('changed_at');
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('loan_status_history');
    }
};
