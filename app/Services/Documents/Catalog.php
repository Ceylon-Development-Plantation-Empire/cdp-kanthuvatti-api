<?php

namespace App\Services\Documents;

use App\Models\ApprovalLevel;
use App\Models\CustomField;

/** Everything a layout may use. A source or a setting that is not listed here is refused. */
class Catalog
{
    public const BLOCKS = ['header', 'field_grid', 'photo_box', 'text', 'table', 'signature_row', 'approver_row', 'divider', 'spacer', 'image'];

    /** The elements a version 2 layout is made of. */
    public const ELEMENTS = ['text', 'field', 'table', 'photo', 'signature', 'rect', 'line', 'image', 'qr'];

    /** What a form is printed for. A group loan has no printed data yet, so it is not offered. */
    public const KINDS = ['member', 'loan', 'sheet'];

    public const PAGE_SIZES = ['A4', 'A5', 'A6', 'Legal', 'Letter'];

    public const PALETTE = ['black' => '#000000', 'grey' => '#666666', 'light' => '#e6e6e6', 'blue' => '#1a3d7c', 'green' => '#1f6b3a', 'red' => '#8b1e1e'];

    public const PHOTOS = ['member_photo' => ['ta' => 'உறுப்பினர்', 'en' => 'Member'], 'nominee_photo' => ['ta' => 'நியமனதாரர்', 'en' => 'Nominee']];

    /** Where the rows of a table can come from, and what each row can show. */
    public const ROWS = [
        'schedule' => [
            'installment_no' => ['ta' => 'எண்', 'en' => 'No.'], 'due_date' => ['ta' => 'செலுத்தும் நாள்', 'en' => 'Due date'],
            'principal_due' => ['ta' => 'அசல்', 'en' => 'Principal'], 'interest_due' => ['ta' => 'வட்டி', 'en' => 'Interest'],
            'fee_due' => ['ta' => 'கட்டணம்', 'en' => 'Fee'], 'total_due' => ['ta' => 'மொத்தம்', 'en' => 'Total'],
            'stage' => ['ta' => 'கட்டம்', 'en' => 'Stage'], 'cumulative_repaid' => ['ta' => 'இதுவரை செலுத்தியது', 'en' => 'Repaid so far'],
            'opening_principal' => ['ta' => 'தொடக்க நிலுவை', 'en' => 'Opening principal'], 'closing_principal' => ['ta' => 'முடிவு நிலுவை', 'en' => 'Closing principal'],
            'rate_slab' => ['ta' => 'வட்டி விகிதம்', 'en' => 'Rate slab'], 'instalment' => ['ta' => 'தவணை', 'en' => 'Instalment'],
        ],
        'collection_lines' => [
            'group' => ['ta' => 'குழு', 'en' => 'Group'], 'member_no' => ['ta' => 'உறுப்பினர் எண்', 'en' => 'Member no.'],
            'member_name' => ['ta' => 'உறுப்பினர் பெயர்', 'en' => 'Member name'], 'loan_no' => ['ta' => 'கடன் எண்', 'en' => 'Loan no.'],
            'installment_no' => ['ta' => 'தவணை', 'en' => 'Instalment'], 'expected' => ['ta' => 'தொகை', 'en' => 'Expected'],
        ],
    ];

