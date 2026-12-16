<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('loan_witnesses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('loan_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('witness_no');
            $table->string('name', 150);
            $table->string('phone', 20)->nullable();
            $table->string('address', 500)->nullable();
            $table->unique(['loan_id', 'witness_no']);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('loan_witnesses');
    }
};
