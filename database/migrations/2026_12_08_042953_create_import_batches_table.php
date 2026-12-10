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
        Schema::create('import_batches', function (Blueprint $table) {
            $table->id();
            $table->string('importer');
            $table->string('file_path');
            $table->enum('status', ['uploaded', 'validating', 'validated', 'committing', 'committed', 'failed']);
            $table->integer('total_rows');
            $table->integer('valid_rows');
            $table->integer('invalid_rows');
            $table->enum('mode', ['all_or_nothing', 'skip_invalid']);
            $table->unsignedBigInteger('created_by');
            $table->unsignedBigInteger('committed_by')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('import_batches');
    }
};
