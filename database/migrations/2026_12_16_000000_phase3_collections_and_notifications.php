<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('collection_sheets', function (Blueprint $table) {
            $table->id();
            $table->string('sheet_no', 40)->unique();
            $table->unsignedBigInteger('branch_id')->index();
            $table->unsignedBigInteger('centre_id');
            $table->date('collection_date');
            $table->enum('status', ['draft', 'submitted', 'verified'])->default('draft');
            $table->unsignedBigInteger('collected_by')->nullable();
            $table->unsignedBigInteger('entered_by')->nullable();
            $table->timestamp('entered_at')->nullable();
            $table->unsignedBigInteger('verified_by')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->string('remarks', 500)->nullable();
            $table->string('backdate_reason', 500)->nullable();
            $table->string('idempotency_key', 100)->nullable()->unique();
            $table->timestamps();
            $table->unique(['centre_id', 'collection_date']);
        });
        Schema::create('collection_sheet_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('collection_sheet_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('loan_id')->index();
            $table->unsignedBigInteger('member_id')->index();
            $table->unsignedBigInteger('group_id')->nullable();
            $table->unsignedSmallInteger('installment_no');
            $table->decimal('expected_amount', 14, 2);
            $table->decimal('received_from_self', 14, 2)->default(0);
            $table->decimal('covered_by_group', 14, 2)->default(0);
            $table->enum('status', ['PAID', 'COVERED_BY_GROUP', 'PARTIAL', 'UNPAID'])->default('UNPAID');
        });
        // Who handed over cash for someone else, kept until the sheet is verified and after.
        Schema::create('collection_sheet_covers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('collection_sheet_line_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('payer_member_id');
            $table->decimal('amount', 14, 2);
        });

        Schema::table('loan_payments', function (Blueprint $table) {
            $table->renameColumn('paid_on', 'collected_on');
            $table->renameColumn('received_by', 'entered_by');
        });
        Schema::table('loan_payments', function (Blueprint $table) {
            $table->enum('payment_type', ['repayment', 'upfront_fee', 'group_cover', 'reversal'])->default('repayment');
            $table->unsignedBigInteger('payer_member_id')->nullable()->index();
            $table->unsignedBigInteger('collection_sheet_line_id')->nullable()->index();
            $table->string('receipt_no', 40)->nullable()->unique();
            $table->string('idempotency_key', 120)->nullable()->unique();
            $table->unsignedBigInteger('collected_by')->nullable();
            $table->timestamp('entered_at')->nullable();
            $table->unsignedBigInteger('reversal_of_id')->nullable()->unique();
            $table->string('reason', 500)->nullable();
        });
        DB::statement('UPDATE loan_payments SET entered_at = created_at, collected_by = entered_by');
        Schema::create('loan_payment_allocations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('payment_id')->index();
            $table->unsignedBigInteger('installment_id')->index();
            $table->decimal('fee_amount', 14, 2)->default(0);
            $table->decimal('interest_amount', 14, 2)->default(0);
            $table->decimal('principal_amount', 14, 2)->default(0);
        });

        // The officer is the existing centres.field_officer_user_id; this keeps who held it and when.
        Schema::create('centre_officer_assignments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('centre_id')->index();
            $table->unsignedBigInteger('user_id');
            $table->date('assigned_from');
            $table->date('assigned_to')->nullable();
            $table->unsignedBigInteger('assigned_by')->nullable();
            $table->timestamps();
        });
        Schema::table('users', fn (Blueprint $t) => $t->foreignId('reporting_manager_id')->nullable()->constrained('users')->nullOnDelete());

        Schema::create('member_repayment_records', function (Blueprint $table) {
            $table->unsignedBigInteger('member_id')->primary();
            $table->unsignedInteger('loans_taken')->default(0);
            $table->unsignedInteger('loans_closed')->default(0);
            $table->unsignedInteger('weeks_paid_self')->default(0);
            $table->unsignedInteger('weeks_covered')->default(0);
            $table->decimal('amount_covered', 14, 2)->default(0);
            $table->date('last_covered_on')->nullable();
            $table->unsignedInteger('weeks_covered_for_others')->default(0);
            $table->string('status', 10)->default('GOOD');
            $table->timestamp('computed_at');
        });
        Schema::create('member_remarks', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('member_id')->index();
            $table->string('flag', 10)->nullable();
            $table->string('reason', 500);
            $table->unsignedBigInteger('created_by');
            $table->timestamps();
        });
        Schema::table('loan_approvals', fn (Blueprint $t) => $t->boolean('risk_acknowledged')->default(false));

        Schema::create('notification_rules', function (Blueprint $table) {
            $table->id();
            $table->string('event_key', 60)->index();
            $table->string('name', 150);
            $table->unsignedSmallInteger('offset_working_days')->default(0);
            $table->unsignedSmallInteger('repeat_working_days')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
        Schema::create('notification_recipients', function (Blueprint $table) {
            $table->id();
            $table->foreignId('rule_id')->constrained('notification_rules')->cascadeOnDelete();
            $table->enum('recipient_type', ['permission', 'role', 'user', 'reporting_manager_of', 'record_owner', 'email']);
            $table->string('value', 191)->nullable();
        });
        Schema::create('notification_deliveries', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('rule_id');
            $table->string('event_key', 60);
            $table->string('record_key', 100);
            $table->enum('channel', ['mail', 'database']);
            $table->string('recipient', 191);
            $table->enum('status', ['queued', 'sent', 'failed', 'skipped']);
            $table->string('error', 300)->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
            $table->index(['rule_id', 'record_key', 'recipient', 'channel'], 'deliveries_dedup_idx');
        });

        $this->seedRules();
    }

    /** Starting rules. All of them are editable through the notification rules API. */
    private function seedRules(): void
    {
        $rules = [
            ['COLLECTION_NOT_ENTERED', 'Collection not entered', 0, 1, [['record_owner', null], ['reporting_manager_of', null], ['permission', 'collections.verify']]],
            ['COLLECTION_NOT_VERIFIED', 'Collection not verified', 2, 1, [['permission', 'collections.verify']]],
            // An empty permission means "the permission the waiting record names".
            ['APPROVAL_WAITING', 'Approval waiting too long', 0, 1, [['permission', null]]],
            ['SIGNED_COPY_WAITING', 'Signed copy waiting to be checked', 2, 1, [['permission', 'signed_copies.verify']]],
            ['BACKUP_FAILED', 'Backup failed', 0, null, [['permission', 'settings.manage']]],
        ];
        foreach ($rules as [$key, $name, $offset, $repeat, $recipients]) {
            $id = DB::table('notification_rules')->insertGetId([
                'event_key' => $key, 'name' => $name, 'offset_working_days' => $offset, 'repeat_working_days' => $repeat,
                'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
            foreach ($recipients as [$type, $value]) {
                DB::table('notification_recipients')->insert(['rule_id' => $id, 'recipient_type' => $type, 'value' => $value]);
            }
        }
    }

    public function down(): void
    {
        foreach (['notification_deliveries', 'notification_recipients', 'notification_rules', 'member_remarks', 'member_repayment_records', 'centre_officer_assignments', 'loan_payment_allocations'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('loan_approvals', fn (Blueprint $t) => $t->dropColumn('risk_acknowledged'));
        Schema::table('users', fn (Blueprint $t) => $t->dropConstrainedForeignId('reporting_manager_id'));
        Schema::table('loan_payments', function (Blueprint $table) {
            $table->dropUnique(['receipt_no']);
            $table->dropUnique(['idempotency_key']);
            $table->dropUnique(['reversal_of_id']);
            $table->dropColumn(['payment_type', 'payer_member_id', 'collection_sheet_line_id', 'receipt_no', 'idempotency_key', 'collected_by', 'entered_at', 'reversal_of_id', 'reason']);
        });
        Schema::table('loan_payments', function (Blueprint $table) {
            $table->renameColumn('collected_on', 'paid_on');
            $table->renameColumn('entered_by', 'received_by');
        });
        foreach (['collection_sheet_covers', 'collection_sheet_lines', 'collection_sheets'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
