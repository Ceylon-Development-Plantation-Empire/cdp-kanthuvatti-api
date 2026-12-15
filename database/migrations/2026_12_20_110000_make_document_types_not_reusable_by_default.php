<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Personal papers that stay valid from one loan to the next. Everything else is collected again each time. */
    private const REUSABLE = ['member_photo', 'nominee_photo', 'aadhaar_front', 'aadhaar_back', 'pan_card', 'bank_passbook', 'ration_card'];

    public function up(): void
    {
        Schema::table('document_types', function (Blueprint $table) {
            $table->boolean('is_reusable')->default(false)->change();
        });
        DB::table('document_types')->update(['is_reusable' => false]);
        DB::table('document_types')->whereIn('slug', self::REUSABLE)->update(['is_reusable' => true]);
    }

    public function down(): void
    {
        Schema::table('document_types', function (Blueprint $table) {
            $table->boolean('is_reusable')->default(true)->change();
        });
    }
};
