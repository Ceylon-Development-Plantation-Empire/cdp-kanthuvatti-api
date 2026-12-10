<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('districts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('province_id')->constrained('provinces')->restrictOnDelete();
            $table->string('name_en', 120);
            $table->string('name_ta', 120);
            $table->string('lgd_code', 20)->unique();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['province_id', 'is_active']);
        });

        Schema::table('branches', function (Blueprint $table) {
            $table->foreignId('district_id')->nullable()->after('region_id')->constrained('districts')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('branches', function (Blueprint $table) {
            $table->dropConstrainedForeignId('district_id');
        });

        Schema::dropIfExists('districts');
    }
};
