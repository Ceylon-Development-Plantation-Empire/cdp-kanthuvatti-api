<?php

// Every label the form designer shows or prints. Fields are listed by the key FieldRegistry gives them.

return [
    'fields' => [
        'member' => ['name' => 'உறுப்பினர் பெயர்', 'number' => 'உறுப்பினர் எண்', 'husband_name' => 'கணவர் பெயர்', 'address' => 'முகவரி', 'district' => 'மாவட்டம்', 'mobile1' => 'கைப்பேசி 1', 'mobile2' => 'கைப்பேசி 2', 'joined_on' => 'குழுவில் சேர்ந்த நாள்', 'date_of_birth' => 'பிறந்த தேதி', 'occupation' => 'தொழில்', 'marital_status' => 'திருமண நிலை', 'gender' => 'பாலினம்', 'aadhaar_masked' => 'ஆதார் (மறைக்கப்பட்டது)', 'pan_masked' => 'PAN (மறைக்கப்பட்டது)', 'bank_name' => 'வங்கி', 'bank_account_masked' => 'வங்கிக் கணக்கு (மறைக்கப்பட்டது)'],
        'nominee' => ['name' => 'நியமனதாரர் பெயர்', 'relationship' => 'உறவு', 'mobile' => 'நியமனதாரர் கைப்பேசி', 'address' => 'நியமனதாரர் முகவரி'],
        'group' => ['code' => 'குழு எண்', 'name' => 'குழுவின் பெயர்'],
        'centre' => ['code' => 'மைய எண்', 'name' => 'மையத்தின் பெயர்', 'leader_name' => 'மையத்தலைவி பெயர்'],
        'branch' => ['name' => 'கிளையின் பெயர்'],
        'loan' => ['no' => 'கடன் எண்', 'date' => 'கடன் பெற்ற தேதி', 'end_date' => 'கடன் முடியும் தேதி', 'amount' => 'கடன் தொகை', 'amount_words' => 'தொகை எழுத்தில்', 'term' => 'தவணைக் காலம்', 'purpose' => 'கடன் கோரும் காரியம்', 'place' => 'இடம்', 'interest_rate' => 'வட்டி விகிதம்', 'total_interest' => 'மொத்த வட்டி', 'total_payable' => 'செலுத்த வேண்டிய மொத்தம்', 'fee' => 'ஆவணக் கட்டணம்', 'net_disbursement' => 'கையில் பெறும் தொகை', 'gst' => 'ஜிஎஸ்டி', 'gst_rate' => 'ஜிஎஸ்டி விகிதம்', 'total_charges' => 'மொத்தக் கட்டணம் (கட்டணம் + ஜிஎஸ்டி)', 'total_cost' => 'உறுப்பினருக்கு மொத்தச் செலவு', 'schedule_principal' => 'அட்டவணையில் உள்ள அசல்', 'schedule_interest' => 'அட்டவணையில் உள்ள வட்டி', 'schedule_total' => 'அட்டவணை மொத்தம்', 'stage_summary' => 'கட்டங்கள் (தவணைகள், அசல் + வட்டி)', 'reviewer_name' => 'சரிபார்த்தவர்', 'disburser_name' => 'வழங்கியவர்'],
        'plan' => ['name' => 'திட்டம்', 'code' => 'திட்டக் குறியீடு'],
        'witness' => ['1' => 'சாட்சி 1', '2' => 'சாட்சி 2'],
        'date' => ['today' => 'இன்றைய தேதி'],
        'document' => ['no' => 'ஆவண எண்'],
        'printed' => ['at' => 'அச்சிட்ட நேரம்'],
        'page' => ['number' => 'பக்கம்', 'total' => 'மொத்தப் பக்கங்கள்'],
        'sheet' => ['no' => 'தாள் எண்', 'date' => 'வசூல் தேதி', 'expected' => 'எதிர்பார்க்கும் தொகை'],
    ],
    'elements' => ['text' => 'உரை', 'field' => 'தரவுப் புலம்', 'table' => 'அட்டவணை', 'photo' => 'படப் பெட்டி', 'signature' => 'கையொப்பப் பெட்டி', 'rect' => 'பெட்டி', 'line' => 'கோடு', 'image' => 'சின்னம்', 'qr' => 'QR குறியீடு'],
    'rows' => ['schedule' => 'திருப்பிச் செலுத்தும் அட்டவணை', 'collection_lines' => 'வசூல் வரிகள்'],
    'columns' => [
        'schedule' => ['stage' => 'கட்டம்', 'cumulative_repaid' => 'இதுவரை செலுத்தியது', 'opening_principal' => 'ஆரம்ப முதல்', 'instalment' => 'தவணைத் தொகை', 'closing_principal' => 'நிலுவை முதல்', 'rate_slab' => 'வட்டி அடுக்கு', 'installment_no' => 'எண்', 'due_date' => 'செலுத்தும் நாள்', 'principal_due' => 'அசல்', 'interest_due' => 'வட்டி', 'fee_due' => 'கட்டணம்', 'total_due' => 'மொத்தம்'],
        'collection_lines' => ['group' => 'குழு', 'member_no' => 'உறுப்பினர் எண்', 'member_name' => 'உறுப்பினர் பெயர்', 'loan_no' => 'கடன் எண்', 'installment_no' => 'தவணை', 'expected' => 'தொகை'],
    ],
    'photos' => ['member_photo' => 'உறுப்பினர்', 'nominee_photo' => 'நியமனதாரர்'],
    'operators' => ['equals' => 'சமம்', 'not_equals' => 'சமமல்ல', 'is_empty' => 'காலியாக உள்ளது', 'is_not_empty' => 'காலியாக இல்லை'],
    'choices' => ['married' => 'திருமணமானவர்', 'unmarried' => 'திருமணமாகாதவர்', 'widowed' => 'விதவை', 'divorced' => 'விவாகரத்தானவர்', 'separated' => 'பிரிந்து வாழ்பவர்', 'female' => 'பெண்', 'male' => 'ஆண்', 'other' => 'மற்றவை', 'husband' => 'கணவர்', 'father' => 'தந்தை', 'mother' => 'தாய்', 'son' => 'மகன்', 'daughter' => 'மகள்', 'yes' => 'ஆம்', 'no' => 'இல்லை'],
    'defaults' => ['text' => 'புதிய உரை', 'signature' => 'கையொப்பம்'],
    'sample' => 'மாதிரி',
];
