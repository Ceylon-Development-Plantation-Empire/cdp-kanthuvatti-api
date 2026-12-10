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
        Schema::create('group_repayment_setting_history', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('group_id');
            $table->json('old_values');
            $table->json('new_values');
            $table->date('effective_from');
            $table->text('reason')->nullable();
            $table->unsignedBigInteger('changed_by');
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('group_repayment_setting_history');
    }
};
