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
        Schema::create('generated_documents', function (Blueprint $table) {
            $table->id();
            $table->string('document_no')->unique();
            $table->foreignId('template_id');
            $table->string('documentable_type');
            $table->unsignedBigInteger('documentable_id');
            $table->string('locale');
            $table->json('data_snapshot');
            $table->string('file_path');
            $table->string('sha256');
            $table->smallInteger('pages');
            $table->enum('signed_status', ['not_required', 'awaiting', 'uploaded', 'verified', 'rejected']);
            $table->unsignedBigInteger('generated_by');
            $table->timestamp('generated_at');
            $table->smallInteger('print_count')->default(0);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('generated_documents');
    }
};
