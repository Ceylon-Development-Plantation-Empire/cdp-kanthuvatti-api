<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('generated_documents', function (Blueprint $table) {
            $table->id();
            $table->string('document_no', 60)->unique();
            $table->foreignId('document_template_id')->constrained()->restrictOnDelete();
            $table->foreignId('loan_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('group_loan_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('member_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('collection_sheet_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('locale', 5);
            $table->json('data_snapshot');
            $table->string('file_path');
            $table->char('sha256', 64);
            $table->unsignedSmallInteger('pages');
            $table->unsignedInteger('print_count')->default(0);
            $table->foreignId('generated_by')->constrained('users')->restrictOnDelete();
            $table->enum('signed_status', ['not_required', 'awaiting', 'uploaded', 'verified', 'rejected'])->default('not_required');
            $table->string('signed_file_path')->nullable();
            $table->foreignId('signed_uploaded_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('signed_uploaded_at')->nullable();
            $table->foreignId('signed_reviewed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('signed_reviewed_at')->nullable();
            $table->string('signed_remarks', 500)->nullable();
            $table->timestamps();
        });
        DB::statement('ALTER TABLE generated_documents ADD CONSTRAINT generated_documents_one_owner CHECK (
            (loan_id IS NOT NULL) + (group_loan_id IS NOT NULL) + (member_id IS NOT NULL) + (collection_sheet_id IS NOT NULL) = 1
        )');
    }

    public function down(): void
    {
        Schema::dropIfExists('generated_documents');
    }
};
