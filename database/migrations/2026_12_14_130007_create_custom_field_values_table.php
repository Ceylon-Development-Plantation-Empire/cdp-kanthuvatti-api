<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('custom_field_values', function (Blueprint $table) {
            $table->id();
            $table->foreignId('custom_field_id')->constrained()->restrictOnDelete();
            $table->foreignId('member_id')->nullable()->constrained()->cascadeOnDelete();
            // The loans table arrives in Phase 5, which adds this foreign key.
            $table->unsignedBigInteger('loan_id')->nullable();
            $table->foreignId('member_group_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('centre_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('value_text', 500)->nullable();
            $table->decimal('value_number', 18, 4)->nullable();
            $table->date('value_date')->nullable();
            $table->boolean('value_bool')->nullable();
            $table->foreignId('updated_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            foreach (['member_id', 'loan_id', 'member_group_id', 'centre_id'] as $owner) {
                $table->unique(['custom_field_id', $owner]);
            }
            foreach (['value_text', 'value_number', 'value_date'] as $value) {
                $table->index(['custom_field_id', $value]);
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('custom_field_values');
    }
};
