<?php

// Every label the form designer shows or prints. Fields are listed by the key FieldRegistry gives them.

return [
    'fields' => [
        'member' => ['name' => 'Member name', 'number' => 'Member number', 'husband_name' => 'Husband name', 'address' => 'Address', 'district' => 'District', 'mobile1' => 'Mobile 1', 'mobile2' => 'Mobile 2', 'joined_on' => 'Joined group on', 'date_of_birth' => 'Date of birth', 'occupation' => 'Occupation', 'marital_status' => 'Marital status', 'gender' => 'Gender', 'aadhaar_masked' => 'Aadhaar (masked)', 'pan_masked' => 'PAN (masked)', 'bank_name' => 'Bank', 'bank_account_masked' => 'Bank account (masked)'],
        'nominee' => ['name' => 'Nominee name', 'relationship' => 'Relationship', 'mobile' => 'Nominee mobile', 'address' => 'Nominee address'],
        'group' => ['code' => 'Group number', 'name' => 'Group name'],
        'centre' => ['code' => 'Centre number', 'name' => 'Centre name', 'leader_name' => 'Centre leader'],
        'branch' => ['name' => 'Branch name'],
        'loan' => ['no' => 'Loan number', 'date' => 'Loan date', 'end_date' => 'Loan end date', 'amount' => 'Loan amount', 'amount_words' => 'Amount in words', 'term' => 'Term', 'purpose' => 'Purpose', 'place' => 'Place', 'interest_rate' => 'Interest rate', 'total_interest' => 'Total interest', 'total_payable' => 'Total to repay', 'fee' => 'Documentation fee', 'net_disbursement' => 'Net payout', 'gst' => 'GST', 'gst_rate' => 'GST rate', 'total_charges' => 'Total charges (fee + GST)', 'total_cost' => 'Total cost to member', 'schedule_principal' => 'Principal in the schedule', 'schedule_interest' => 'Interest in the schedule', 'schedule_total' => 'Schedule total', 'stage_summary' => 'Stages (instalments, principal + interest)', 'reviewer_name' => 'Reviewed by', 'disburser_name' => 'Disbursed by'],
        'plan' => ['name' => 'Plan', 'code' => 'Plan code'],
        'witness' => ['1' => 'Witness 1', '2' => 'Witness 2'],
        'date' => ['today' => 'Printing date'],
        'document' => ['no' => 'Document number'],
        'printed' => ['at' => 'Printed at'],
        'page' => ['number' => 'Page number', 'total' => 'Total pages'],
        'sheet' => ['no' => 'Sheet number', 'date' => 'Collection date', 'expected' => 'Expected total'],
    ],
    'elements' => ['text' => 'Text', 'field' => 'Field', 'table' => 'Table', 'photo' => 'Photo box', 'signature' => 'Signature box', 'rect' => 'Box', 'line' => 'Line', 'image' => 'Logo', 'qr' => 'QR code'],
    'rows' => ['schedule' => 'Repayment schedule', 'collection_lines' => 'Collection lines'],
    'columns' => [
        'schedule' => ['stage' => 'Stage', 'cumulative_repaid' => 'Repaid so far', 'opening_principal' => 'Opening principal', 'instalment' => 'Instalment', 'closing_principal' => 'Closing principal', 'rate_slab' => 'Rate slab', 'installment_no' => 'No.', 'due_date' => 'Due date', 'principal_due' => 'Principal', 'interest_due' => 'Interest', 'fee_due' => 'Fee', 'total_due' => 'Total'],
        'collection_lines' => ['group' => 'Group', 'member_no' => 'Member no.', 'member_name' => 'Member name', 'loan_no' => 'Loan no.', 'installment_no' => 'Instalment', 'expected' => 'Expected'],
    ],
    'photos' => ['member_photo' => 'Member', 'nominee_photo' => 'Nominee'],
    'operators' => ['equals' => 'equals', 'not_equals' => 'does not equal', 'is_empty' => 'is empty', 'is_not_empty' => 'is not empty'],
    'choices' => ['married' => 'Married', 'unmarried' => 'Unmarried', 'widowed' => 'Widowed', 'divorced' => 'Divorced', 'separated' => 'Separated', 'female' => 'Female', 'male' => 'Male', 'other' => 'Other', 'husband' => 'Husband', 'father' => 'Father', 'mother' => 'Mother', 'son' => 'Son', 'daughter' => 'Daughter', 'yes' => 'Yes', 'no' => 'No'],
    'defaults' => ['text' => 'New text', 'signature' => 'Signature'],
    'sample' => 'Sample',
];
