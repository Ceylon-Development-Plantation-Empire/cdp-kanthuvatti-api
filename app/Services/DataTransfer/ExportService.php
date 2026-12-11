<?php

namespace App\Services\DataTransfer;

use App\Models\Centre;
use App\Models\Group;
use App\Support\SensitiveValue;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * One row per record, ordered by business number. Import template columns come first and in the same
 * order, so a file can be loaded again; everything extra follows.
 */
class ExportService
{
    public const PERMISSIONS = [
        'members' => 'members.export', 'centres' => 'centres.export', 'groups' => 'groups.export', 'loans' => 'loans.export',
        'instalments' => 'loans.export', 'payments' => 'collections.export', 'collection_sheets' => 'collections.export',
        'leaders' => 'groups.export', 'repayment_record' => 'members.export',
    ];

    /**
     * @param  list<int>  $branches
     * @param  array{aadhaar: bool, bank: bool}  $full  whether those numbers may leave unmasked
     * @return iterable<array<string, mixed>>
     */
    public function rows(string $entity, array $branches, array $full): iterable
    {
        return $this->{str_replace('_', '', $entity)}($branches, $full);
    }

    private function centres(array $branches): iterable
    {
        return $this->each(DB::table('centres as c')->join('branches as b', 'b.id', '=', 'c.branch_id')
            ->leftJoin('users as u', 'u.id', '=', 'c.field_officer_user_id')->whereIn('c.branch_id', $branches)
            ->select('c.code', 'c.name', 'b.code as branch_code', 'c.village', 'c.formed_on', 'u.username as field_officer_username', 'c.is_active')
            ->orderBy('c.code')->orderBy('c.id'));
    }

    private function groups(array $branches): iterable
    {
        return $this->each(DB::table('groups as g')->join('centres as c', 'c.id', '=', 'g.centre_id')->whereIn('g.branch_id', $branches)
            ->select('g.code', 'g.name', 'c.code as centre_code', 'g.gender_policy', 'g.formed_on', 'g.status')
            ->orderBy('g.code')->orderBy('g.id'));
    }

    private function members(array $branches, array $full): iterable
    {
        $query = DB::table('members as m')->join('groups as g', 'g.id', '=', 'm.group_id')->join('districts as d', 'd.id', '=', 'm.district_id')
            ->leftJoin('nominees as n', 'n.member_id', '=', 'm.id')->leftJoin('relationships as r', 'r.id', '=', 'n.relationship_id')
            ->whereIn('m.branch_id', $branches)->whereNull('m.deleted_at')
            ->select('m.*', 'g.code as group_code', 'd.lgd_code', 'n.name_ta as nominee_name_ta', 'n.name_en as nominee_name_en', 'r.code as relationship_code', 'n.mobile as nominee_mobile')
            ->orderBy('m.member_no')->orderBy('m.id');

        foreach ($query->lazy(500) as $m) {
            yield [
                'member_no' => $m->member_no, 'group_code' => $m->group_code, 'joined_group_on' => $m->joined_group_on,
                'name_ta' => $m->name_ta, 'name_en' => $m->name_en, 'husband_name_ta' => $m->husband_name_ta, 'husband_name_en' => $m->husband_name_en,
                'gender' => $m->gender, 'address' => $m->address, 'district_lgd_code' => $m->lgd_code, 'pincode' => $m->pincode,
                'mobile1' => $m->mobile1, 'mobile2' => $m->mobile2, 'dob' => $m->dob, 'occupation' => $m->occupation, 'monthly_income' => $m->monthly_income,
                'aadhaar' => $this->number($m->aadhaar_enc, $m->aadhaar_last4, $full['aadhaar']),
                'bank_name' => $m->bank_name, 'bank_account' => $this->number($m->bank_account_enc, $m->bank_account_last4, $full['bank']),
                'bank_ifsc' => $m->bank_ifsc, 'nominee_name_ta' => $m->nominee_name_ta, 'nominee_name_en' => $m->nominee_name_en,
                'relationship_code' => $m->relationship_code, 'nominee_mobile' => $m->nominee_mobile, 'status' => $m->status,
            ];
        }
    }

