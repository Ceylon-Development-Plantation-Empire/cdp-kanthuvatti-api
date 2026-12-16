<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notification_rules', function (Blueprint $table) {
            $table->id();
            $table->string('event_key', 50)->index();
            $table->string('name', 150);
            $table->enum('recipient_type', ['permission', 'reporting_manager', 'record_owner', 'email']);
            $table->foreignId('recipient_permission_id')->nullable()->constrained('permissions')->restrictOnDelete();
            $table->string('recipient_email', 150)->nullable();
            $table->json('channels'); // any of database, sms, mail
            $table->unsignedSmallInteger('offset_working_days')->default(0);
            $table->unsignedSmallInteger('repeat_working_days')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notification_rules');
    }
};
