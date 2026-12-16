<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('memberships', function (Blueprint $table) {
            $table->id();
            $table->foreignId('member_id')->constrained()->restrictOnDelete();
            $table->foreignId('member_group_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('centre_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('role', 30);
            $table->date('from_date');
            $table->date('to_date')->nullable();
            $table->string('reason', 500)->nullable();
            $table->foreignId('changed_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            // One open spell per member, and one open holder per group or centre and leader role.
            $table->string('open_key', 80)->nullable()->virtualAs("case when to_date is not null then null when role = 'member' then concat('m:', member_id) when member_group_id is not null then concat('g:', member_group_id, ':', role) else concat('c:', centre_id, ':', role) end")->unique();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('memberships');
    }
};
