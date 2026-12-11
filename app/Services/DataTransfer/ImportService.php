<?php

namespace App\Services\DataTransfer;

use App\Exceptions\BusinessException;
use App\Http\Controllers\V1\CentreController;
use App\Http\Controllers\V1\GroupController;
use App\Http\Requests\SaveMemberRequest;
use App\Models\Branch;
use App\Models\Centre;
use App\Models\Group;
use App\Models\Loan;
use App\Models\LoanConfigGroup;
use App\Models\LoanPayment;
use App\Models\Member;
use App\Models\Territory\District;
use App\Models\User;
use App\Services\Access\BranchScope;
use App\Services\Collection\PaymentService;
use App\Services\Collection\RepaymentRecordService;
use App\Services\LoanService;
use App\Services\MemberService;
use App\Services\Settings\SettingResolver;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Brings paper records in. Every row goes through the same rules and services as the screens;
 * a dry run does exactly that inside a transaction which is then thrown away.
 */
class ImportService
{
    /** type => [extra permission, template columns] */
    public const TYPES = [
        'centres' => ['centres.create', ['code', 'name', 'branch_code', 'village', 'formed_on', 'field_officer_username']],
        'groups' => ['groups.create', ['code', 'name', 'centre_code', 'gender_policy', 'formed_on', 'status']],
        'members' => ['members.create', ['member_no', 'group_code', 'joined_group_on', 'name_ta', 'name_en', 'husband_name_ta', 'husband_name_en', 'gender', 'address', 'district_lgd_code', 'pincode', 'mobile1', 'mobile2', 'dob', 'occupation', 'monthly_income', 'aadhaar', 'bank_name', 'bank_account', 'bank_ifsc', 'nominee_name_ta', 'nominee_name_en', 'relationship_code', 'nominee_mobile']],
        'group_memberships' => ['groups.members.manage', ['member_no', 'group_code', 'joined_on']],
        'historic_loans' => ['loans.create', ['loan_ref', 'member_no', 'scheme_name', 'plan_name', 'principal', 'loan_date', 'disbursed_on', 'closed_on', 'purpose']],
        'historic_payments' => ['collections.direct_payment', ['loan_ref', 'collected_on', 'amount', 'payer_member_no', 'receipt_ref']],
    ];

    private const DATES = ['formed_on', 'joined_group_on', 'joined_on', 'dob', 'loan_date', 'disbursed_on', 'closed_on', 'collected_on'];

    public function __construct(
        private SettingResolver $settings,
        private BranchScope $scope,
        private MemberService $members,
        private LoanService $loans,
        private PaymentService $payments,
        private RepaymentRecordService $records,
    ) {}

    /** @return list<array<string, string|null>> keyed by column name */
    public function read(string $path, string $type): array
    {
        $file = fopen($path, 'r');
        $header = fgetcsv($file, escape: '') ?: [];
        $header = array_map(fn ($h) => strtolower(trim(preg_replace('/^\xEF\xBB\xBF/', '', (string) $h))), $header);
        $columns = self::TYPES[$type][1];
        if ($missing = array_diff($columns, $header)) {
            throw new BusinessException('Missing columns: '.implode(', ', $missing), 422);
        }

        $max = $this->settings->get('import.max_rows');
        $rows = [];
        while (($line = fgetcsv($file, escape: '')) !== false) {
            if (trim(implode('', $line)) === '') {
                continue;
            }
            if (count($rows) >= $max) {
                throw new BusinessException("A file may hold at most {$max} rows.", 422);
            }
            $row = [];
            foreach ($columns as $column) {
                $value = trim((string) ($line[array_search($column, $header, true)] ?? ''));
                // Take back the quote an export adds in front of formula-like text.
                $value = preg_replace('/^\'(?=[=+\-@])/', '', $value);
                if (in_array($column, self::DATES, true) && preg_match('/^(\d{1,2})[-\/](\d{1,2})[-\/](\d{4})$/', $value, $m)) {
                    $value = sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);
                }
                $row[$column] = $value === '' ? null : $value;
            }
            $rows[] = $row;
        }
        fclose($file);
        if ($rows === []) {
            throw new BusinessException('The file has no rows.', 422);
        }

