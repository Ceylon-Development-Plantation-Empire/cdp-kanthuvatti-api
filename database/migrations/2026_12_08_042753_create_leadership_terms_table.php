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
        Schema::create('leadership_terms', function (Blueprint $table) {
            $table->id();
            $table->string('leadable_type');
            $table->unsignedBigInteger('leadable_id');
            $table->unsignedBigInteger('member_id');
            $table->enum('role', ['leader', 'vice_leader', 'centre_leader', 'centre_deputy']);
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->text('reason')->nullable();
            $table->tinyInteger('active_key')->nullable()->storedAs('IF(effective_to IS NULL, 1, NULL)');
            $table->unique(['leadable_type', 'leadable_id', 'role', 'active_key'], 'leadership_terms_active_unique');
            $table->index(['leadable_type', 'leadable_id', 'role', 'effective_from', 'effective_to'], 'leadership_terms_lookup_idx');
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('leadership_terms');
    }
};
