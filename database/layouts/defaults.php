<?php

// The first published version of each template. After seeding they are edited in the app, never here.

$words = fn (string $ta, string $en) => ['ta' => $ta, 'en' => $en];
$app = fn (string $key) => ['ta' => __("application.{$key}", [], 'ta'), 'en' => __("application.{$key}", [], 'en')];
$same = fn (string $text) => ['ta' => $text, 'en' => $text];
$field = fn (array $label, string $source, array $extra = []) => ['label' => $label, 'source' => $source] + $extra;

$layout = fn (array $blocks, array $page = [], array $style = []) => [
    'page' => $page + ['size' => 'A4', 'orientation' => 'P', 'margins' => ['top' => 21, 'right' => 10, 'bottom' => 12, 'left' => 10]],
    'style' => $style + ['base_size' => 9.5, 'line_height' => 1.3, 'border_width' => 0.25, 'border_color' => 'black'],
    'blocks' => $blocks,
];

$header = fn (array $subtitle, ?string $logo = 'default') => [
    'id' => 'header', 'type' => 'header', 'logo' => $logo, 'logo_width' => 36, 'size' => 20,
    'title' => $same('CDP CAPITAL (PVT) LTD'), 'subtitle' => $subtitle,
];

$promise = fn (string $locale) => implode("\n\n", [
    __('application.date', [], $locale).' : {loan.date}',
    __('application.i', [], $locale).' {member.name}',
    __('application.promise', ['amount' => '{loan.amount}', 'words' => '{loan.amount_words}'], $locale),
]);

$column = fn (array $header, string $source, int $width, string $align = 'left') => compact('header', 'source', 'width', 'align');

$photos = [['source' => 'member_photo', 'width' => 30, 'height' => 37], ['source' => 'nominee_photo', 'width' => 30, 'height' => 37]];

// Helpers for placed (version 2) forms. Every place is in millimetres from the top-left corner of the paper.
$put = fn (string $id, string $type, array $at, array $extra = []) => ['id' => $id, 'type' => $type] + array_combine(['x', 'y', 'w', 'h'], $at) + $extra;
$say = fn (string $id, array $at, array $text, array $extra = []) => $put($id, 'text', $at, ['text' => $text, 'padding' => 0] + $extra);
$cell = fn (array $text, array $extra = []) => ['text' => $text] + $extra;
$placed = fn (array $elements, array $page = [], array $style = []) => [
    'version' => 2, 'locale' => 'ta',
    'page' => $page + ['size' => 'A4', 'orientation' => 'P', 'margins' => ['top' => 10, 'right' => 10, 'bottom' => 10, 'left' => 10]],
    'style' => $style + ['base_size' => 10, 'line_height' => 1.3, 'border_width' => 0.2, 'border_color' => 'black'],
    'elements' => $elements,
];
// The document number as a small QR code with its number beside it: the way a scanned form finds its record.
$stamp = fn (float $x, float $y, float $side = 12) => [
    $put('qr', 'qr', [$x, $y, $side, $side]),
    $say('document_no', [$x - 42, $y + $side / 2 - 1.5, 40, 3.5], ['ta' => '{document.no}', 'en' => '{document.no}'], ['size' => 7, 'align' => 'right', 'color' => 'grey']),
];
// CDP branding, used by every form: the logo (kept in proportion) and the company name.
$brand = fn (float $x, float $y, float $width, string $line) => [
    $put('logo', 'image', [$x, $y, 30, 13.4], ['asset' => 'default']),
    $say('company', [$x + 32, $y, $width - 32, 7], ['ta' => 'CDP CAPITAL (PVT) LTD', 'en' => 'CDP CAPITAL (PVT) LTD'], ['size' => 15, 'bold' => true, 'align' => 'left']),
    $say('company_line', [$x + 32, $y + 7.2, $width - 32, 6], ['ta' => $line, 'en' => $line], ['size' => 8, 'bold' => true]),
];
$tableColumn = fn (array $header, ?string $source, float $width, string $align = 'left') => ['header' => $header, 'width' => $width, 'align' => $align] + ($source ? ['source' => $source] : ['write_in' => true]);

