<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('custom_fields', function (Blueprint $table) {
            $table->id();
            $table->enum('applies_to', ['member', 'loan', 'member_group', 'centre']);
            $table->string('code', 50);
            $table->string('label_ta', 150);
            $table->string('label_en', 150);
            $table->enum('field_type', ['text', 'number', 'date', 'select', 'yes_no', 'phone']);
            $table->json('options')->nullable();
            $table->boolean('is_required')->default(false);
            $table->decimal('min_value', 18, 4)->nullable();
            $table->decimal('max_value', 18, 4)->nullable();
            $table->unsignedSmallInteger('max_length')->nullable();
            $table->string('pattern')->nullable();
            $table->boolean('is_searchable')->default(false);
            $table->boolean('show_in_list')->default(false);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->unique(['applies_to', 'code']);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('custom_fields');
    }
};
