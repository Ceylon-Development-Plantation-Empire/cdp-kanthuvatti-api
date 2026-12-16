<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('approval_levels', function (Blueprint $table) {
            $table->id();
            $table->enum('applies_to', ['loan', 'member']);
            $table->unsignedTinyInteger('level_no');
            $table->string('name');
            $table->foreignId('permission_id')->constrained()->restrictOnDelete();
            $table->decimal('min_amount', 14, 2)->nullable();
            $table->decimal('max_amount', 14, 2)->nullable();
            $table->unsignedSmallInteger('target_days');
            $table->boolean('is_active')->default(true);
            $table->unique(['applies_to', 'level_no']);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('approval_levels');
    }
};
