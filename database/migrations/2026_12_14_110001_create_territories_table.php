<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('territories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('parent_id')->nullable()->constrained('territories')->restrictOnDelete();
            $table->foreignId('province_id')->nullable()->constrained()->restrictOnDelete();
            $table->enum('level', ['district', 'sub_district', 'block', 'village', 'urban_local_body']);
            $table->string('code', 20);
            $table->string('census_code', 10)->nullable();
            $table->string('name_en', 150);
            $table->string('name_ta', 150)->nullable();
            $table->boolean('is_active')->default(true);
            $table->unique(['level', 'code']);
            $table->index(['level', 'parent_id']);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('territories');
    }
};
