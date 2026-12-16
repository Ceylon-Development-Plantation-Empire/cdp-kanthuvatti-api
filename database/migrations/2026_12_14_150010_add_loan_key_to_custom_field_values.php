<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('custom_field_values', fn (Blueprint $table) => $table->foreign('loan_id')->references('id')->on('loans')->cascadeOnDelete());
    }

    public function down(): void
    {
        Schema::table('custom_field_values', fn (Blueprint $table) => $table->dropForeign(['loan_id']));
    }
};
