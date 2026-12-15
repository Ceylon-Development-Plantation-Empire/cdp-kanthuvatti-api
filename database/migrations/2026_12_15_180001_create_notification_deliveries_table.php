<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notification_deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('notification_rule_id')->constrained()->cascadeOnDelete();
            $table->string('record_key', 100);
            $table->enum('channel', ['database', 'sms', 'mail']);
            $table->string('recipient', 150); // "user:{id}" or an email address, never a phone number
            $table->enum('status', ['queued', 'sent', 'failed', 'skipped']);
            $table->string('error', 200)->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->unique(['notification_rule_id', 'record_key', 'recipient', 'channel'], 'deliveries_once_unique');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notification_deliveries');
    }
};
