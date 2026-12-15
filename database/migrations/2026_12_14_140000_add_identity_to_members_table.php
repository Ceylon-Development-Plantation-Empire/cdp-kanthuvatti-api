<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Spec section 5D: nationality first, any of three identities, one live record per person. */
return new class extends Migration
{
    private const KINDS = ['aadhaar', 'pan', 'foreign_id'];

    public function up(): void
    {
        Schema::table('members', function (Blueprint $table) {
            $table->dropUnique(['aadhaar_hash']);
            $table->text('aadhaar_enc')->nullable()->change();
            $table->char('aadhaar_hash', 64)->nullable()->change();
            $table->char('aadhaar_last4', 4)->nullable()->change();
            $table->foreignId('nationality_country_id')->after('territory_id')->constrained('countries')->restrictOnDelete();
            $table->text('pan_enc')->nullable()->after('aadhaar_last4');
            $table->char('pan_hash', 64)->nullable()->after('pan_enc');
            $table->char('pan_last4', 4)->nullable()->after('pan_hash');
            $table->string('foreign_id_type', 30)->nullable()->after('pan_last4');
            $table->text('foreign_id_enc')->nullable()->after('foreign_id_type');
            $table->char('foreign_id_hash', 64)->nullable()->after('foreign_id_enc');
            $table->string('foreign_id_last4', 4)->nullable()->after('foreign_id_hash');
            // Rejected and exited records leave the unique indexes, so the person can be entered again.
            $table->unsignedTinyInteger('in_progress_marker')->nullable()->storedAs("case when status in ('rejected', 'exited') then null else 1 end");
            foreach (self::KINDS as $kind) {
                $table->unique(["{$kind}_hash", 'in_progress_marker']);
            }
        });
    }

    public function down(): void
    {
        Schema::table('members', function (Blueprint $table) {
            foreach (self::KINDS as $kind) {
                $table->dropUnique(["{$kind}_hash", 'in_progress_marker']);
            }
            $table->dropConstrainedForeignId('nationality_country_id');
            $table->dropColumn(['in_progress_marker', 'pan_enc', 'pan_hash', 'pan_last4', 'foreign_id_type', 'foreign_id_enc', 'foreign_id_hash', 'foreign_id_last4']);
            $table->unique('aadhaar_hash');
        });
    }
};
