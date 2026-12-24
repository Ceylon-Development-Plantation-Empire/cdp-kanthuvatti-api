<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('group_loans', function (Blueprint $table) {
            // separate: the same amount and a loan of their own for each member (as before).
            // shared: one group loan, with a fixed share for each member.
            $table->enum('structure', ['separate', 'shared'])->default('separate')->after('branch_id');
            $table->decimal('amount_per_member', 14, 2)->nullable()->change();
        });

        // Append-only. One row for each member share a payment or a reversal touched.
        Schema::create('group_share_entries', function (Blueprint $table) {
            $table->id();
            $table->uuid('batch')->index(); // the transaction reference: one payment to the group loan
            $table->foreignId('group_loan_id')->constrained()->restrictOnDelete();
            $table->foreignId('loan_id')->constrained()->restrictOnDelete();
            $table->foreignId('member_id')->constrained()->restrictOnDelete();
            $table->foreignId('loan_payment_id')->unique()->constrained()->restrictOnDelete();
            $table->enum('allocation', ['member', 'proportional']);
            $table->decimal('amount', 14, 2); // negative for a reversal
            $table->decimal('member_before', 14, 2);
            $table->decimal('member_after', 14, 2);
            $table->decimal('group_before', 14, 2);
            $table->decimal('group_after', 14, 2);
            $table->string('idempotency_key', 64)->nullable()->unique();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('group_share_entries');
        Schema::table('group_loans', fn (Blueprint $table) => $table->dropColumn('structure'));
    }
};
