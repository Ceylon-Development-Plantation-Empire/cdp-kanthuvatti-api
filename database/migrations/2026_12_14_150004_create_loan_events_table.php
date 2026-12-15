<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('loan_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('loan_id')->constrained()->cascadeOnDelete();
            $table->enum('event', ['created', 'updated', 'submitted', 'reviewed', 'approved', 'put_on_hold', 'reopen_requested', 'reopen_accepted', 'reopen_refused', 'rejected', 'auto_rejected', 'disbursed', 'rescheduled', 'cancelled', 'written_off', 'closed', 'reversed']);
            $table->string('from_status', 20)->nullable();
            $table->string('to_status', 20);
            $table->unsignedSmallInteger('level_no')->nullable();
            $table->boolean('risk_acknowledged')->default(false);
            $table->string('reason', 500)->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('occurred_at');
            // The business date of a disbursement, which may be earlier than the day it was entered.
            $table->date('effective_on')->nullable();
            $table->index(['loan_id', 'occurred_at']);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('loan_events');
    }
};
