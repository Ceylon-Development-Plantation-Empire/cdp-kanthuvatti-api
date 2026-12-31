<?php

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/** Fills the new columns. No value that existed before is changed; updated_at is left alone. */
return new class extends Migration
{
    private const PERMISSIONS = ['Repayment Plan Approve', 'Repayment Plan Activate'];

    private const LOG = ['action' => 'MIGRATED', 'module' => 'Repayment plan'];

    public function up(): void
    {
        $this->permissions();
        DB::transaction(function () {
            $v1 = DB::table('repayment_plans')->where(['code' => 'CDP-40W', 'version' => 1])->first();
            // Only this plan has a known history. Any other one would be left unusable or guessed at.
            if (DB::table('repayment_plans')->count() > ($v1 ? 1 : 0)) {
                throw new RuntimeException('There are plans other than CDP-40W; map them before migrating.');
            }
            if ($v1 && $v1->entry_mode !== 'amount') {
                throw new RuntimeException('CDP-40W is not entered as weekly amounts; it cannot be mapped safely.');
            }
            if (! $v1) {
                return; // a new install: the seeder makes the draft
            }
            $rates = [1 => '15', 2 => '6', 3 => '3'];
            DB::table('repayment_plans')->where('id', $v1->id)->update(['status' => 'ACTIVE', 'total_duration' => 40]);
            foreach (DB::table('repayment_plan_stages')->where('repayment_plan_id', $v1->id)->orderBy('stage_no')->get() as $stage) {
                DB::table('repayment_plan_stages')->where('id', $stage->id)->update([
                    'duration' => $stage->to_period - $stage->from_period + 1, 'stage_interest_rate' => $rates[$stage->stage_no],
                ]);
            }

            // Version 2: a draft nobody can lend on until it is approved and activated.
            $row = array_diff_key((array) $v1, array_flip(['id', 'active_code', 'is_active']));
            $v2 = DB::table('repayment_plans')->insertGetId(array_replace($row, [
                'version' => 2, 'status' => 'DRAFT', 'entry_mode' => 'amount', 'reference_amount' => 30000,
                'total_duration' => 40, 'interest_rate_min' => 24, 'interest_rate_default' => 24, 'interest_rate_max' => 24,
                'fee_type' => 'percentage', 'fee_rate_min' => 1, 'fee_rate_default' => '3.933333', 'fee_rate_max' => 4,
                'gst_treatment' => 'ADDED_ON_TOP', 'gst_applicable' => 1, 'gst_rate' => 18, 'rounding_unit' => 1, 'amount_increment' => 1,
                'approved_by' => null, 'approved_at' => null, 'activated_by' => null, 'activated_at' => null,
                'created_at' => now(), 'updated_at' => now(),
            ]));
            foreach ([[1, 25, 1, 25, '15', 800], [2, 10, 26, 35, '6', 700], [3, 5, 36, 40, '3', 600]] as [$no, $n, $from, $to, $rate, $principal]) {
                DB::table('repayment_plan_stages')->insert([
                    'repayment_plan_id' => $v2, 'stage_no' => $no, 'name' => "Stage {$no}", 'duration' => $n, 'from_period' => $from,
                    'to_period' => $to, 'stage_interest_rate' => $rate, 'principal_value' => $principal, 'interest_value' => 180,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            foreach (DB::table('repayment_plan_document_types')->where('repayment_plan_id', $v1->id)->get() as $rule) {
                DB::table('repayment_plan_document_types')->insert(['repayment_plan_id' => $v2, 'document_type_id' => $rule->document_type_id,
                    'requirement' => $rule->requirement, 'created_at' => now(), 'updated_at' => now()]);
            }

            // Version 1 came from before approvals were recorded: the entry says when it was migrated, nothing else.
            DB::table('activity_logs')->insert(self::LOG + [
                'user_id' => null, 'level' => 'info', 'created_at' => now(), 'updated_at' => now(),
                'description' => 'CDP-40W version 1 migrated as ACTIVE by a system migration',
                'payload' => json_encode(['migrated' => true, 'actor' => 'system migration', 'plan_id' => $v1->id, 'code' => 'CDP-40W', 'version' => 1,
                    'note' => 'Creation, approval and activation before this date were not recorded.']),
            ]);

            // Loans whose money went out: what was really charged and paid out, from the payments and the saved schedule.
            foreach (DB::table('loans')->whereIn('status', ['disbursed', 'closed', 'written_off'])->orderBy('id')->get() as $loan) {
                $principal = BigDecimal::of($loan->principal);
                $terms = json_decode($loan->terms_snapshot, true);
                $charged = DB::table('loan_payments')->where(['loan_id' => $loan->id, 'payment_type' => 'fee'])->sum('amount');
                $fee = BigDecimal::of((string) $charged)->toScale(2);
                $rows = DB::table('loan_installments')->where('loan_id', $loan->id)->orderBy('installment_no')->get();
                $interest = $rows->reduce(fn (BigDecimal $sum, object $r) => $sum->plus($r->interest_due), BigDecimal::zero())->toScale(2);
                $scheduled = $rows->reduce(fn (BigDecimal $sum, object $r) => $sum->plus($r->principal_due), BigDecimal::zero());
                $net = $principal->minus($fee);
                if (! $scheduled->isEqualTo($principal) || ($terms['fee_collect'] === 'deduct' && ! $net->isEqualTo($terms['net_disbursement']))) {
                    throw new RuntimeException("Loan {$loan->loan_no} does not reconcile; nothing was written.");
                }
                DB::table('loans')->where('id', $loan->id)->update([
                    'scaling_factor' => (string) $principal->dividedBy($v1->reference_amount, 8, RoundingMode::HALF_UP),
                    'rounding_unit' => 1, 'fee_type' => 'percentage', 'base_fee' => (string) $fee, 'gst_treatment' => 'DISABLED',
                    'gst_rate' => 0, 'gst_amount' => 0, 'total_fee' => (string) $fee, 'net_disbursement' => (string) $net,
                    'total_interest' => (string) $interest, 'total_repayment' => (string) $principal->plus($interest),
                    'total_customer_cost' => (string) $principal->plus($interest)->plus($fee),
                ]);
                $owed = $principal;
                foreach ($rows as $row) {
                    DB::table('loan_installments')->where('id', $row->id)->update([
                        'opening_principal' => (string) $owed, 'closing_principal' => (string) ($owed = $owed->minus($row->principal_due)),
                    ]);
                }
            }
        });
    }

    /** An install that already has its Super Admin gets the two new permissions; a new one gets them from the seeder. */
    private function permissions(): void
    {
        $role = Role::where(['name' => 'Super Admin', 'guard_name' => 'api'])->first();
        if (! $role) {
            return;
        }
        foreach (self::PERMISSIONS as $name) {
            $permission = Permission::firstOrCreate(['name' => $name, 'guard_name' => 'api'], ['group_name' => 'Repayment Plan Management Permissions']);
            $role->givePermissionTo($permission);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        $v2 = DB::table('repayment_plans')->where(['code' => 'CDP-40W', 'version' => 2])->first();
        $others = DB::table('repayment_plans')->where(fn ($q) => $q->where('code', '!=', 'CDP-40W')->orWhere('version', '>', 2))->exists();
        $used = $v2 && ($v2->status !== 'DRAFT' || DB::table('loans')->where('repayment_plan_id', $v2->id)->exists()
            || DB::table('group_loans')->where('repayment_plan_id', $v2->id)->exists());
        if ($others || $used) {
            throw new RuntimeException('Plans have been added, approved or lent on since the migration; it cannot be rolled back.');
        }
        if ($v2) {
            DB::table('repayment_plans')->where('id', $v2->id)->delete(); // stages and document rules go with it
        }
        DB::table('activity_logs')->where(self::LOG)->delete();
        Permission::where('guard_name', 'api')->whereIn('name', self::PERMISSIONS)->get()->each->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        // The values filled into the new columns go when the columns are dropped.
    }
};
