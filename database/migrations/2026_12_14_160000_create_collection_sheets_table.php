<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('collection_sheets', function (Blueprint $table) {
            $table->id();
            $table->string('sheet_no', 40)->unique();
            $table->foreignId('centre_id')->constrained()->restrictOnDelete();
            $table->date('collection_date');
            $table->enum('status', ['draft', 'submitted', 'verified'])->default('draft');
            $table->foreignId('collected_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('submitted_at')->nullable();
            $table->foreignId('verified_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('verified_at')->nullable();
            $table->string('remarks', 500)->nullable();
            $table->string('backdate_reason', 500)->nullable();
            $table->unique(['centre_id', 'collection_date']);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('collection_sheets');
    }
};
