<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('loans', function (Blueprint $table) {
            $table->id();
            $table->string('loan_no', 40)->unique();
            $table->string('legacy_no', 40)->nullable()->unique();
            $table->foreignId('member_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('member_group_id')->constrained()->restrictOnDelete();
            $table->foreignId('group_loan_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('repayment_plan_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('plan_version');
            $table->json('terms_snapshot');
            $table->decimal('principal', 14, 2);
            $table->decimal('interest_rate', 7, 4);
            $table->decimal('fee_rate', 7, 4);
            $table->date('loan_date');
            $table->string('purpose', 500);
            $table->string('place', 150)->nullable();
            $table->unsignedSmallInteger('credit_score_at_application')->nullable();
            $table->string('rate_override_reason', 500)->nullable();
            $table->foreignId('rate_override_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('payout_mode', 30)->nullable();
            $table->string('payout_reference', 100)->nullable();
            $table->enum('status', ['forming', 'review', 'in_approval', 'approved', 'on_hold', 'disbursed', 'closed', 'rejected', 'cancelled', 'written_off'])->default('forming')->index();
            // One open loan per member: finished loans leave the unique index.
            $table->unsignedTinyInteger('open_marker')->nullable()->storedAs("case when status in ('closed', 'rejected', 'cancelled', 'written_off') then null else 1 end");
            $table->unique(['member_id', 'open_marker']);
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('loans');
    }
};
