<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('document_templates', function (Blueprint $table) {
            $table->enum('status', ['draft', 'published'])->default('published');
            $table->json('layout')->nullable();
        });
        // Which version printed a document, kept even if template rows are ever tidied up.
        Schema::table('generated_documents', fn (Blueprint $table) => $table->unsignedSmallInteger('template_version')->nullable());
        DB::statement('UPDATE generated_documents d JOIN document_templates t ON t.id = d.template_id SET d.template_version = t.version');

        $now = now();
        DB::table('document_templates')->insert([
            'code' => 'collection_sheet', 'version' => 1, 'paper' => 'A4', 'orientation' => 'P', 'requires_signed_copy' => false,
            'is_active' => true, 'effective_from' => $now->toDateString(), 'created_at' => $now, 'updated_at' => $now,
        ]);
        foreach (require database_path('layouts/defaults.php') as $code => $layout) {
            DB::table('document_templates')->where('code', $code)->update(['layout' => json_encode($layout, JSON_UNESCAPED_UNICODE)]);
        }
    }

    public function down(): void
    {
        DB::table('document_templates')->where('code', 'collection_sheet')->delete();
        DB::table('document_templates')->where('status', 'draft')->delete();
        Schema::table('document_templates', fn (Blueprint $table) => $table->dropColumn(['status', 'layout']));
        Schema::table('generated_documents', fn (Blueprint $table) => $table->dropColumn('template_version'));
    }
};
