<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('member_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('member_id')->constrained()->cascadeOnDelete();
            $table->enum('event', ['created', 'updated', 'submitted', 'reviewed', 'approved', 'put_on_hold', 'reopen_requested', 'reopen_accepted', 'reopen_refused', 'rejected', 'auto_rejected', 'disbursed', 'rescheduled', 'cancelled', 'written_off', 'closed']);
            $table->string('from_status', 20)->nullable();
            $table->string('to_status', 20);
            $table->unsignedSmallInteger('level_no')->nullable();
            $table->string('reason', 500)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->restrictOnDelete();
            $table->timestamp('occurred_at');
            $table->index(['member_id', 'occurred_at']);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('member_events');
    }
};
