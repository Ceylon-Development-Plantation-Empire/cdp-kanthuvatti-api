<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Role types now come from the leadership.roles setting, so the column takes any of them.
        Schema::table('leadership_terms', function (Blueprint $table) {
            $table->string('role', 30)->change();
            $table->unsignedBigInteger('changed_by')->nullable();
        });
    }

    public function down(): void
    {
        DB::table('leadership_terms')->where('role', 'deputy')->update(['role' => 'vice_leader']);
        DB::table('leadership_terms')->whereNotIn('role', ['leader', 'vice_leader', 'centre_leader', 'centre_deputy'])->delete();
        Schema::table('leadership_terms', function (Blueprint $table) {
            $table->dropColumn('changed_by');
            $table->enum('role', ['leader', 'vice_leader', 'centre_leader', 'centre_deputy'])->change();
        });
    }
};
