<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const KIT_TYPES = ['nic', 'passport', 'driving_license', 'other'];

    public function up(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->enum('id_type', [...self::KIT_TYPES, 'aadhaar', 'pan', 'voter_id'])->change();
            $table->date('date_of_birth')->nullable()->change();
            $table->string('email')->nullable()->change();
            $table->string('phone_primary')->nullable()->change();
            $table->string('country')->default('India')->change();
        });
    }

    public function down(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->enum('id_type', self::KIT_TYPES)->change();
            $table->date('date_of_birth')->nullable(false)->change();
            $table->string('email')->nullable(false)->change();
            $table->string('phone_primary')->nullable(false)->change();
            $table->string('country')->default('Sri Lanka')->change();
        });
    }
};