    private function loans(array $branches): iterable
    {
        return $this->each(DB::table('loans as l')->join('members as m', 'm.id', '=', 'l.member_id')
            ->leftJoin('loan_config_groups as s', 's.id', '=', 'l.loan_config_group_id')->leftJoin('repayment_plans as p', 'p.id', '=', 'l.repayment_plan_id')
            ->leftJoin('group_loans as gl', 'gl.id', '=', 'l.group_loan_id')->whereIn('l.branch_id', $branches)
            ->selectRaw('coalesce(l.legacy_no, l.loan_no) as loan_ref, m.member_no, s.name as scheme_name, p.name as plan_name, l.principal, l.loan_date, l.disbursed_on, l.closed_on, l.purpose_text as purpose, l.loan_no, gl.group_loan_no, l.status, l.total_interest, l.total_payable, l.documentation_fee')
            ->orderBy('l.loan_no')->orderBy('gl.group_loan_no')->orderBy('l.id'));
    }

    private function instalments(array $branches): iterable
    {
        return $this->each(DB::table('loan_installments as i')->join('loans as l', 'l.id', '=', 'i.loan_id')->join('members as m', 'm.id', '=', 'l.member_id')
            ->whereIn('l.branch_id', $branches)
            ->select('l.loan_no', 'm.member_no', 'i.installment_no', 'i.due_date', 'i.principal_due', 'i.interest_due', 'i.fee_due', 'i.total_due', 'i.principal_paid', 'i.interest_paid', 'i.fee_paid', 'i.status', 'i.settled_on')
            ->orderBy('l.loan_no')->orderBy('i.installment_no')->orderBy('i.id'));
    }

    private function payments(array $branches): iterable
    {
        return $this->each(DB::table('loan_payments as y')->join('loans as l', 'l.id', '=', 'y.loan_id')->leftJoin('members as m', 'm.id', '=', 'y.payer_member_id')
            ->whereIn('y.branch_id', $branches)
            ->selectRaw('coalesce(l.legacy_no, l.loan_no) as loan_ref, y.collected_on, y.amount, m.member_no as payer_member_no, y.receipt_no as receipt_ref, l.loan_no, y.payment_type, y.entered_at')
            ->orderBy('l.loan_no')->orderBy('y.receipt_no')->orderBy('y.id'));
    }

    private function collectionsheets(array $branches): iterable
    {
        return $this->each(DB::table('collection_sheet_lines as li')->join('collection_sheets as s', 's.id', '=', 'li.collection_sheet_id')
            ->join('centres as c', 'c.id', '=', 's.centre_id')->join('members as m', 'm.id', '=', 'li.member_id')->join('loans as l', 'l.id', '=', 'li.loan_id')
            ->whereIn('s.branch_id', $branches)->select('s.sheet_no', 'c.code as centre_code', 's.collection_date', 's.status as sheet_status', 'm.member_no', 'l.loan_no', 'li.*')
            ->orderBy('s.sheet_no')->orderBy('li.id'), ['id', 'collection_sheet_id', 'member_id', 'loan_id', 'created_at', 'updated_at']);
    }

    private function leaders(array $branches): iterable
    {
        foreach ([[Group::class, 'groups', 'group'], [Centre::class, 'centres', 'centre']] as [$class, $table, $level]) {
            // Not "yield from": its keys would repeat across the two queries.
            foreach ($this->each(DB::table('leadership_terms as t')->join("{$table} as b", 'b.id', '=', 't.leadable_id')->join('members as m', 'm.id', '=', 't.member_id')
                ->where('t.leadable_type', $class)->whereIn('b.branch_id', $branches)
                ->selectRaw('? as level, b.code, t.role, m.member_no, m.name_ta, m.name_en, t.effective_from, t.effective_to', [$level])
                ->orderBy('b.code')->orderBy('t.effective_from')->orderBy('t.id')) as $row) {
                yield $row;
            }
        }
    }

    private function repaymentrecord(array $branches): iterable
    {
        return $this->each(DB::table('member_repayment_records as rr')->join('members as m', 'm.id', '=', 'rr.member_id')
            ->whereIn('m.branch_id', $branches)->whereNull('m.deleted_at')->select('m.member_no', 'm.name_ta', 'm.name_en', 'rr.*')
            ->orderBy('m.member_no')->orderBy('m.id'), ['id', 'member_id', 'created_at', 'updated_at']);
    }

    private function each(Builder $query, array $drop = []): iterable
    {
        foreach ($query->lazy(500) as $row) {
            yield array_diff_key((array) $row, array_flip($drop));
        }
    }

    private function number(?string $cipher, ?string $last4, bool $full): ?string
    {
        return $full && $cipher ? SensitiveValue::decrypt($cipher) : SensitiveValue::mask($last4);
    }
}