return [
    // Reproduces the paper form CDP.pdf, element by element, at the same place on the same A4 page (millimetres).
    'loan_application' => ['Loan application', true, (function () use ($app, $words, $same, $stamp) {
        $el = fn (string $id, string $type, array $at, array $extra = []) => ['id' => $id, 'type' => $type] + array_combine(['x', 'y', 'w', 'h'], $at) + $extra;
        $text = fn (string $id, array $at, array $text, array $extra = []) => $el($id, 'text', $at, ['text' => $text, 'padding' => 0] + $extra);
        $rule = fn (string $id, float $y) => $el($id, 'line', [18.3, $y, 183.1, 0], ['border_width' => 0.2]);
        $across = fn (string $id, float $x, float $y1, float $y2) => $el($id, 'line', [$x, $y1, 0, $y2 - $y1], ['border_width' => 0.2]);
        $label = fn (array $words) => ['text' => $words, 'align' => 'right'];
        $field = fn (string $source) => ['source' => $source];
        $colon = ['text' => $same(':'), 'align' => 'center'];
        $promise = fn (string $locale) => __('application.promise', ['amount' => '{loan.amount}', 'words' => '{loan.amount_words}'], $locale);

        return [
            'version' => 2, 'locale' => 'ta',
            'page' => ['size' => 'A4', 'orientation' => 'P', 'margins' => ['top' => 20, 'right' => 9, 'bottom' => 34, 'left' => 18]],
            'style' => ['base_size' => 11, 'line_height' => 1.3, 'border_width' => 0.2, 'border_color' => 'black'],
            'elements' => [
                ...$stamp(187.4, 4.5, 14),
                $el('frame', 'rect', [18.3, 20.3, 183.1, 242.5], ['border_width' => 0.2]),
                $rule('rule_title', 45.6), $rule('rule_fields', 60.0), $rule('rule_loan', 124.1), $rule('rule_amounts', 137.5),
                $rule('rule_promise', 150.2), $rule('rule_text', 172.7), $rule('rule_witness', 223.0), $rule('rule_bottom', 238.8),
                $el('logo', 'image', [22.2, 21.7, 40.4, 18], ['asset' => 'default']),
                $text('company', [63.5, 22.0, 136.5, 11.2], $same('CDP CAPITAL (PVT) LTD'), ['size' => 24, 'bold' => true, 'align' => 'center']),
                $text('company_line', [63.5, 33.3, 136.5, 12.1], $same("FINANCIAL SOLUTIONS\n(LOAN, LEASING, PAWNING)"), ['size' => 12, 'bold' => true, 'align' => 'center', 'line_height' => 1.3]),
                $text('title', [87.0, 47.8, 44.4, 9.5], $app('title'), ['size' => 11, 'bold' => true, 'align' => 'center', 'valign' => 'middle', 'border' => true, 'border_width' => 0.35]),

                // Only the labels and colons are ruled; the values stand free of lines (as on the paper form), left of the photo boxes.
                $el('member_table', 'table', [18.3, 60.0, 52.4, 44.8], [
                    'rows' => 6, 'row_heights' => [6.4, 12.7, 6.4, 6.5, 6.4, 6.4], 'borders' => 'all',
                    'columns' => [['width' => 46.4], ['width' => 6.0]],
                    'cells' => [
                        '0:0' => $label($app('member_name')), '0:1' => $colon,
                        '1:0' => $label($app('husband_name')), '1:1' => $colon,
                        '2:0' => $label($app('address')), '2:1' => $colon,
                        '3:0' => $label($app('district')), '3:1' => $colon,
                        '4:0' => $label($app('mobile1')), '4:1' => $colon,
                        '5:0' => $label($app('mobile2')), '5:1' => $colon,
                    ],
                ]),
                $el('member_name_value', 'field', [71.7, 60.0, 64, 6.4], ['source' => 'member.name', 'valign' => 'middle', 'padding' => 0.5]),
                $el('husband_name_value', 'field', [71.7, 66.4, 64, 12.7], ['source' => 'member.husband_name', 'valign' => 'middle', 'padding' => 0.5]),
                $el('address_value', 'field', [71.7, 79.1, 64, 6.4], ['source' => 'member.address', 'valign' => 'middle', 'padding' => 0.5]),
                $el('district_value', 'field', [71.7, 85.5, 64, 6.5], ['source' => 'member.district', 'valign' => 'middle', 'padding' => 0.5]),
                $el('mobile1_value', 'field', [71.7, 92.0, 64, 6.4], ['source' => 'member.mobile1', 'valign' => 'middle', 'padding' => 0.5]),
                $el('mobile2_value', 'field', [71.7, 98.4, 64, 6.4], ['source' => 'member.mobile2', 'valign' => 'middle', 'padding' => 0.5]),
                $el('member_photo', 'photo', [137.8, 61.6, 28.6, 31.8], ['source' => 'member_photo', 'border_width' => 0.35]),
                $el('nominee_photo', 'photo', [169.5, 61.6, 28.6, 31.8], ['source' => 'nominee_photo', 'border_width' => 0.35]),
                $el('group_table', 'table', [18.3, 104.8, 183.1, 19.3], [
                    'rows' => 3, 'row_heights' => [6.5, 6.4, 6.4], 'borders' => 'all',
                    'columns' => [['width' => 46.4], ['width' => 6.0], ['width' => 38.4], ['width' => 47.6], ['width' => 6.3], ['width' => 38.4]],
                    'cells' => [
                        '0:0' => $label($app('branch')), '0:1' => $colon, '0:2' => $field('branch.name'),
                        '0:3' => $label($app('joined_on')), '0:4' => $colon, '0:5' => $field('member.joined_on'),
                        '1:0' => $label($app('centre_no')), '1:1' => $colon, '1:2' => $field('centre.code'),
                        '1:3' => $label($app('loan_date')), '1:4' => $colon, '1:5' => $field('loan.date'),
                        '2:0' => $label($app('group_no')), '2:1' => $colon, '2:2' => $field('group.code'),
                        '2:3' => $label($app('end_date')), '2:4' => $colon, '2:5' => $field('loan.end_date'),
                    ],
                ]),

                $text('details', [18.3, 125.5, 183.1, 8], $app('details'), ['size' => 14.5, 'bold' => true, 'align' => 'center']),
                $el('amount_value', 'field', [20.3, 138.4, 62, 5.2], ['source' => 'loan.amount', 'padding' => 0]),
                $el('purpose_value', 'field', [84, 138.4, 54, 5.2], ['source' => 'loan.purpose', 'align' => 'center', 'padding' => 0]),
                $el('term_value', 'field', [141, 138.4, 56.7, 5.2], ['source' => 'loan.term', 'align' => 'right', 'padding' => 0]),
                $text('amount_label', [20.3, 143.9, 62, 5.5], $app('amount')),
                $text('purpose_label', [81, 143.9, 60, 5.5], $app('purpose'), ['align' => 'center']),
                $text('term_label', [140, 143.9, 57.7, 5.5], $app('term'), ['align' => 'right']),

                $text('note_title', [18.3, 152.3, 183.1, 8], $app('note_title'), ['size' => 14.5, 'bold' => true, 'align' => 'center']),
                $text('note_date', [20.3, 160.2, 90, 5.5], $words(__('application.date', [], 'ta').' : {loan.date}', __('application.date', [], 'en').' : {loan.date}')),
                $text('note_name', [20.3, 166.1, 120, 5.5], $words(__('application.i', [], 'ta').' {member.name}', __('application.i', [], 'en').' {member.name}')),
                $text('promise', [20.3, 173.0, 179, 32.5], $words($promise('ta'), $promise('en')), ['align' => 'justify', 'size' => 10.5, 'line_height' => 1.65]),

                $el('sign_member', 'signature', [20.3, 206, 60, 15.6], ['label' => $app('sign_member'), 'align' => 'left', 'padding' => 0]),
                $el('sign_husband', 'signature', [82, 206, 60, 15.6], ['label' => $app('sign_husband'), 'align' => 'center', 'padding' => 0]),
                $el('sign_leader', 'signature', [137, 206, 60.7, 15.6], ['label' => $app('sign_leader'), 'source' => 'centre.leader_name', 'align' => 'right', 'padding' => 0]),

                $text('witness_1', [74.1, 230.9, 70, 5.5], $words('சாட்சி : 1  {witness.1}', 'Witness : 1  {witness.1}')),
                $text('witness_2', [150, 223.2, 47.7, 5.5], $words('சாட்சி : 2  {witness.2}', 'Witness : 2  {witness.2}'), ['align' => 'right']),

                $across('column_1', 64.7, 238.8, 262.6), $across('column_2', 103.2, 238.8, 262.6), $across('column_3', 150.8, 238.8, 262.6),
                $text('place_date', [20.3, 247.0, 43, 15.4], $words(__('application.place', [], 'ta')." : {loan.place}\n".__('application.date', [], 'ta'), __('application.place', [], 'en')." : {loan.place}\n".__('application.date', [], 'en')), ['valign' => 'bottom', 'line_height' => 1.45]),
                $el('approver_1', 'signature', [64.9, 239.0, 38.2, 23.5], ['label' => $same('Approver - 1'), 'source' => 'loan.approver_1_name', 'size' => 11, 'bold' => true, 'padding' => 0.5]),
                $el('approver_2', 'signature', [103.4, 239.0, 47.2, 23.5], ['label' => $same('Approver - 2'), 'source' => 'loan.approver_2_name', 'size' => 11, 'bold' => true, 'padding' => 0.5]),
                $el('disbursed', 'signature', [151.0, 239.0, 50.2, 23.5], ['label' => $same('Disbursed by'), 'source' => 'loan.disburser_name', 'size' => 11, 'bold' => true, 'padding' => 0.5]),
            ],
        ];
    })()],

    'repayment_schedule' => ['Repayment schedule', false, $placed([
        ...$stamp(280, 6, 11),
        $say('title', [17.1, 11, 263.8, 8], $words('கடன் திருப்பிச் செலுத்தும் அட்டவணை', 'LOAN REPAYMENT SCHEDULE'), ['size' => 17, 'bold' => true, 'align' => 'center']),
        $say('amount', [17.1, 20.2, 263.8, 6], $words('கடன் தொகை : {loan.amount}', 'Loan Amount : {loan.amount}'), ['size' => 11, 'bold' => true, 'align' => 'center']),
        $say('member', [17.1, 20.2, 90, 5], $words('{member.name}', '{member.name}'), ['size' => 8]),
        $say('loan_no', [191, 20.2, 90, 5], $words('கடன் எண் : {loan.no}', 'Loan no. : {loan.no}'), ['size' => 8, 'align' => 'right']),
        ...array_map(fn (array $at) => $put($at[0], 'table', [$at[1], 27.5, 132.1, 149.1], [
            'rows' => 'schedule', 'row_height' => 7.1, 'from_row' => $at[2], 'borders' => 'all', 'header_fill' => 'light', 'size' => 7.5, 'valign' => 'middle',
            'columns' => [
                $tableColumn($words('எண்', 'No.'), 'schedule.installment_no', 9, 'center'),
                $tableColumn($words('தேதி', 'Date'), 'schedule.due_date', 19.1, 'center'),
                $tableColumn($words('ஆரம்பம்', 'Opening'), 'schedule.opening_principal', 17, 'right'),
                $tableColumn($words('முதல்', 'Principal'), 'schedule.principal_due', 15, 'right'),
                $tableColumn($words('வட்டி', 'Interest'), 'schedule.interest_due', 14, 'right'),
                $tableColumn($words('தவணை', 'Instalment'), 'schedule.instalment', 16, 'right'),
                $tableColumn($words('நிலுவை', 'Closing'), 'schedule.closing_principal', 17, 'right'),
                $tableColumn($words('%', 'Slab'), 'schedule.rate_slab', 11, 'center'),
                $tableColumn($words('ஒப்பம்', 'Sign'), null, 14, 'center'),
            ],
        ]), [['schedule_left', 17.1, 1], ['schedule_right', 149.2, 21]]),
        $say('totals', [17.1, 179, 263.8, 6], $words(
            'திருப்பிச் செலுத்த வேண்டிய மொத்தம் : ₹ {loan.total_payable}     உறுப்பினருக்கு மொத்தச் செலவு : ₹ {loan.total_cost}',
            'Total to repay : ₹ {loan.total_payable}     Total cost to member : ₹ {loan.total_cost}',
        ), ['size' => 10, 'bold' => true, 'align' => 'center']),
    ], ['size' => 'A4', 'orientation' => 'L', 'margins' => ['top' => 10, 'right' => 10, 'bottom' => 10, 'left' => 10]])],

    'member_passbook' => ['Member passbook', false, $placed([
        $put('frame', 'rect', [4, 4, 97, 140], ['border_width' => 0.3]),
        $put('logo', 'image', [7, 6.5, 24, 10.8], ['asset' => 'default']),
        $say('company', [33, 7, 66, 5.5], $same('CDP CAPITAL (PVT) LTD'), ['size' => 11, 'bold' => true]),
        $say('company_line', [33, 12.8, 66, 4], $same('FINANCIAL SOLUTIONS'), ['size' => 6.5, 'bold' => true]),
        $put('title', 'rect', [7, 20, 91, 7], ['border_width' => 0.25, 'fill' => 'light']),
        $say('title_text', [7, 20, 91, 7], $words('உறுப்பினர் கடன் பாஸ்புக்', 'MEMBER PASSBOOK'), ['size' => 9.5, 'bold' => true, 'align' => 'center', 'valign' => 'middle']),
        $put('details', 'table', [7, 29, 91, 25.5], [
            'rows' => 5, 'row_heights' => [5.1, 5.1, 5.1, 5.1, 5.1], 'borders' => 'all', 'size' => 7.5,
            'columns' => [['width' => 30], ['width' => 61]],
            'cells' => [
                '0:0' => $cell($words('உறுப்பினர் பெயர்', 'Member name'), ['bold' => true]), '0:1' => ['source' => 'member.name'],
                '1:0' => $cell($words('உறுப்பினர் எண்', 'Member no.'), ['bold' => true]), '1:1' => ['source' => 'member.number'],
                '2:0' => $cell($words('கடன் எண்', 'Loan no.'), ['bold' => true]), '2:1' => ['source' => 'loan.no'],
                '3:0' => $cell($words('கடன் தொகை', 'Loan amount'), ['bold' => true]), '3:1' => ['source' => 'loan.amount'],
                '4:0' => $cell($words('மையம் / குழு', 'Centre / Group'), ['bold' => true]), '4:1' => $cell($same('{centre.code} / {group.code}')),
            ],
        ]),
        $put('schedule', 'table', [7, 57, 91, 75.4], [
            'rows' => 'schedule', 'row_height' => 5.8, 'borders' => 'all', 'header_fill' => 'light', 'size' => 7, 'valign' => 'middle',
            'columns' => [
                $tableColumn($words('எண்', 'No.'), 'schedule.installment_no', 9, 'center'),
                $tableColumn($words('தேதி', 'Due date'), 'schedule.due_date', 21, 'center'),
                $tableColumn($words('தவணை (₹)', 'Instalment (₹)'), 'schedule.total_due', 21, 'center'),
                $tableColumn($words('கையொப்பம்', 'Signature'), null, 40, 'center'),
            ],
        ]),
        $put('qr', 'qr', [7, 134, 8, 8]),
        $say('document_no', [17, 136, 40, 3.5], $same('{document.no}'), ['size' => 6, 'color' => 'grey']),
        $say('page', [60, 136, 37, 3.5], $words('பக்கம் {page.number} / {page.total}', 'Page {page.number} / {page.total}'), ['size' => 6, 'align' => 'right', 'color' => 'grey']),
    ], ['size' => 'A6', 'orientation' => 'P', 'margins' => ['top' => 4, 'right' => 4, 'bottom' => 4, 'left' => 4]], ['base_size' => 8])],

    'collection_sheet' => ['Collection sheet', false, $placed([
        ...$brand(14, 10, 150, 'FINANCIAL SOLUTIONS (LOAN, LEASING, PAWNING)'),
        ...$stamp(184, 8, 12),
        $say('title', [14, 26, 182, 7], $words('வாராந்திர வசூல் தாள்', 'WEEKLY COLLECTION SHEET'), ['size' => 14, 'bold' => true, 'align' => 'center']),
        $put('info', 'table', [14, 35, 182, 14], [
            'rows' => 2, 'row_heights' => [7, 7], 'borders' => 'all', 'size' => 9,
            'columns' => [['width' => 28], ['width' => 63], ['width' => 28], ['width' => 63]],
            'cells' => [
                '0:0' => $cell($words('மையம்', 'Centre'), ['bold' => true]), '0:1' => ['source' => 'centre.name'],
                '0:2' => $cell($words('தாள் எண்', 'Sheet no.'), ['bold' => true]), '0:3' => ['source' => 'sheet.no'],
                '1:0' => $cell($words('வசூல் தேதி', 'Date'), ['bold' => true]), '1:1' => ['source' => 'sheet.date'],
                '1:2' => $cell($words('எதிர்பார்ப்பு', 'Expected'), ['bold' => true]), '1:3' => ['source' => 'sheet.expected'],
            ],
        ]),
        $put('lines', 'table', [14, 52, 182, 203], [
            'rows' => 'collection_lines', 'row_height' => 7, 'borders' => 'all', 'header_fill' => 'light', 'size' => 8.5, 'valign' => 'middle',
            'columns' => [
                $tableColumn($words('குழு', 'Group'), 'collection_lines.group', 22, 'center'),
                $tableColumn($words('உறுப்பினர் பெயர்', 'Member'), 'collection_lines.member_name', 50),
                $tableColumn($words('தவணை', 'Inst.'), 'collection_lines.installment_no', 14, 'center'),
                $tableColumn($words('தொகை', 'Expected'), 'collection_lines.expected', 24, 'right'),
                $tableColumn($words('பெற்றது', 'Received'), null, 30),
                $tableColumn($words('கையொப்பம்', 'Signature'), null, 42),
            ],
        ]),
        $put('sign_collector', 'signature', [14, 262, 85, 18], ['label' => $words('வசூலித்தவர்', 'Collected by'), 'align' => 'left', 'padding' => 0]),
        $put('sign_leader', 'signature', [111, 262, 85, 18], ['label' => $words('மையத்தலைவி கையொப்பம்', 'Centre leader signature'), 'source' => 'centre.leader_name', 'align' => 'right', 'padding' => 0]),
        $say('page', [14, 284, 182, 4], $words('பக்கம் {page.number} / {page.total}', 'Page {page.number} / {page.total}'), ['size' => 7, 'align' => 'center', 'color' => 'grey']),
    ], [], ['base_size' => 9])],

    'member_registration' => ['Member registration', false, $placed([
        ...$brand(18.3, 10, 160, 'FINANCIAL SOLUTIONS (LOAN, LEASING, PAWNING)'),
        ...$stamp(187.4, 8, 14),
        $put('title', 'rect', [67, 27, 76, 9], ['border_width' => 0.35]),
        $say('title_text', [67, 27, 76, 9], $words('உறுப்பினர் பதிவுப் படிவம்', 'MEMBER REGISTRATION FORM'), ['size' => 11, 'bold' => true, 'align' => 'center', 'valign' => 'middle']),
        $put('member', 'table', [18.3, 42, 118, 64], [
            'rows' => 8, 'row_heights' => [7, 7, 11, 7, 11, 7, 7, 7], 'borders' => 'all', 'size' => 10,
            'columns' => [['width' => 40], ['width' => 78]],
            'cells' => [
                '0:0' => $cell($words('உறுப்பினர் எண்', 'Member number'), ['align' => 'right']), '0:1' => ['source' => 'member.number'],
                '1:0' => $cell($app('member_name'), ['align' => 'right']), '1:1' => ['source' => 'member.name'],
                '2:0' => $cell($app('husband_name'), ['align' => 'right']), '2:1' => ['source' => 'member.husband_name'],
                '3:0' => $cell($words('பிறந்த தேதி', 'Date of birth'), ['align' => 'right']), '3:1' => ['source' => 'member.date_of_birth'],
                '4:0' => $cell($app('address'), ['align' => 'right']), '4:1' => ['source' => 'member.address'],
                '5:0' => $cell($app('district'), ['align' => 'right']), '5:1' => ['source' => 'member.district'],
                '6:0' => $cell($app('mobile1'), ['align' => 'right']), '6:1' => ['source' => 'member.mobile1'],
                '7:0' => $cell($app('mobile2'), ['align' => 'right']), '7:1' => ['source' => 'member.mobile2'],
            ],
        ]),
        $put('member_photo', 'photo', [140.5, 42, 28.6, 31.8], ['source' => 'member_photo', 'border_width' => 0.35]),
        $put('nominee_photo', 'photo', [172.8, 42, 28.6, 31.8], ['source' => 'nominee_photo', 'border_width' => 0.35]),
        $put('identity', 'table', [18.3, 108, 183.1, 38], [
            'rows' => 5, 'row_heights' => [7.6, 7.6, 7.6, 7.6, 7.6], 'borders' => 'all', 'size' => 10,
            'columns' => [['width' => 36], ['width' => 55.55], ['width' => 36], ['width' => 55.55]],
            'cells' => [
                '0:0' => $cell($words('ஆதார்', 'Aadhaar'), ['align' => 'right']), '0:1' => ['source' => 'member.aadhaar_masked'],
                '0:2' => $cell($words('PAN', 'PAN'), ['align' => 'right']), '0:3' => ['source' => 'member.pan_masked'],
                '1:0' => $cell($words('வங்கி', 'Bank'), ['align' => 'right']), '1:1' => ['source' => 'member.bank_name'],
                '1:2' => $cell($words('கணக்கு எண்', 'Account'), ['align' => 'right']), '1:3' => ['source' => 'member.bank_account_masked'],
                '2:0' => $cell($words('நியமனதாரர்', 'Nominee'), ['align' => 'right']), '2:1' => ['source' => 'nominee.name'],
                '2:2' => $cell($words('உறவு', 'Relationship'), ['align' => 'right']), '2:3' => ['source' => 'nominee.relationship'],
                '3:0' => $cell($app('branch'), ['align' => 'right']), '3:1' => ['source' => 'branch.name'],
                '3:2' => $cell($app('centre_no'), ['align' => 'right']), '3:3' => ['source' => 'centre.code'],
                '4:0' => $cell($app('group_no'), ['align' => 'right']), '4:1' => ['source' => 'group.code'],
                '4:2' => $cell($app('joined_on'), ['align' => 'right']), '4:3' => ['source' => 'member.joined_on'],
            ],
        ]),
        $put('sign_member', 'signature', [18.3, 235, 56, 24], ['label' => $app('sign_member'), 'align' => 'left', 'padding' => 0]),
        $put('sign_husband', 'signature', [77, 235, 56, 24], ['label' => $app('sign_husband'), 'align' => 'center', 'padding' => 0]),
        $put('sign_leader', 'signature', [136, 235, 65.4, 24], ['label' => $app('sign_leader'), 'source' => 'centre.leader_name', 'align' => 'right', 'padding' => 0]),
    ])],
];
