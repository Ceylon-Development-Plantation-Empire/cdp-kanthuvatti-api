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
        Schema::create('group_memberships', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('member_id');
            $table->unsignedBigInteger('group_id');
            $table->unsignedBigInteger('branch_id');
            $table->date('joined_on');
            $table->date('left_on')->nullable();
            $table->text('exit_reason')->nullable();
            $table->tinyInteger('active_key')->nullable()->storedAs('IF(left_on IS NULL, 1, NULL)');
            $table->timestamps();
            $table->unique(['member_id', 'active_key']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('group_memberships');
    }
};
