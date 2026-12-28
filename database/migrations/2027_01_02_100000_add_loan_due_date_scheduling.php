<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Due dates are chosen loan by loan. The centre's old meeting day is kept, but nothing asks for it any more. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('centres', function (Blueprint $table) {
            $table->unsignedTinyInteger('meeting_day')->nullable()->change();
        });
        Schema::table('loans', function (Blueprint $table) {
            $table->string('schedule_method', 10)->nullable();
            $table->json('planned_due_dates')->nullable();
        });
        Schema::create('loan_due_date_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('loan_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('installment_no');
            $table->date('old_date')->nullable();
            $table->date('new_date');
            $table->string('reason', 500)->nullable();
            $table->foreignId('user_id')->constrained();
            $table->timestamp('created_at');
        });
    }

    /** meeting_day stays nullable: centres made since have none. */
    public function down(): void
    {
        Schema::dropIfExists('loan_due_date_changes');
        Schema::table('loans', function (Blueprint $table) {
            $table->dropColumn(['schedule_method', 'planned_due_dates']);
        });
    }
};
