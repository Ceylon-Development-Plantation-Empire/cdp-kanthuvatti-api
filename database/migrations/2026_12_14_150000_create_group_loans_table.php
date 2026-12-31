<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('group_loans', function (Blueprint $table) {
            $table->id();
            $table->string('group_loan_no', 40)->unique();
            $table->foreignId('member_group_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('repayment_plan_id')->constrained()->restrictOnDelete();
            $table->decimal('amount_per_member', 14, 2);
            $table->decimal('interest_rate', 7, 4);
            $table->decimal('fee_rate', 7, 4);
            $table->date('loan_date');
            $table->string('purpose', 500);
            $table->string('place', 150)->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('group_loans');
    }
};
