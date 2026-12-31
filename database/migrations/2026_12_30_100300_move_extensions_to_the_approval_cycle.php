<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Extension requests move through the same steps as loans, with an event row for each step. */
return new class extends Migration
{
    private const STEPS = ['forming', 'review', 'in_approval', 'on_hold', 'approved', 'rejected'];

    public function up(): void
    {
        Schema::table('loan_extensions', function (Blueprint $table) {
            $table->enum('status', ['requested', ...self::STEPS])->default('forming')->change();
        });
        DB::table('loan_extensions')->where('status', 'requested')->update(['status' => 'review']);
        Schema::table('loan_extensions', function (Blueprint $table) {
            $table->enum('status', self::STEPS)->default('forming')->change();
        });

        Schema::create('loan_extension_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('loan_extension_id')->constrained()->cascadeOnDelete();
            $table->string('event', 20);
            $table->string('from_status', 20)->nullable();
            $table->string('to_status', 20);
            $table->unsignedSmallInteger('level_no')->nullable();
            $table->string('reason', 500)->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('occurred_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('loan_extension_events');
    }
};
