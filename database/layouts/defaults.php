<?php

// The first published layouts. After the first migration they are edited through the API, not here.

$both = fn (string $key, array $with = []) => ['en' => __($key, $with, 'en'), 'ta' => __($key, $with, 'ta')];
$app = fn (string $key) => $both("application.{$key}");
$doc = fn (string $key) => $both("documents.{$key}");
$same = fn (string $text) => ['en' => $text, 'ta' => $text];
$field = fn (array $label, string $source, array $extra = []) => ['label' => $label, 'source' => $source, 'width' => 1, 'visible' => true] + $extra;

$layout = fn (array $blocks, array $style = []) => [
    'schema' => 1,
    'page' => ['size' => 'A4', 'orientation' => 'P', 'margins' => ['top' => 24, 'right' => 12, 'bottom' => 16, 'left' => 12]],
    'style' => $style + [
        'base_font_size' => 9.5, 'heading_font_size' => 11.5, 'table_font_size' => 8, 'line_height' => 1.3, 'latin_font' => 'notosans',
        'section_padding' => 1.2, 'border_width' => 0.25, 'border_style' => 'solid', 'label_width' => 36, 'photo_width' => 30, 'photo_height' => 37,
    ],
    'logo' => ['path' => null, 'width' => 38, 'align' => 'left', 'reserved_height' => 0],
    'blocks' => $blocks,
];

$promise = fn (string $locale) => implode("\n\n", [
    __('application.date', [], $locale).' : {loan.date}',
    __('application.i', [], $locale).' {member.name}',
    __('application.promise', ['amount' => '{loan.amount}', 'words' => '{loan.amount_words}'], $locale),
    '{template.note}',
]);

$column = fn (string $key, array $label, float $width, string $align = 'left') => compact('key', 'label', 'width', 'align');

return [
    'loan_application' => $layout([
        ['type' => 'header', 'logo' => true, 'title' => $same('CDP CAPITAL (PVT) LTD'), 'subtitle' => $same("FINANCIAL SOLUTIONS\n(LOAN, LEASING, PAWNING)")],
        ['type' => 'field_grid', 'title' => $same('{template.title}'), 'columns' => 1, 'photos' => ['member', 'nominee'], 'fields' => [
            $field($app('member_name'), 'member.name'), $field($app('husband_name'), 'member.husband_name'), $field($app('address'), 'member.address'),
            $field($app('district'), 'member.district'), $field($app('mobile1'), 'member.mobile1'), $field($app('mobile2'), 'member.mobile2'),
        ]],
        ['type' => 'field_grid', 'columns' => 2, 'fields' => [
            $field($app('branch'), 'branch.name'), $field($app('joined_on'), 'member.joined_on'),
            $field($app('centre_no'), 'centre.code'), $field($app('loan_date'), 'loan.date'),
            $field($app('group_no'), 'group.code'), $field($app('end_date'), 'loan.end_date'),
        ]],
        ['type' => 'field_grid', 'title' => $app('details'), 'columns' => 3, 'stacked' => true, 'fields' => [
            $field($app('amount'), 'loan.amount'), $field($app('purpose'), 'loan.purpose'), $field($app('term'), 'loan.term'),
        ]],
        ['type' => 'field_grid', 'columns' => 1, 'fields' => [$field($app('documentation_fee'), 'loan.documentation_fee', ['hide_if_empty' => true])]],
        ['type' => 'text', 'title' => $app('note_title'), 'text' => ['en' => $promise('en'), 'ta' => $promise('ta')]],
        ['type' => 'signature_row', 'height' => 20, 'signers' => [
            ['label' => $app('sign_member')], ['label' => $app('sign_husband')], ['label' => $app('sign_leader'), 'source' => 'centre.leader_name'],
        ]],
        ['type' => 'signature_row', 'height' => 14, 'signers' => [
            ['label' => ['en' => __('application.witness', [], 'en').' : 1', 'ta' => __('application.witness', [], 'ta').' : 1'], 'source' => 'witness.1', 'inline' => true],
            ['label' => ['en' => __('application.witness', [], 'en').' : 2', 'ta' => __('application.witness', [], 'ta').' : 2'], 'source' => 'witness.2', 'inline' => true],
        ]],
        ['type' => 'approver_row', 'height' => 22, 'lead' => [['label' => $app('place'), 'source' => 'loan.place'], ['label' => $app('date')]]],
    ]),

    'repayment_schedule' => $layout([
        ['type' => 'header', 'logo' => false, 'title' => $doc('company_name'), 'subtitle' => $doc('repayment_schedule_title')],
        ['type' => 'field_grid', 'columns' => 2, 'fields' => [
            $field($doc('loan_no'), 'loan.no'), $field($doc('member_name'), 'member.name'),
            $field($doc('principal'), 'loan.principal'), $field($doc('total_payable'), 'loan.total_payable'),
        ]],
        ['type' => 'table', 'source' => 'schedule', 'split' => 2, 'rows_per_column' => 20, 'max_rows_per_column' => 28, 'fit_one_page' => true, 'headers' => [
            $column('installment_no', $doc('installment_no'), 9), $column('due_date', $doc('due_date'), 22),
            $column('principal_due', $doc('principal_due'), 18, 'right'), $column('interest_due', $doc('interest_due'), 18, 'right'),
            $column('total_due', $doc('total_due'), 20, 'right'),
        ]],
        ['type' => 'text', 'text' => $same('{template.note}')],
        ['type' => 'signature_row', 'height' => 24, 'signers' => [
            ['label' => $doc('member_signature'), 'source' => 'member.name'], ['label' => $doc('branch_manager_signature')],
        ]],
    ], ['label_width' => 40]),

    'collection_sheet' => $layout([
        ['type' => 'header', 'logo' => false, 'title' => ['en' => 'Weekly collection sheet', 'ta' => 'வாராந்திர வசூல் தாள்']],
        ['type' => 'field_grid', 'columns' => 3, 'fields' => [
            $field($doc('centre'), 'sheet.centre'), $field(['en' => 'Date', 'ta' => 'தேதி'], 'sheet.date'),
            $field(['en' => 'Expected', 'ta' => 'எதிர்பார்ப்பு'], 'sheet.expected'),
        ]],
        ['type' => 'table', 'source' => 'collection_lines', 'split' => 1, 'headers' => [
            $column('group', $doc('group'), 18), $column('member_code', $doc('member_code'), 22), $column('member_name', $doc('member_name'), 50),
            $column('expected', ['en' => 'Expected', 'ta' => 'தொகை'], 20, 'right'), $column('received', ['en' => 'Received', 'ta' => 'பெற்றது'], 30),
            $column('signature', ['en' => 'Signature', 'ta' => 'கையொப்பம்'], 40),
        ]],
        ['type' => 'signature_row', 'height' => 18, 'signers' => [
            ['label' => ['en' => 'Collected by', 'ta' => 'வசூலித்தவர்']], ['label' => $doc('centre_leader_signature'), 'source' => 'centre.leader_name'],
        ]],
    ], ['base_font_size' => 9, 'table_font_size' => 8.5, 'section_padding' => 2, 'label_width' => 40]),
];
