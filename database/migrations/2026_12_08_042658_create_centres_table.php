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
        Schema::create('centres', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('branch_id');
            $table->string('code')->unique();
            $table->string('name');
            $table->string('village')->nullable();
            $table->string('default_meeting_day')->nullable();
            $table->string('meeting_place')->nullable();
            $table->unsignedBigInteger('field_officer_user_id')->nullable();
            $table->date('formed_on');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('centres');
    }
};
