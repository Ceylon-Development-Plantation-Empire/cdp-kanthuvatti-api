<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('repayment_plans', function (Blueprint $table) {
            $table->dropUnique(['code']);
            $table->string('status', 10)->default('DRAFT');
            $table->char('currency', 3)->default('INR');
            $table->unsignedSmallInteger('total_duration')->nullable();
            $table->decimal('amount_increment', 14, 2)->default(1);
            $table->decimal('rounding_unit', 4, 2)->default(1);
            $table->string('scaling_method', 20)->default('PROPORTIONAL');
            $table->string('gst_treatment', 16)->default('DISABLED');
            $table->decimal('fee_min_amount', 14, 2)->nullable();
            $table->decimal('fee_max_amount', 14, 2)->nullable();
            foreach (['created_by', 'approved_by', 'activated_by'] as $column) {
                $table->foreignId($column)->nullable()->constrained('users')->restrictOnDelete();
            }
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('activated_at')->nullable();
            // 3.933333 needs six decimals; the values already stored do not change.
            $table->decimal('fee_rate_min', 10, 6)->change();
            $table->decimal('fee_rate_default', 10, 6)->change();
            $table->decimal('fee_rate_max', 10, 6)->change();
            $table->string('active_code', 40)->nullable()->virtualAs("IF(status = 'ACTIVE', code, NULL)");
            $table->unique(['code', 'version']);
            $table->unique('active_code');
        });
        // is_active is only a reading of status: the database works it out, nothing can write it.
        Schema::table('repayment_plans', fn (Blueprint $table) => $table->dropColumn('is_active'));
        Schema::table('repayment_plans', fn (Blueprint $table) => $table->boolean('is_active')->virtualAs("status = 'ACTIVE'")->after('version'));
        Schema::table('repayment_plan_stages', function (Blueprint $table) {
            $table->unsignedSmallInteger('duration')->nullable()->after('name');
            $table->decimal('stage_interest_rate', 9, 4)->nullable()->after('to_period');
        });
        Schema::table('loans', function (Blueprint $table) {
            $table->decimal('scaling_factor', 18, 8)->nullable();
            $table->decimal('rounding_unit', 4, 2)->nullable();
            $table->string('fee_type', 10)->nullable();
            $table->decimal('base_fee', 14, 2)->nullable();
            $table->string('gst_treatment', 16)->nullable();
            $table->decimal('gst_rate', 5, 2)->nullable();
            foreach (['gst_amount', 'total_fee', 'net_disbursement', 'total_interest', 'total_repayment', 'total_customer_cost'] as $column) {
                $table->decimal($column, 14, 2)->nullable();
            }
        });
        // A loan keeps the fee rate it was priced at, with every decimal the plan can hold.
        foreach (['loans', 'group_loans'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->decimal('fee_rate', 10, 6)->change());
        }
        Schema::table('loan_installments', function (Blueprint $table) {
            $table->decimal('opening_principal', 14, 2)->nullable()->after('due_date');
            $table->decimal('closing_principal', 14, 2)->nullable()->after('opening_principal');
        });
    }

    public function down(): void
    {
        // Everything that cannot be put back is checked before anything is changed.
        if (DB::table('repayment_plans')->count() !== DB::table('repayment_plans')->distinct()->count('code')) {
            throw new RuntimeException('Some plan codes have more than one version; this migration cannot be rolled back.');
        }
        $finer = DB::table('repayment_plans')->whereRaw('fee_rate_min != ROUND(fee_rate_min, 4) OR fee_rate_default != ROUND(fee_rate_default, 4) OR fee_rate_max != ROUND(fee_rate_max, 4)')->exists();
        foreach (['loans', 'group_loans'] as $name) {
            $finer = $finer || DB::table($name)->whereRaw('fee_rate != ROUND(fee_rate, 4)')->exists();
        }
        if ($finer) {
            throw new RuntimeException('A fee rate uses more than four decimals; this migration cannot be rolled back.');
        }

        Schema::table('repayment_plans', fn (Blueprint $table) => $table->dropColumn('is_active'));
        Schema::table('repayment_plans', fn (Blueprint $table) => $table->boolean('is_active')->default(true)->after('version'));
        DB::statement("UPDATE repayment_plans SET is_active = (status = 'ACTIVE'), updated_at = updated_at");

        Schema::table('repayment_plans', function (Blueprint $table) {
            $table->dropUnique(['active_code']);
            $table->dropColumn('active_code');
        });
        Schema::table('repayment_plans', function (Blueprint $table) {
            $table->unique('code');
            $table->dropUnique(['code', 'version']);
            foreach (['created_by', 'approved_by', 'activated_by'] as $column) {
                $table->dropConstrainedForeignId($column);
            }
            $table->dropColumn(['status', 'currency', 'total_duration', 'amount_increment', 'rounding_unit', 'scaling_method',
                'gst_treatment', 'fee_min_amount', 'fee_max_amount', 'approved_at', 'activated_at']);
            $table->decimal('fee_rate_min', 7, 4)->change();
            $table->decimal('fee_rate_default', 7, 4)->change();
            $table->decimal('fee_rate_max', 7, 4)->change();
        });
        Schema::table('repayment_plan_stages', fn (Blueprint $table) => $table->dropColumn(['duration', 'stage_interest_rate']));
        Schema::table('loans', fn (Blueprint $table) => $table->dropColumn(['scaling_factor', 'rounding_unit', 'fee_type', 'base_fee',
            'gst_treatment', 'gst_rate', 'gst_amount', 'total_fee', 'net_disbursement', 'total_interest', 'total_repayment', 'total_customer_cost']));
        Schema::table('loan_installments', fn (Blueprint $table) => $table->dropColumn(['opening_principal', 'closing_principal']));
        foreach (['loans', 'group_loans'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->decimal('fee_rate', 7, 4)->change());
        }
    }
};
