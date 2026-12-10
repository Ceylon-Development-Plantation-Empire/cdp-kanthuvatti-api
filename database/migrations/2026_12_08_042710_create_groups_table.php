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
        Schema::create('groups', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('centre_id');
            $table->unsignedBigInteger('branch_id');
            $table->string('code')->unique();
            $table->string('name')->nullable();
            $table->enum('gender_policy', ['female_only', 'male_only', 'mixed']);
            $table->string('repayment_frequency')->nullable();
            $table->smallInteger('repayment_weekday')->nullable();
            $table->smallInteger('repayment_month_day')->nullable();
            $table->smallInteger('fixed_tenure_periods')->nullable();
            $table->date('formed_on');
            $table->enum('status', ['forming', 'active', 'dissolved']);
            $table->timestamps();
            $table->unique(['centre_id', 'code']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('groups');
    }
};
