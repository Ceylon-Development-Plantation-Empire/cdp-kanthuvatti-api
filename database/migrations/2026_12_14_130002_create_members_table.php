<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('members', function (Blueprint $table) {
            $table->id();
            $table->string('member_no', 40)->unique();
            $table->foreignId('member_group_id')->constrained()->restrictOnDelete();
            $table->foreignId('territory_id')->constrained()->restrictOnDelete();
            $table->string('name_ta', 150);
            $table->string('name_en', 150)->nullable();
            $table->string('husband_name_ta', 150);
            $table->string('husband_name_en', 150)->nullable();
            $table->enum('gender', ['female', 'male', 'other']);
            $table->date('date_of_birth')->nullable();
            $table->string('address', 500);
            $table->string('pincode', 6)->nullable();
            $table->string('mobile1', 10)->index();
            $table->string('mobile2', 10)->nullable();
            $table->string('occupation', 80)->nullable();
            $table->decimal('monthly_income', 14, 2)->nullable();
            $table->text('aadhaar_enc');
            $table->char('aadhaar_hash', 64)->unique();
            $table->char('aadhaar_last4', 4);
            $table->string('bank_name', 100)->nullable();
            $table->text('bank_account_enc')->nullable();
            $table->char('bank_account_last4', 4)->nullable();
            $table->string('bank_ifsc', 11)->nullable();
            $table->string('nominee_name_ta', 150)->nullable();
            $table->string('nominee_name_en', 150)->nullable();
            $table->string('nominee_relationship', 30)->nullable();
            $table->string('nominee_mobile', 10)->nullable();
            $table->string('nominee_address', 500)->nullable();
            $table->date('joined_group_on');
            $table->string('risk_flag', 100)->nullable();
            $table->enum('status', ['forming', 'review', 'in_approval', 'active', 'inactive', 'on_hold', 'rejected', 'exited'])->default('forming')->index();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('members');
    }
};
