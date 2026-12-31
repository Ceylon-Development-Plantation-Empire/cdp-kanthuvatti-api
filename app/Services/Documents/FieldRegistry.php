<?php

namespace App\Services\Documents;

use App\Models\ApprovalLevel;
use App\Models\CustomField;
use App\Models\Setting;

/**
 * The one registry of what a form can show. A field is: a key, the record kinds that have it, the path
 * its value is read from, and how it is written. Labels are in lang/{ta,en}/designer.php. To offer a new
 * column of a record, add one line here and its two labels. Fields staff define themselves and approval
 * levels are added from the database.
 *
 * In a path, {locale} is the document's language (the other one is used when that is empty). Paths start
 * at the records DocumentData puts in its context. Format "context" is filled in by the renderer.
 */
class FieldRegistry
{
    private const MEMBER = ['member', 'loan'];

    private const PLACE = ['member', 'loan', 'sheet'];

    private const LOAN = ['loan'];

    private const SHEET = ['sheet'];

    /** key => [kinds, path, format, setting that lists the choices] */
    private const FIELDS = [
        'member.name' => [self::MEMBER, 'member.name_{locale}', 'text'],
        'member.number' => [self::MEMBER, 'member.member_no', 'text'],
        'member.husband_name' => [self::MEMBER, 'member.husband_name_{locale}', 'text'],
        'member.address' => [self::MEMBER, 'computed.address', 'text'],
        'member.district' => [self::MEMBER, 'district.name_{locale}', 'text'],
        'member.mobile1' => [self::MEMBER, 'member.mobile1', 'text'],
        'member.mobile2' => [self::MEMBER, 'member.mobile2', 'text'],
        'member.joined_on' => [self::MEMBER, 'member.joined_group_on', 'date'],
        'member.date_of_birth' => [self::MEMBER, 'member.date_of_birth', 'date'],
        'member.occupation' => [self::MEMBER, 'member.occupation', 'text'],
        'member.marital_status' => [self::MEMBER, 'member.marital_status', 'choice', 'lookup.marital_statuses'],
        'member.gender' => [self::MEMBER, 'member.gender', 'choice', 'lookup.genders'],
        'member.aadhaar_masked' => [self::MEMBER, 'member.aadhaar_masked', 'text'],
        'member.pan_masked' => [self::MEMBER, 'member.pan_masked', 'text'],
        'member.bank_name' => [self::MEMBER, 'member.bank_name', 'text'],
        'member.bank_account_masked' => [self::MEMBER, 'member.bank_account_masked', 'text'],
        'nominee.name' => [self::MEMBER, 'member.nominee_name_{locale}', 'text'],
        'nominee.relationship' => [self::MEMBER, 'member.nominee_relationship', 'choice', 'lookup.relationships'],
        'nominee.mobile' => [self::MEMBER, 'member.nominee_mobile', 'text'],
        'nominee.address' => [self::MEMBER, 'member.nominee_address', 'text'],
        'group.code' => [self::MEMBER, 'group.code', 'text'],
        'group.name' => [self::MEMBER, 'group.name', 'text'],
        'centre.code' => [self::PLACE, 'centre.code', 'text'],
        'centre.name' => [self::PLACE, 'centre.name', 'text'],
        'centre.leader_name' => [self::PLACE, 'leader.name_{locale}', 'text'],
        'branch.name' => [self::PLACE, 'centre.branch.name', 'text'],
        'loan.no' => [self::LOAN, 'loan.loan_no', 'text'],
        'loan.date' => [self::LOAN, 'computed.loan_date', 'date'],
        'loan.end_date' => [self::LOAN, 'computed.end_date', 'date'],
        'loan.amount' => [self::LOAN, 'loan.principal', 'rupees'],
        'loan.amount_words' => [self::LOAN, 'loan.principal', 'words'],
        'loan.term' => [self::LOAN, 'computed.term', 'text'],
        'loan.purpose' => [self::LOAN, 'loan.purpose', 'text'],
        'loan.place' => [self::LOAN, 'loan.place', 'text'],
        'loan.interest_rate' => [self::LOAN, 'terms.interest_rate', 'percent'],
        'loan.total_interest' => [self::LOAN, 'terms.total_interest', 'money'],
        'loan.total_payable' => [self::LOAN, 'terms.total_repayment', 'money'],
        'loan.fee' => [self::LOAN, 'terms.fee', 'money'],
        'loan.net_disbursement' => [self::LOAN, 'terms.net_disbursement', 'money'],
        'loan.gst' => [self::LOAN, 'terms.gst', 'money'],
        'loan.gst_rate' => [self::LOAN, 'terms.gst_rate', 'percent'],
        'loan.total_charges' => [self::LOAN, 'terms.total_charges', 'money'],
        'loan.total_cost' => [self::LOAN, 'terms.total_customer_cost', 'money'],
        'loan.schedule_principal' => [self::LOAN, 'computed.schedule_principal', 'money'],
        'loan.schedule_interest' => [self::LOAN, 'computed.schedule_interest', 'money'],
        'loan.schedule_total' => [self::LOAN, 'computed.schedule_total', 'money'],
        'loan.stage_summary' => [self::LOAN, 'computed.stage_summary', 'text'],
        'loan.reviewer_name' => [self::LOAN, 'signers.reviewer', 'text'],
        'loan.disburser_name' => [self::LOAN, 'signers.disburser', 'text'],
        'plan.name' => [self::LOAN, 'plan.name', 'text'],
        'plan.code' => [self::LOAN, 'plan.code', 'text'],
        'witness.1' => [self::LOAN, 'loan.witnesses.0.name', 'text'],
        'witness.2' => [self::LOAN, 'loan.witnesses.1.name', 'text'],
        'date.today' => [self::PLACE, 'computed.today', 'date'],
        'document.no' => [self::PLACE, null, 'context'],
        'printed.at' => [self::PLACE, null, 'context'],
        'page.number' => [self::PLACE, null, 'context'],
        'page.total' => [self::PLACE, null, 'context'],
        'sheet.no' => [self::SHEET, 'sheet.sheet_no', 'text'],
        'sheet.date' => [self::SHEET, 'sheet.collection_date', 'date'],
        'sheet.expected' => [self::SHEET, 'computed.expected', 'money'],
    ];

