<?php

use App\Services\NumberGenerator;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('number_sequences', function (Blueprint $table) {
            $table->id();
            $table->string('key', 40);
            $table->unsignedBigInteger('branch_id');
            $table->unsignedSmallInteger('year');
            $table->unsignedBigInteger('last_value')->default(0);
            $table->unique(['key', 'branch_id', 'year']);
        });
        Schema::create('approval_levels', function (Blueprint $table) {
            $table->id();
            $table->unsignedTinyInteger('level_no')->unique();
            $table->string('name', 80);
            $table->string('permission_name', 120);
            $table->unsignedSmallInteger('target_days')->default(2);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
        foreach ([1, 2, 3] as $n) {
            DB::table('approval_levels')->insert([
                'level_no' => $n, 'name' => "Level {$n}", 'permission_name' => "loans.approve.level{$n}",
                'target_days' => 2, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        Schema::table('loan_approvals', fn (Blueprint $t) => $t->dateTime('decided_at')->nullable()->change());
        Schema::table('loans', function (Blueprint $table) {
            $table->string('legacy_no')->nullable()->index();
            $table->string('payout_mode', 30)->nullable();
            $table->string('payout_reference', 80)->nullable();
            $table->unsignedBigInteger('disbursed_by')->nullable();
        });
        Schema::table('group_loans', function (Blueprint $table) {
            $table->string('group_loan_no', 40)->nullable()->unique();
            $table->string('amount_words', 200)->nullable();
            $table->string('place', 100)->nullable();
            $table->string('witness_1', 120)->nullable();
            $table->string('witness_2', 120)->nullable();
        });
        Schema::table('generated_documents', fn (Blueprint $t) => $t->string('legacy_no')->nullable()->index());

        $this->renumber();
    }

    /** Gives existing rows standard numbers, in the order they were created. The old number is kept. */
    private function renumber(): void
    {
        $numbers = app(NumberGenerator::class);
        $at = fn (object $row) => Carbon::parse($row->created_at ?? now());

        DB::transaction(function () use ($numbers, $at) {
            $groupNos = [];
            foreach (DB::table('group_loans')->orderBy('id')->get() as $row) {
                $groupNos[$row->id] = $numbers->next('group_loan', $row->branch_id, $at($row));
                DB::table('group_loans')->where('id', $row->id)->update(['group_loan_no' => $groupNos[$row->id]]);
            }
            $seats = [];
            foreach (DB::table('loans')->orderBy('id')->get(['id', 'loan_no', 'branch_id', 'group_loan_id', 'created_at']) as $row) {
                $number = isset($groupNos[$row->group_loan_id])
                    ? $numbers->member($groupNos[$row->group_loan_id], $seats[$row->group_loan_id] = ($seats[$row->group_loan_id] ?? 0) + 1)
                    : $numbers->next('loan', $row->branch_id, $at($row));
                DB::table('loans')->where('id', $row->id)->update(['legacy_no' => $row->loan_no, 'loan_no' => $number]);
            }
            foreach (DB::table('generated_documents')->whereNotNull('branch_id')->orderBy('id')->get(['id', 'document_no', 'branch_id', 'created_at']) as $row) {
                DB::table('generated_documents')->where('id', $row->id)->update([
                    'legacy_no' => $row->document_no, 'document_no' => $numbers->next('document', $row->branch_id, $at($row)),
                ]);
            }
        });
    }

    public function down(): void
    {
        DB::statement('UPDATE loans SET loan_no = legacy_no WHERE legacy_no IS NOT NULL');
        DB::statement('UPDATE generated_documents SET document_no = legacy_no WHERE legacy_no IS NOT NULL');
        Schema::table('generated_documents', fn (Blueprint $t) => $t->dropColumn('legacy_no'));
        Schema::table('group_loans', fn (Blueprint $t) => $t->dropColumn(['group_loan_no', 'amount_words', 'place', 'witness_1', 'witness_2']));
        Schema::table('loans', fn (Blueprint $t) => $t->dropColumn(['legacy_no', 'payout_mode', 'payout_reference', 'disbursed_by']));
        Schema::table('loan_approvals', fn (Blueprint $t) => $t->date('decided_at')->nullable()->change());
        Schema::dropIfExists('approval_levels');
        Schema::dropIfExists('number_sequences');
    }
};
