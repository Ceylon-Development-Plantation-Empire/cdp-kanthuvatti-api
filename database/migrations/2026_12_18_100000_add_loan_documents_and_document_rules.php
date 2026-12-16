<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('document_types', function (Blueprint $table) {
            // Where the type is collected: on the member, on a loan, or on both.
            $table->enum('applies_to', ['member', 'loan', 'both'])->default('member')->after('slug')->index();
        });

        Schema::table('member_documents', function (Blueprint $table) {
            // A loan document is a member document tied to one loan (null = kept on the member).
            $table->foreignId('loan_id')->nullable()->after('member_id')->constrained()->restrictOnDelete();
            // Deleting hides a document from the lists. The row and the file stay for the audit trail.
            $table->timestamp('deleted_at')->nullable();
            $table->foreignId('deleted_by')->nullable()->constrained('users')->restrictOnDelete();
        });
        // One version counter for each member + type + loan. A generated column lets a plain unique index treat "no loan" as one scope.
        DB::statement('ALTER TABLE member_documents ADD COLUMN loan_scope BIGINT UNSIGNED GENERATED ALWAYS AS (IFNULL(loan_id, 0)) STORED AFTER loan_id');
        Schema::table('member_documents', function (Blueprint $table) {
            // The new index starts with member_id, so the member foreign key keeps an index while the old one is dropped.
            $table->unique(['member_id', 'document_type_id', 'loan_scope', 'version'], 'member_documents_scope_version_unique');
            $table->dropUnique(['member_id', 'document_type_id', 'version']);
        });

        Schema::create('repayment_plan_document_types', function (Blueprint $table) {
            $table->id();
            $table->foreignId('repayment_plan_id')->constrained()->cascadeOnDelete();
            $table->foreignId('document_type_id')->constrained()->restrictOnDelete();
            $table->enum('requirement', ['required', 'optional']);
            $table->timestamps();
            $table->unique(['repayment_plan_id', 'document_type_id'], 'plan_document_type_unique');
        });

        // The old "upload" permission is now "create" (first upload); replacing a file is its own "update".
        DB::table('permissions')->where('name', 'Member Document Upload')->update(['name' => 'Member Document Create']);
    }

    public function down(): void
    {
        DB::table('permissions')->where('name', 'Member Document Create')->update(['name' => 'Member Document Upload']);
        Schema::dropIfExists('repayment_plan_document_types');
        Schema::table('member_documents', function (Blueprint $table) {
            $table->unique(['member_id', 'document_type_id', 'version']);
            $table->dropUnique('member_documents_scope_version_unique');
        });
        DB::statement('ALTER TABLE member_documents DROP COLUMN loan_scope');
        Schema::table('member_documents', function (Blueprint $table) {
            $table->dropConstrainedForeignId('deleted_by');
            $table->dropColumn('deleted_at');
            $table->dropConstrainedForeignId('loan_id');
        });
        Schema::table('document_types', function (Blueprint $table) {
            $table->dropColumn('applies_to');
        });
    }
};
