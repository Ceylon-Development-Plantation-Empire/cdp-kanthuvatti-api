<?php

namespace App\Support;

/** Every setting and its default. Add a business value here, never in the code that uses it. */
class SettingRegistry
{
    /** Branch code, year and sequence are all needed, or two records could get the same number. */
    private const NUMBER = ['string', 'max:60', 'regex:/^(?=.*\{BRANCHCODE\})(?=.*\{(YY|YYYY)\})(?=.*\{SEQ\d\}).+$/'];

    /** @return array<string, array{0: mixed, 1: list<mixed>, 2?: list<mixed>}> default, rules, rules per list item */
    public static function definitions(): array
    {
        $word = ['string', 'max:30', 'distinct'];

        return [
            'group.min_members' => [5, ['integer', 'min:1']],
            'group.max_members' => [15, ['integer', 'min:1']],
            'centre.min_members' => [5, ['integer', 'min:1']],
            'centre.max_members' => [50, ['integer', 'min:1']],
            'working.weekend_days' => [[0], ['array', 'max:6'], ['integer', 'between:0,6', 'distinct']], // 0 = Sunday
            'loan.first_due_after_days' => [7, ['integer', 'min:0']],
            'loan.fee_rate_ceiling' => [4, ['numeric', 'between:0,100']], // default highest percentage fee of a new plan
            'loan.fee_rate_floor' => [1, ['numeric', 'between:0,100']],
            // The limits a plan's fee must be within: a percentage fee by its rate, a fixed fee by its rupees.
            'loan.fee_amount_floor' => [500, ['numeric', 'min:0', 'max:999999999']],
            'loan.fee_amount_ceiling' => [2000, ['numeric', 'min:0', 'max:999999999']],
            'tax.gst_rate' => [18, ['numeric', 'between:0,100']],
            'loan.submit_requires_verified_copy' => [true, ['boolean']],
            // Off until products are set up: a loan may then be entered without one.
            'loan.product_required' => [false, ['boolean']],
            // 0 = no limit on how many times one loan may be extended.
            'extension.max_cycles' => [0, ['integer', 'between:0,100']],
            // Off: the person who asked for an extension cannot also approve it.
            'extension.requester_may_approve' => [false, ['boolean']],
            // What an extension does with instalments already missed, unless the request chooses otherwise.
            'extension.missed_payment_method' => ['overdue', ['in:carry_forward,recalculate,overdue']],
            'loan.witnesses_min' => [0, ['integer', 'between:0,20']],
            'loan.witnesses_max' => [2, ['integer', 'between:0,20']],
            'loan.backdate_max_days' => [0, ['integer', 'between:0,3650']], // 0 = no backdating
            'loan.payout_modes' => [['cash', 'bank', 'upi'], ['array', 'min:1'], $word],
            'collection.allow_partial' => [false, ['boolean']],
            'collection.entry_window_working_days' => [5, ['integer', 'min:0', 'max:60']],
            'collection.allocation_order' => [['fee', 'interest', 'principal'], ['array', 'size:3'], ['in:fee,interest,principal', 'distinct']],
            'credit.initial_score' => [70, ['integer', 'between:0,100']],
            'auth.max_failed_attempts' => [5, ['integer', 'between:1,100']],
            'auth.lock_minutes' => [15, ['integer', 'between:1,10080']],
            'leadership.roles' => [['leader', 'vice_leader', 'secretary', 'treasurer', 'centre_leader'], ['array', 'min:1'], $word],
            'lookup.marital_statuses' => [['married', 'unmarried', 'widowed', 'divorced', 'separated'], ['array', 'min:1'], $word],
            // A husband's name is asked for, and required, only for these marital statuses.
            'member.husband_required_for' => [['married'], ['array'], $word],
            'lookup.genders' => [['female', 'male', 'other'], ['array', 'min:1'], $word],
            // 1 = Monday to 7 = Sunday, the ISO week day: the days a centre may meet.
            'lookup.meeting_days' => [[1, 2, 3, 4, 5, 6, 7], ['array', 'min:1', 'max:7'], ['integer', 'between:1,7', 'distinct']],
            // How long the sign-in cookie lives after a password change.
            'auth.cookie_minutes' => [60 * 24 * 7, ['integer', 'between:5,525600']],
            'lookup.relationships' => [['husband', 'father', 'mother', 'son', 'daughter', 'other'], ['array', 'min:1'], $word],
            'numbering.loan' => ['L-{BRANCHCODE}-{YY}-{SEQ6}', self::NUMBER],
            'numbering.group_loan' => ['GL-{BRANCHCODE}-{YY}-{SEQ6}', self::NUMBER],
            'numbering.member' => ['M-{BRANCHCODE}-{YY}-{SEQ6}', self::NUMBER],
            'numbering.collection_sheet' => ['CS-{BRANCHCODE}-{YY}-{SEQ6}', self::NUMBER],
            'numbering.receipt' => ['R-{BRANCHCODE}-{YY}-{SEQ6}', self::NUMBER],
            'numbering.document' => ['D-{BRANCHCODE}-{YY}-{SEQ6}', self::NUMBER],
            'notifications.run_hour' => [8, ['integer', 'between:0,23']],
            'notifications.lookback_days' => [60, ['integer', 'between:1,365']], // how far back missing sheets are looked for
            'notifications.sms_driver' => ['log', ['in:log,dlt,off']],
            'reports.ageing_days' => [[30, 60, 90], ['array', 'min:1', 'max:6'], ['integer', 'min:1', 'distinct']],
            'dashboard.cache_seconds' => [60, ['integer', 'between:0,3600']],
            'dashboard.week_starts_on' => ['monday', ['in:sunday,monday,tuesday,wednesday,thursday,friday,saturday']],
            'dashboard.trend_weeks' => [12, ['integer', 'between:1,52']],
            'dashboard.maturity_weeks' => [4, ['integer', 'between:1,52']],
            'dashboard.leader_change_days' => [30, ['integer', 'between:1,365']],
            'dashboard.security_days' => [7, ['integer', 'between:1,90']],
            'workflow.reopen_window_days' => [14, ['integer', 'between:0,365']],
            'workflow.auto_reject_after_window' => [true, ['boolean']],
            'workflow.separate_users' => [false, ['boolean']],
            'workflow.reapply_after_days' => [0, ['integer', 'between:0,3650']],
            'kyc.home_country_code' => ['IN', ['string', 'size:2']],
            'kyc.home_id_types' => [['aadhaar', 'pan'], ['array', 'min:1'], ['in:aadhaar,pan', 'distinct']],
            'kyc.foreign_id_types' => [['passport', 'national_id', 'other'], ['array', 'min:1'], $word],
            // The form designer: paper sizes (width, height in mm, portrait), the colours and the limits of its number boxes.
            'designer.page_sizes' => [['A4' => [210, 297], 'A5' => [148, 210], 'A6' => [105, 148], 'Legal' => [216, 356], 'Letter' => [216, 279]], ['array', 'min:1'], ['array', 'size:2']],
            'designer.palette' => [['black' => '#000000', 'grey' => '#666666', 'light' => '#e6e6e6', 'blue' => '#1a3d7c', 'green' => '#1f6b3a', 'red' => '#8b1e1e'], ['array', 'min:1'], ['regex:/^#[0-9a-fA-F]{6}$/']],
            'designer.ranges' => [[
                'position' => [0, 600], 'margin' => [0, 60], 'base_size' => [7, 16], 'size' => [6, 72], 'line_height' => [1, 2.5],
                'border_width' => [0, 2], 'padding' => [0, 20], 'row_height' => [3, 80], 'table_rows' => [1, 200], 'table_columns' => [1, 12],
            ], ['array'], ['array', 'size:2']],
            'documents.allowed_mimes' => [['pdf', 'jpg', 'jpeg', 'png'], ['array', 'min:1'], ['in:pdf,jpg,jpeg,png', 'distinct']],
            // The front of the address in a printed form's QR code. In production: the app's permanent address,
            // because a printed paper cannot be changed afterwards.
            'documents.scan_base_url' => ['http://localhost:3000', ['string', 'url', 'max:200']],
            'documents.max_upload_kb' => [10240, ['integer', 'between:100,51200']],
            // The wording around an amount written in words.
            'documents.words_prefix_ta' => ['ரூபாய்', ['nullable', 'string', 'max:60']],
            'documents.words_suffix_ta' => ['மட்டும்', ['nullable', 'string', 'max:60']],
            'documents.words_prefix_en' => ['Rupees', ['nullable', 'string', 'max:60']],
            'documents.words_suffix_en' => ['Only', ['nullable', 'string', 'max:60']],
        ];
    }
}