    /** Fields a signature box may be bound to, besides the approval levels. */
    private const SIGNERS = ['loan.reviewer_name', 'loan.disburser_name', 'centre.leader_name'];

    /** Where the rows of a table can come from: the record kinds and the columns. */
    public const ROWS = [
        'schedule' => [self::LOAN, ['installment_no', 'due_date', 'opening_principal', 'principal_due', 'interest_due', 'instalment', 'closing_principal', 'rate_slab', 'fee_due', 'total_due', 'stage', 'cumulative_repaid']],
        'collection_lines' => [self::SHEET, ['group', 'member_no', 'member_name', 'loan_no', 'installment_no', 'expected']],
    ];

    /** Document types whose verified picture a photo box can show. */
    public const PHOTOS = ['member_photo', 'nominee_photo'];

    /** Custom fields: what they apply to => [key prefix, record kinds]. */
    private const CUSTOM = [
        'member' => ['member', self::MEMBER], 'loan' => ['loan', self::LOAN],
        'member_group' => ['group', self::MEMBER], 'centre' => ['centre', self::PLACE],
    ];

    /**
     * Every field, those from the database included. A field that is switched off stays listed (a form
     * that already shows it must still save), marked so the screen does not offer it.
     *
     * @return array<string, array{ta:string, en:string, kinds:list<string>, path:?string, format:string, active:bool, signer:bool, options?:list<array{value:string, ta:string, en:string}>}>
     */
    public static function all(): array
    {
        $fields = [];
        foreach (self::FIELDS as $key => $def) {
            [$kinds, $path, $format] = $def;
            $fields[$key] = self::labels("designer.fields.{$key}") + [
                'kinds' => $kinds, 'path' => $path, 'format' => $format, 'active' => true, 'signer' => in_array($key, self::SIGNERS, true),
            ];
            if (isset($def[3])) {
                $fields[$key]['options'] = array_map(fn ($value) => ['value' => (string) $value] + self::choice((string) $value), array_values((array) Setting::get($def[3])));
            }
        }
        // One per loan approval level, so a new level can be bound to a box without code.
        foreach (ApprovalLevel::where('applies_to', 'loan')->orderBy('level_no')->get() as $level) {
            $fields["loan.approver_{$level->level_no}_name"] = [
                'ta' => $level->name, 'en' => $level->name, 'kinds' => self::LOAN, 'path' => "signers.approver_{$level->level_no}",
                'format' => 'text', 'active' => (bool) $level->is_active, 'signer' => true,
            ];
        }
        foreach (CustomField::orderBy('applies_to')->orderBy('sort_order')->orderBy('id')->get() as $custom) {
            [$prefix, $kinds] = self::CUSTOM[$custom->applies_to];
            $key = "{$prefix}.custom.{$custom->code}";
            $fields[$key] = [
                'ta' => $custom->label_ta, 'en' => $custom->label_en, 'kinds' => $kinds, 'path' => "custom.{$prefix}.{$custom->code}",
                'format' => 'custom', 'active' => (bool) $custom->is_active, 'signer' => false,
            ];
            if ($custom->field_type === 'select') {
                $fields[$key]['options'] = array_map(fn (array $o) => [
                    'value' => (string) $o['value'], 'ta' => (string) ($o['label_ta'] ?? $o['value']), 'en' => (string) ($o['label_en'] ?? $o['value']),
                ], array_values($custom->options ?? []));
            } elseif ($custom->field_type === 'yes_no') {
                $fields[$key]['options'] = [['value' => '1'] + self::choice('yes'), ['value' => '0'] + self::choice('no')];
            }
        }

        return $fields;
    }

    /** A label in both languages. @return array{ta:string, en:string} */
    public static function labels(string $key): array
    {
        return ['ta' => __($key, [], 'ta'), 'en' => __($key, [], 'en')];
    }

    /** The label of a list value; a value staff added to a list reads as it was typed. @return array{ta:string, en:string} */
    public static function choice(string $value): array
    {
        return trans()->has("designer.choices.{$value}", 'en', false)
            ? self::labels("designer.choices.{$value}")
            : ['ta' => ucfirst($value), 'en' => ucfirst($value)];
    }
}
