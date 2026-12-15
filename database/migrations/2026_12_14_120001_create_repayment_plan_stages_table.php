<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('repayment_plan_stages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('repayment_plan_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('stage_no');
            $table->string('name', 60);
            $table->unsignedSmallInteger('from_period');
            $table->unsignedSmallInteger('to_period');
            $table->decimal('interest_value', 14, 4);
            $table->decimal('principal_value', 14, 4);
            $table->timestamps();
            $table->unique(['repayment_plan_id', 'stage_no']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('repayment_plan_stages');
    }
};
