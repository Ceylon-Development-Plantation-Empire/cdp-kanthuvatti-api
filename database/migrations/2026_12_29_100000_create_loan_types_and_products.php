<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Loan types (what a loan is for) and the loan products offered under them. Neither carries pricing or amount limits. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('loan_types', function (Blueprint $table) {
            $table->id();
            $table->string('code', 40)->unique();
            $table->string('name', 150)->unique();
            $table->text('description')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamp('first_used_at')->nullable(); // set by the first loan, never cleared
            $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });

        Schema::create('loan_products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('loan_type_id')->constrained()->restrictOnDelete();
            $table->string('code', 40)->unique();
            $table->string('name', 150);
            $table->text('description')->nullable();
            $table->enum('lending_mode', ['individual', 'group', 'both']);
            $table->string('default_plan_code', 40)->nullable(); // a plan code, not an id: each version is its own row
            $table->boolean('is_active')->default(true);
            $table->timestamp('first_used_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['loan_type_id', 'name']);
        });
    }

    public function down(): void
    {
        if (DB::table('loan_types')->exists() || DB::table('loan_products')->exists()) {
            throw new RuntimeException('Loan types or products have been added; this migration cannot be rolled back.');
        }
        Schema::dropIfExists('loan_products');
        Schema::dropIfExists('loan_types');
    }
};
