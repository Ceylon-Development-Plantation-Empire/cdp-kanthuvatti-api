<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('members', function (Blueprint $table) {
            // Code from setting lookup.marital_statuses. Filled below for rows made before this column.
            $table->string('marital_status', 30)->nullable()->after('name_en');
            $table->string('husband_name_ta', 150)->nullable()->change();
        });

        // Every earlier row was entered with a husband's name, so it was a married member.
        DB::table('members')->whereNull('marital_status')->update(['marital_status' => 'married']);

        Schema::table('members', function (Blueprint $table) {
            $table->string('marital_status', 30)->nullable(false)->change();
        });
    }

    public function down(): void
    {
        DB::table('members')->whereNull('husband_name_ta')->update(['husband_name_ta' => '-']);

        Schema::table('members', function (Blueprint $table) {
            $table->string('husband_name_ta', 150)->nullable(false)->change();
            $table->dropColumn('marital_status');
        });
    }
};
