<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What ended an approval, kept on the approval itself: which event, which payment or loan, the balance at that moment,
 * and who did it. The approval's own columns (who approved, when, why, for how much) are never changed.
 * Only adds columns, all empty for an existing row: no historical record is touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('loan_eligibility_overrides', function (Blueprint $table) {
            // payment_reversed: a reversal raised the debt of the earlier loan above what was approved.
            // loan_written_off: another loan of the member was written off, and this approval does not cover it.
            $table->string('invalidation_event', 30)->nullable()->after('invalidation_reason');
            $table->foreignId('invalidating_payment_id')->nullable()->after('invalidation_event')->constrained('loan_payments')->nullOnDelete();
            $table->string('invalidating_receipt_no', 40)->nullable()->after('invalidating_payment_id');
            $table->foreignId('invalidating_loan_id')->nullable()->after('invalidating_receipt_no')->constrained('loans')->nullOnDelete();
            $table->string('invalidating_loan_no', 40)->nullable()->after('invalidating_loan_id');
            $table->decimal('balance_at_invalidation', 14, 2)->nullable()->after('invalidating_loan_no');
            $table->foreignId('invalidated_by')->nullable()->after('balance_at_invalidation')->constrained('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('loan_eligibility_overrides', function (Blueprint $table) {
            $table->dropConstrainedForeignId('invalidated_by');
            $table->dropConstrainedForeignId('invalidating_loan_id');
            $table->dropConstrainedForeignId('invalidating_payment_id');
            $table->dropColumn(['invalidation_event', 'invalidating_receipt_no', 'invalidating_loan_no', 'balance_at_invalidation']);
        });
    }
};
