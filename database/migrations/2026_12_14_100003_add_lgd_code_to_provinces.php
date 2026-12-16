<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('provinces', fn (Blueprint $table) => $table->string('lgd_code', 10)->nullable()->unique()->after('code'));
    }

    public function down(): void
    {
        Schema::table('provinces', function (Blueprint $table) {
            $table->dropUnique(['lgd_code']);
            $table->dropColumn('lgd_code');
        });
    }
};
