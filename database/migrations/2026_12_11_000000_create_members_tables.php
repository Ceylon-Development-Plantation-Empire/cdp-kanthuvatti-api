<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('relationships', function (Blueprint $table) {
            $table->id();
            $table->string('code', 30)->unique();
            $table->string('name_en', 60);
            $table->string('name_ta', 60);
            $table->timestamps();
        });

        foreach ([
            ['spouse', 'Spouse', 'கணவர் / மனைவி'], ['father', 'Father', 'தந்தை'], ['mother', 'Mother', 'தாய்'],
            ['son', 'Son', 'மகன்'], ['daughter', 'Daughter', 'மகள்'], ['brother', 'Brother', 'சகோதரன்'],
            ['sister', 'Sister', 'சகோதரி'], ['guardian', 'Guardian', 'பாதுகாவலர்'], ['other', 'Other', 'மற்றவர்'],
        ] as [$code, $en, $ta]) {
            DB::table('relationships')->insert(['code' => $code, 'name_en' => $en, 'name_ta' => $ta, 'created_at' => now(), 'updated_at' => now()]);
        }

        Schema::create('members', function (Blueprint $table) {
            $table->id();
            $table->string('member_no', 20)->nullable()->unique();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('group_id')->constrained('groups')->restrictOnDelete();
            $table->foreignId('district_id')->constrained()->restrictOnDelete();
            $table->string('name_ta', 120);
            $table->string('name_en', 120)->nullable();
            $table->string('husband_name_ta', 120);
            $table->string('husband_name_en', 120)->nullable();
            $table->string('gender', 10)->default('female');
            $table->text('address');
            $table->char('pincode', 6)->nullable();
            $table->string('mobile1', 15)->index();
            $table->string('mobile2', 15)->nullable();
            $table->date('dob')->nullable();
            $table->string('occupation', 80)->nullable();
            $table->decimal('monthly_income', 10, 2)->nullable();
            $table->text('aadhaar_enc')->nullable();
            $table->char('aadhaar_hash', 64)->nullable()->unique();
            $table->char('aadhaar_last4', 4)->nullable();
            $table->string('bank_name', 100)->nullable();
            $table->text('bank_account_enc')->nullable();
            $table->char('bank_account_last4', 4)->nullable();
            $table->char('bank_ifsc', 11)->nullable();
            $table->date('joined_group_on');
            $table->string('status', 15)->default('ACTIVE');
            $table->timestamps();
            $table->softDeletes();
            $table->index(['branch_id', 'status', 'name_ta']);
        });

        Schema::create('nominees', function (Blueprint $table) {
            $table->id();
            $table->foreignId('member_id')->constrained()->cascadeOnDelete();
            $table->foreignId('relationship_id')->constrained()->restrictOnDelete();
            $table->string('name_ta', 120);
            $table->string('name_en', 120)->nullable();
            $table->string('mobile', 15)->nullable();
            $table->text('address')->nullable();
            $table->timestamps();
        });

        Schema::table('document_templates', function (Blueprint $table) {
            $table->string('title_en', 150)->nullable();
            $table->string('title_ta', 150)->nullable();
            $table->text('note_en')->nullable();
            $table->text('note_ta')->nullable();
        });

        foreach (['loan_application' => true, 'repayment_schedule' => false] as $code => $signed) {
            DB::table('document_templates')->insertOrIgnore([
                'code' => $code, 'version' => 1, 'paper' => 'A4', 'orientation' => 'P',
                'requires_signed_copy' => $signed, 'is_active' => true, 'effective_from' => now()->toDateString(),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('document_templates', fn (Blueprint $table) => $table->dropColumn(['title_en', 'title_ta', 'note_en', 'note_ta']));
        Schema::dropIfExists('nominees');
        Schema::dropIfExists('members');
        Schema::dropIfExists('relationships');
    }
};
