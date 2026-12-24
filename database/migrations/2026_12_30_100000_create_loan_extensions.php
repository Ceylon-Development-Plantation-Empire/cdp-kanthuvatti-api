<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('loan_extensions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('loan_id')->constrained()->restrictOnDelete();
            // Set when the extension was asked for the whole shared group loan: its member rows share one ref.
            $table->foreignId('group_loan_id')->nullable()->constrained()->restrictOnDelete();
            $table->uuid('group_ref')->nullable()->index();
            $table->enum('status', ['requested', 'approved', 'rejected'])->default('requested');
            // Numbered when approved; a rejected request uses up no number.
            $table->unsignedSmallInteger('cycle_no')->nullable();
            // 1 while requested, then null: one open request per loan.
            $table->unsignedTinyInteger('open_marker')->nullable();
            $table->enum('basis', ['original', 'outstanding']);
            $table->enum('method', ['percentage', 'weekly']);
            $table->enum('missed_method', ['carry_forward', 'recalculate', 'overdue']);
            $table->decimal('rate', 9, 4)->nullable();
            $table->decimal('weekly_amount', 14, 2)->nullable();
            $table->unsignedSmallInteger('installments');
            $table->decimal('principal_each', 14, 2)->nullable();
            $table->date('first_due_date');
            // What the figures were worked out from, taken under the loan lock.
            $table->decimal('reference_principal', 14, 2);
            $table->decimal('outstanding_principal', 14, 2);
            $table->decimal('basis_amount', 14, 2);
            $table->decimal('interest_amount', 14, 2);
            $table->json('before_rows');
            $table->json('after_rows');
            $table->string('schedule_hash', 64);
            $table->string('reason', 500);
            $table->string('idempotency_key', 64)->nullable()->unique();
            $table->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('decided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_reason', 500)->nullable();
            $table->timestamps();
            $table->unique(['loan_id', 'cycle_no']);
            $table->unique(['loan_id', 'open_marker']);
        });

        // "moved": an instalment whose unpaid amount an extension put onto new instalments.
        Schema::table('loan_installments', function (Blueprint $table) {
            $table->enum('status', ['due', 'partial', 'paid', 'waived', 'moved'])->default('due')->change();
        });
        Schema::table('loan_events', function (Blueprint $table) {
            $table->enum('event', ['created', 'updated', 'submitted', 'reviewed', 'approved', 'put_on_hold', 'reopen_requested', 'reopen_accepted', 'reopen_refused', 'rejected', 'auto_rejected', 'disbursed', 'rescheduled', 'cancelled', 'written_off', 'closed', 'reversed', 'extended'])->change();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('loan_extensions');
    }
};
