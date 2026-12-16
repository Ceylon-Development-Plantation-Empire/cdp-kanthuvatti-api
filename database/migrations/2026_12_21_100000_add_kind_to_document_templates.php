<?php

use App\Services\Documents\LayoutSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** What a form is printed for (a member, a loan or a collection sheet), the same on every version of a code. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('document_templates', function (Blueprint $table) {
            $table->enum('kind', ['member', 'loan', 'sheet'])->default('member')->after('name');
        });
        // A form that exists already is printed for what its layout reads from.
        foreach (DB::table('document_templates')->get(['id', 'layout']) as $row) {
            DB::table('document_templates')->where('id', $row->id)->update(['kind' => LayoutSchema::owner(json_decode($row->layout, true))]);
        }
    }

    public function down(): void
    {
        Schema::table('document_templates', function (Blueprint $table) {
            $table->dropColumn('kind');
        });
    }
};
