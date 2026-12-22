<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who allowed a new loan to go ahead although the member still owes a written-off loan, and why.
 * One row for each new loan and each earlier written-off loan it covers. Rows are never deleted;
 * a later approval marks the older ones superseded.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('loan_eligibility_overrides', function (Blueprint $table) {
            $table->id();
            // The rows made by one approval share this reference.
            $table->uuid('approval_ref')->index();
            // A forming loan can be deleted: the row stays, with loan_no to say which loan it was.
            $table->foreignId('loan_id')->nullable()->constrained('loans')->nullOnDelete();
            $table->string('loan_no', 40);
            $table->foreignId('group_loan_id')->nullable()->constrained('group_loans')->nullOnDelete();
            $table->foreignId('member_id')->constrained('members')->restrictOnDelete();
            $table->foreignId('written_off_loan_id')->constrained('loans')->restrictOnDelete();
            $table->string('written_off_loan_no', 40);
            // The status of the new loan when this was approved.
            $table->string('granted_at_status', 20);
            $table->decimal('balance_at_approval', 14, 2);
            $table->string('reason', 500);
            $table->foreignId('approved_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('approved_at');
            $table->enum('status', ['valid', 'superseded', 'invalidated'])->default('valid');
            $table->string('invalidation_reason', 500)->nullable();
            $table->timestamp('invalidated_at')->nullable();
            $table->unsignedBigInteger('superseded_by_id')->nullable();
            // One valid approval for each loan and earlier loan: a second one at the same moment is refused by the database.
            $table->unsignedTinyInteger('valid_marker')->nullable()->storedAs("case when status = 'valid' then 1 else null end");
            $table->unique(['loan_id', 'written_off_loan_id', 'valid_marker'], 'loan_override_one_valid');
            $table->index('member_id');
            $table->index('written_off_loan_id');
        });
        Schema::table('loan_eligibility_overrides', function (Blueprint $table) {
            $table->foreign('superseded_by_id')->references('id')->on('loan_eligibility_overrides')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('loan_eligibility_overrides');
    }
};
