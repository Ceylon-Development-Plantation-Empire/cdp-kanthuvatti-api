<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('document_types', function (Blueprint $table) {
            // File extensions this type accepts. Null = the setting documents.allowed_mimes.
            $table->json('allowed_mimes')->nullable()->after('description');
            // Size limit in KB. Null = the setting documents.max_upload_kb.
            $table->unsignedInteger('max_upload_kb')->nullable()->after('allowed_mimes');
            // A reusable type that is already verified on the member satisfies a loan's requirement without a new upload.
            $table->boolean('is_reusable')->default(true)->after('max_upload_kb');
        });
    }

    public function down(): void
    {
        Schema::table('document_types', function (Blueprint $table) {
            $table->dropColumn(['allowed_mimes', 'max_upload_kb', 'is_reusable']);
        });
    }
};
