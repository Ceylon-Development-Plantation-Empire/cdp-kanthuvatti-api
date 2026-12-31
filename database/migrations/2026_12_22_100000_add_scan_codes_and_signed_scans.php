<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/** The random code printed in each form's QR, and the scans uploaded to be matched to their forms. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('generated_documents', function (Blueprint $table) {
            $table->string('scan_token', 40)->nullable()->unique()->after('document_no');
            $table->timestamp('scan_revoked_at')->nullable()->after('scan_token');
        });

        // Only the new column is filled: nothing else on an existing row changes.
        DB::table('generated_documents')->whereNull('scan_token')->orderBy('id')->pluck('id')
            ->each(fn ($id) => DB::table('generated_documents')->where('id', $id)->update(['scan_token' => Str::random(32)]));

        Schema::create('signed_scans', function (Blueprint $table) {
            $table->id();
            $table->string('original_name');
            $table->string('file_path');
            $table->char('sha256', 64);
            $table->string('status', 20)->index(); // matched or needs_matching
            $table->string('reason', 30)->nullable();
            $table->foreignId('generated_document_id')->nullable()->constrained();
            $table->foreignId('uploaded_by')->constrained('users');
            $table->foreignId('matched_by')->nullable()->constrained('users');
            $table->timestamp('matched_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('signed_scans');
        Schema::table('generated_documents', function (Blueprint $table) {
            $table->dropUnique(['scan_token']);
            $table->dropColumn(['scan_token', 'scan_revoked_at']);
        });
    }
};
