<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('members', function (Blueprint $table) {
            // Same three columns as the member's own Aadhaar: encrypted, keyed hash, last four digits.
            // The hash is not unique: a nominee may stand for several members.
            $table->text('nominee_aadhaar_enc')->nullable()->after('nominee_address');
            $table->char('nominee_aadhaar_hash', 64)->nullable()->after('nominee_aadhaar_enc')->index();
            $table->char('nominee_aadhaar_last4', 4)->nullable()->after('nominee_aadhaar_hash');
        });
    }

    public function down(): void
    {
        Schema::table('members', function (Blueprint $table) {
            $table->dropIndex(['nominee_aadhaar_hash']);
            $table->dropColumn(['nominee_aadhaar_enc', 'nominee_aadhaar_hash', 'nominee_aadhaar_last4']);
        });
    }
};