        return $rows;
    }

    /** Dry run: stores the batch and a report, and no business record. */
    public function validate(string $type, string $path, string $name, User $user): int
    {
        $rows = $this->read($path, $type);
        $errors = $this->process($type, $rows, $user, null);

        $batch = DB::table('import_batches')->insertGetId([
            'importer' => $type, 'file_path' => mb_substr($name, 0, 200), 'status' => 'validated', 'total_rows' => count($rows),
            'valid_rows' => count($rows) - count($errors), 'invalid_rows' => count($errors), 'mode' => 'all_or_nothing',
            'created_by' => $user->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach ($rows as $i => $row) {
            DB::table('import_rows')->insert([
                'import_batch_id' => $batch, 'row_no' => $i + 2,
                // Encrypted: rows hold Aadhaar and bank numbers.
                'payload' => json_encode(Crypt::encryptString(json_encode($row))),
                'errors' => isset($errors[$i]) ? json_encode($errors[$i]) : null,
                'status' => isset($errors[$i]) ? 'invalid' : 'valid', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return $batch;
    }

    /** @return bool whether anything was saved */
    public function apply(object $batch, string $mode, User $user): bool
    {
        $claimed = DB::table('import_batches')->where(['id' => $batch->id, 'status' => 'validated'])->update(['status' => 'committing']);
        if (! $claimed) {
            throw new BusinessException('This batch has already been applied.');
        }

        $stored = DB::table('import_rows')->where('import_batch_id', $batch->id)->orderBy('row_no')->get();
        $rows = $stored->map(fn ($row) => json_decode(Crypt::decryptString(json_decode($row->payload)), true))->all();

        try {
            $errors = $this->process($batch->importer, $rows, $user, $mode);
        } catch (\Throwable $e) {
            DB::table('import_batches')->where('id', $batch->id)->update(['status' => 'validated']);
            throw $e;
        }
        $saved = $mode === 'skip_invalid' ? count($rows) > count($errors) : $errors === [];

        foreach ($stored as $i => $row) {
            $status = isset($errors[$i]) ? 'invalid' : ($saved ? 'committed' : 'valid');
            DB::table('import_rows')->where('id', $row->id)->update([
                'status' => $status, 'errors' => isset($errors[$i]) ? json_encode($errors[$i]) : null, 'updated_at' => now(),
            ] + ($status === 'committed' ? ['payload' => json_encode('')] : []));
        }
        DB::table('import_batches')->where('id', $batch->id)->update([
            'status' => $saved ? 'committed' : 'validated', 'mode' => $mode, 'committed_by' => $saved ? $user->id : null,
            'valid_rows' => count($rows) - count($errors), 'invalid_rows' => count($errors), 'updated_at' => now(),
        ]);

        return $saved;
    }

    /**
     * Runs every row. With no mode nothing is kept.
     *
     * @return array<int, list<string>> row index => messages
     */
    private function process(string $type, array $rows, User $user, ?string $mode): array
    {
        $errors = [];
        DB::beginTransaction();
        try {
            foreach ($rows as $i => $row) {
                try {
                    DB::transaction(fn () => $this->row($type, $row, $user));
                } catch (\Throwable $e) {
                    $errors[$i] = $this->messages($e);
                }
            }
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }
        $mode !== null && ($mode === 'skip_invalid' || $errors === []) ? DB::commit() : DB::rollBack();

        return $errors;
    }

    private function messages(\Throwable $e): array
    {
        if ($e instanceof ValidationException) {
            return collect($e->errors())->flatten()->values()->all();
        }
        if ($e instanceof BusinessException) {
            return [$e->getMessage()];
        }
        if ($e instanceof ModelNotFoundException) {
            return ['A record this row points to was not found.'];
        }
        if ($e instanceof QueryException && ($e->errorInfo[1] ?? null) === 1062) {
            return ['Duplicate record.'];
        }
        // Never the exception text: it can hold values and SQL.
        Log::error('Import row failed', ['type' => $e::class, 'at' => $e->getFile().':'.$e->getLine()]);

        return ['This row could not be saved.'];
    }

    private function row(string $type, array $row, User $user): void
    {
        match ($type) {
            'centres' => $this->centre($row, $user),
            'groups' => $this->group($row),
            'members' => $this->member($row, $user),
            'group_memberships' => $this->membership($row, $user),
            'historic_loans' => $this->loan($row, $user),
            'historic_payments' => $this->payment($row, $user),
        };
    }

    private function found(mixed $value, string $what): mixed
    {
        return $value ?? throw new BusinessException("{$what} was not found.", 422);
    }

    private function centre(array $row, User $user): void
    {
        $row['branch_id'] = $this->found(Branch::where('code', $row['branch_code'])->value('id'), 'Branch');
        $row['field_officer_user_id'] = $row['field_officer_username'] === null ? null
            : $this->found(User::where('username', $row['field_officer_username'])->value('id'), 'Field officer');
        $data = Validator::validate($row, CentreController::rules());
        $this->scope->ensure((int) $data['branch_id']);
        $centre = Centre::create($data);
        if ($centre->field_officer_user_id) {
            DB::table('centre_officer_assignments')->insert([
                'centre_id' => $centre->id, 'user_id' => $centre->field_officer_user_id, 'assigned_from' => today()->toDateString(),
                'assigned_by' => $user->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    private function group(array $row): void
    {
        $centre = $this->found(Centre::where('code', $row['centre_code'])->first(), 'Centre');
        $data = Validator::validate(['centre_id' => $centre->id] + $row, GroupController::rules());
        (new Group)->forceFill($data + ['branch_id' => $centre->branch_id])->save();
    }

    private function member(array $row, User $user): void
    {
        $group = $this->found(Group::where('code', $row['group_code'])->first(), 'Group');
        // A masked number from an export is not a number.
        foreach (['aadhaar', 'bank_account'] as $key) {
            $row[$key] = str_starts_with((string) $row[$key], 'X') ? null : $row[$key];
        }
        $row['group_id'] = $group->id;
        $row['district_id'] = District::where('lgd_code', $row['district_lgd_code'])->value('id');
        $row['relationship_id'] = DB::table('relationships')->where('code', $row['relationship_code'])->value('id');
        $row['gender'] ??= 'female';

        $rules = (new SaveMemberRequest)->rules();
        unset($rules['member_photo'], $rules['nominee_photo']);
        $rules['member_no'] = ['nullable', 'string', 'max:20', 'unique:members,member_no'];
        $data = Validator::validate($row, $rules);

        $member = new Member;
        if (isset($data['member_no'])) {
            $member->member_no = $data['member_no'];
        }
        unset($data['member_no']);
        $this->members->save($member, $data, $user->id);
    }

    private function membership(array $row, User $user): void
    {
        $data = Validator::validate($row, [
            'member_no' => ['required'], 'group_code' => ['required'],
            'joined_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
        ]);
        $this->members->join(
            $this->found(Member::where('member_no', $data['member_no'])->first(), 'Member'),
            $this->found(Group::where('code', $data['group_code'])->first(), 'Group'),
            $data['joined_on'], $user->id,
        );
    }

    private function loan(array $row, User $user): void
    {
        $data = Validator::validate($row, [
            'loan_ref' => ['required', 'string', 'max:30'], 'member_no' => ['required'], 'scheme_name' => ['required'], 'plan_name' => ['required'],
            'principal' => ['required', 'numeric', 'decimal:0,2', 'gt:0'],
            'loan_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'disbursed_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:loan_date', 'before_or_equal:today'],
            'closed_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:disbursed_on', 'before_or_equal:today'],
            'purpose' => ['nullable', 'string', 'max:500'],
        ]);
        $member = $this->found(Member::where('member_no', $data['member_no'])->first(), 'Member');
        $scheme = $this->found(LoanConfigGroup::where('name', $data['scheme_name'])->orderByDesc('version')->first(), 'Loan scheme');
        $plan = $this->found($scheme->plans()->where('repayment_plans.name', $data['plan_name'])->first(), 'Repayment plan of this scheme');
        $this->loans->importHistoric($member, $data + ['config_group_id' => $scheme->id, 'plan_id' => $plan->id], $user->id);
    }

    private function payment(array $row, User $user): void
    {
        $data = Validator::validate($row, [
            'loan_ref' => ['required', 'string', 'max:30'],
            'collected_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'amount' => ['required', 'numeric', 'decimal:0,2', 'gt:0'],
            'payer_member_no' => ['nullable'], 'receipt_ref' => ['nullable', 'string', 'max:40'],
        ]);
        $loan = $this->found(
            Loan::where(fn ($q) => $q->where('legacy_no', $data['loan_ref'])->orWhere('loan_no', $data['loan_ref']))->lockForUpdate()->first(),
            'Loan',
        );
        if ($loan->status !== 'disbursed') {
            throw new BusinessException('Money can only be recorded against a running loan.');
        }
        $payer = $data['payer_member_no'] === null ? (int) $loan->member_id
            : (int) $this->found(Member::where('member_no', $data['payer_member_no'])->where('group_id', $loan->group_id)->value('id'), 'Payer in the same group');
        $amount = PaymentService::money($data['amount']);
        $key = 'import:'.hash('sha256', implode('|', [$loan->id, $data['collected_on'], (string) $amount, $data['receipt_ref'], $payer]));
        if (LoanPayment::where('idempotency_key', $key)->exists()) {
            throw new BusinessException('This payment was already imported.');
        }
        $this->payments->record($loan, $amount, [
            'payment_type' => $payer === (int) $loan->member_id ? 'repayment' : 'group_cover',
            'collected_on' => $data['collected_on'], 'collected_by' => $user->id,
            'entered_by' => $user->id, 'payer_member_id' => $payer, 'idempotency_key' => $key,
        ]);
        $this->payments->closeIfRepaid($loan, $data['collected_on'], $user->id);
        $this->records->refresh([$loan->member_id, $payer]);
    }
}