    /** source => [Tamil, English]. The part before the dot says what the document must be printed for. */
    private const SOURCES = [
        'member.name' => ['உறுப்பினர் பெயர்', 'Member name'], 'member.number' => ['உறுப்பினர் எண்', 'Member number'],
        'member.husband_name' => ['கணவர் பெயர்', 'Husband name'], 'member.address' => ['முகவரி', 'Address'],
        'member.district' => ['மாவட்டம்', 'District'], 'member.mobile1' => ['கைப்பேசி 1', 'Mobile 1'],
        'member.mobile2' => ['கைப்பேசி 2', 'Mobile 2'], 'member.joined_on' => ['குழுவில் சேர்ந்த நாள்', 'Joined group on'],
        'member.date_of_birth' => ['பிறந்த தேதி', 'Date of birth'], 'member.occupation' => ['தொழில்', 'Occupation'],
        'member.aadhaar_masked' => ['ஆதார் (மறைக்கப்பட்டது)', 'Aadhaar (masked)'], 'member.pan_masked' => ['PAN (மறைக்கப்பட்டது)', 'PAN (masked)'],
        'member.bank_name' => ['வங்கி', 'Bank'], 'member.bank_account_masked' => ['வங்கிக் கணக்கு (மறைக்கப்பட்டது)', 'Bank account (masked)'],
        'nominee.name' => ['நியமனதாரர் பெயர்', 'Nominee name'], 'nominee.relationship' => ['உறவு', 'Relationship'],
        'nominee.mobile' => ['நியமனதாரர் கைப்பேசி', 'Nominee mobile'], 'nominee.address' => ['நியமனதாரர் முகவரி', 'Nominee address'],
        'group.code' => ['குழு எண்', 'Group number'], 'group.name' => ['குழுவின் பெயர்', 'Group name'],
        'centre.code' => ['மைய எண்', 'Centre number'], 'centre.name' => ['மையத்தின் பெயர்', 'Centre name'],
        'centre.leader_name' => ['மையத்தலைவி பெயர்', 'Centre leader'], 'branch.name' => ['கிளையின் பெயர்', 'Branch name'],
        'loan.no' => ['கடன் எண்', 'Loan number'], 'loan.date' => ['கடன் பெற்ற தேதி', 'Loan date'],
        'loan.end_date' => ['கடன் முடியும் தேதி', 'Loan end date'], 'loan.amount' => ['கடன் தொகை', 'Loan amount'],
        'loan.amount_words' => ['தொகை எழுத்தில்', 'Amount in words'], 'loan.term' => ['தவணைக் காலம்', 'Term'],
        'loan.purpose' => ['கடன் கோரும் காரியம்', 'Purpose'], 'loan.place' => ['இடம்', 'Place'],
        'loan.interest_rate' => ['வட்டி விகிதம்', 'Interest rate'], 'loan.total_interest' => ['மொத்த வட்டி', 'Total interest'],
        'loan.total_payable' => ['செலுத்த வேண்டிய மொத்தம்', 'Total payable'], 'loan.fee' => ['ஆவணக் கட்டணம்', 'Documentation fee'],
        'loan.net_disbursement' => ['கையில் பெறும் தொகை', 'Net payout'],
        'loan.schedule_principal' => ['அட்டவணை அசல் மொத்தம்', 'Schedule principal total'], 'loan.schedule_interest' => ['அட்டவணை வட்டி மொத்தம்', 'Schedule interest total'],
        'loan.schedule_total' => ['அட்டவணை மொத்தம்', 'Schedule total'], 'loan.stage_summary' => ['கட்டச் சுருக்கம்', 'Stage summary'],
        'plan.name' => ['திட்டம்', 'Plan'], 'plan.code' => ['திட்டக் குறியீடு', 'Plan code'],
        'witness.1' => ['சாட்சி 1', 'Witness 1'], 'witness.2' => ['சாட்சி 2', 'Witness 2'],
        'date.today' => ['இன்றைய தேதி', 'Printing date'],
        'document.no' => ['ஆவண எண்', 'Document number'], 'printed.at' => ['அச்சிட்ட நேரம்', 'Printed at'],
        'page.number' => ['பக்கம்', 'Page number'], 'page.total' => ['மொத்தப் பக்கங்கள்', 'Total pages'],
        'sheet.no' => ['தாள் எண்', 'Sheet number'], 'sheet.date' => ['வசூல் தேதி', 'Collection date'], 'sheet.expected' => ['எதிர்பார்க்கும் தொகை', 'Expected total'],
    ];

    /** Every source with its labels, custom fields included. @return array<string, array{ta:string, en:string}> */
    public static function sources(): array
    {
        $sources = array_map(fn (array $label) => ['ta' => $label[0], 'en' => $label[1]], self::SOURCES);
        $sources['loan.reviewer_name'] = ['ta' => 'சரிபார்த்தவர்', 'en' => 'Reviewed by'];
        // One per loan approval level, so a new level can be bound to a box without code.
        foreach (ApprovalLevel::where('applies_to', 'loan')->orderBy('level_no')->get() as $level) {
            $sources["loan.approver_{$level->level_no}_name"] = ['ta' => $level->name, 'en' => $level->name];
        }
        $sources['loan.disburser_name'] = ['ta' => 'வழங்கியவர்', 'en' => 'Disbursed by'];
        $prefix = ['member' => 'member', 'loan' => 'loan', 'member_group' => 'group', 'centre' => 'centre'];
        foreach (CustomField::orderBy('applies_to')->orderBy('sort_order')->get() as $field) {
            $sources["{$prefix[$field->applies_to]}.custom.{$field->code}"] = ['ta' => $field->label_ta, 'en' => $field->label_en];
        }

        return $sources;
    }

    public static function all(): array
    {
        return [
            'blocks' => self::BLOCKS,
            'elements' => self::ELEMENTS,
            'kinds' => self::KINDS,
            'page_sizes' => self::PAGE_SIZES,
            'orientations' => ['P', 'L'],
            'palette' => self::PALETTE,
            'style' => ['base_size' => [7, 16], 'size' => [6, 30], 'line_height' => [1, 2.5], 'border_width' => [0, 2], 'margin' => [0, 60]],
            'align' => ['left', 'center', 'right', 'justify'],
            'photos' => self::PHOTOS,
            'sources' => self::sources(),
            'rows' => self::ROWS,
        ];
    }
}
