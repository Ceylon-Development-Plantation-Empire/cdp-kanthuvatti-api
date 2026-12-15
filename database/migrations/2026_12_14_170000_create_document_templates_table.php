<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('document_templates', function (Blueprint $table) {
            $table->id();
            $table->string('code', 60);
            $table->string('name', 150);
            $table->unsignedSmallInteger('version');
            $table->enum('status', ['draft', 'published', 'archived'])->default('draft');
            $table->json('layout');
            $table->boolean('requires_signed_copy')->default(false);
            $table->string('change_note', 500)->nullable();
            $table->foreignId('based_on_id')->nullable()->constrained('document_templates')->restrictOnDelete();
            // Null only for the seeded first versions, which no one typed in.
            $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('published_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('published_at')->nullable();
            $table->unsignedTinyInteger('published_marker')->nullable()->storedAs("IF(status = 'published', 1, NULL)");
            $table->unique(['code', 'version']);
            $table->unique(['code', 'published_marker'], 'document_templates_one_published');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('document_templates');
    }
};
