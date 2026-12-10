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
        Schema::create('signed_copy_uploads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('generated_document_id');
            $table->string('file_path');
            $table->string('mime');
            $table->smallInteger('pages');
            $table->string('sha256');
            $table->unsignedBigInteger('uploaded_by');
            $table->timestamp('uploaded_at');
            $table->enum('review_status', ['pending', 'verified', 'rejected']);
            $table->unsignedBigInteger('reviewed_by')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('review_remarks')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('signed_copy_uploads');
    }
};
