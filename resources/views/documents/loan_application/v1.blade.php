<style>
    body { font-family: notosanstamil, notosans; font-size: 9.5pt; color: #000; }
    table { width: 100%; border-collapse: collapse; }
    td { padding: 1.2mm 2mm; vertical-align: top; }
    .form { border: 0.3mm solid #000; }
    .cell { border: 0.25mm solid #000; }
    .label { text-align: right; width: 26%; }
    .colon { width: 4%; text-align: center; }
    .section { text-align: center; font-weight: bold; font-size: 11.5pt; padding: 2mm; border: 0.25mm solid #000; }
    .value { font-weight: bold; }
    .photo { width: 30mm; height: 37mm; border: 0.3mm solid #000; text-align: center; vertical-align: middle; font-size: 7.5pt; }
    .sign { height: 22mm; vertical-align: bottom; text-align: center; }
</style>
@php
    $form = ($form ?? []) + [
        'husband_name' => '', 'district' => '', 'mobile2' => '', 'joined_on' => '', 'centre_no' => '', 'loan_date' => '',
        'end_date' => '', 'amount' => $loan['principal_formatted'] ?? '', 'amount_words' => '', 'term' => $loan['tenure_periods'] ?? '',
        'witnesses' => [], 'place' => '',
    ];
@endphp

<table class="form">
    <tr>
        <td class="cell" style="width: 24%; text-align: center;">
            @if(is_file(resource_path('images/cdp-logo.png')))
                <img src="{{ resource_path('images/cdp-logo.png') }}" style="width: 38mm;">
            @endif
        </td>
        <td class="cell" style="text-align: center;">
            <div style="font-size: 20pt; font-weight: bold;">CDP CAPITAL (PVT) LTD</div>
            <div style="font-size: 11pt; font-weight: bold;">FINANCIAL SOLUTIONS</div>
            <div style="font-size: 11pt; font-weight: bold;">(LOAN, LEASING, PAWNING)</div>
        </td>
    </tr>
</table>

<div class="section">{{ ($heading ?? null) ?: 'கடன் விண்ணப்பம்' }}</div>

<table class="form">
    <tr>
        <td class="cell label">உறுப்பினர் பெயர்</td><td class="cell colon">:</td>
        <td class="value" style="width: 34%;">{{ $member['full_name_ta'] }}</td>
        <td rowspan="6" style="width: 36%; text-align: right;">
            <table><tr>
                <td class="photo">@if(!empty($member['photo_path']))<img src="{{ $member['photo_path'] }}" style="width: 28mm; height: 35mm;">@else உறுப்பினர் @endif</td>
                <td style="width: 3mm;"></td>
                <td class="photo">@if(!empty($member['nominee_photo_path']))<img src="{{ $member['nominee_photo_path'] }}" style="width: 28mm; height: 35mm;">@else கணவர் @endif</td>
            </tr></table>
        </td>
    </tr>
    <tr><td class="cell label">உறுப்பினர் கணவர் பெயர்</td><td class="cell colon">:</td><td class="value">{{ $form['husband_name'] }}</td></tr>
    <tr><td class="cell label">உறுப்பினர் முகவரி</td><td class="cell colon">:</td><td class="value">{{ $member['address'] }}</td></tr>
    <tr><td class="cell label">மாவட்டம்</td><td class="cell colon">:</td><td class="value">{{ $form['district'] }}</td></tr>
    <tr><td class="cell label">கைப்பேசி 1</td><td class="cell colon">:</td><td class="value">{{ $member['phone_primary'] }}</td></tr>
    <tr><td class="cell label">கைப்பேசி 2</td><td class="cell colon">:</td><td class="value">{{ $form['mobile2'] }}</td></tr>
</table>

<table class="form">
    <tr>
        <td class="cell label">கிளையின் பெயர்</td><td class="cell colon">:</td><td class="cell value" style="width: 20%;">{{ $loan['branch_name'] }}</td>
        <td class="cell label">குழுவில் சேர்ந்த நாள்</td><td class="cell colon">:</td><td class="cell value" style="width: 20%;">{{ $form['joined_on'] }}</td>
    </tr>
    <tr>
        <td class="cell label">மைய எண்</td><td class="cell colon">:</td><td class="cell value">{{ $form['centre_no'] }}</td>
        <td class="cell label">கடன் பெற்ற தேதி</td><td class="cell colon">:</td><td class="cell value">{{ $form['loan_date'] }}</td>
    </tr>
    <tr>
        <td class="cell label">குழு எண்</td><td class="cell colon">:</td><td class="cell value">{{ $loan['group_code'] }}</td>
        <td class="cell label">கடன் முடியும் தேதி</td><td class="cell colon">:</td><td class="cell value">{{ $form['end_date'] }}</td>
    </tr>
</table>

<div class="section">கடன் விவரம்</div>
<table class="form">
    <tr>
        <td style="width: 33%;">கடன் தொகை</td>
        <td style="width: 40%; text-align: center;">கடன் கோரும் காரியம்</td>
        <td style="text-align: right;">தவணைக் காலம்</td>
    </tr>
    <tr>
        <td class="value">{{ $form['amount'] }}</td>
        <td class="value" style="text-align: center;">{{ $loan['purpose'] }}</td>
        <td class="value" style="text-align: right;">{{ $form['term'] }}</td>
    </tr>
</table>

<div class="section">பிராமிசரி நோட்</div>
<table class="form">
    <tr><td class="cell">
        <p>தேதி : <b>{{ $form['loan_date'] }}</b></p>
        <p>நான் <b>{{ $member['full_name_ta'] }}</b></p>
        <p style="text-align: justify; line-height: 1.6;">
            இன்று CDP CAPITAL (PVT) LTD நிறுவனத்திடமிருந்து <b>{{ $form['amount'] }}</b>
            (ரூபாய் <b>{{ $form['amount_words'] ?: '..................................................' }}</b> மட்டும்)
            கடன் பெற்றுக் கொண்டேன். மேற்கண்ட கடன் தொகையை நிறுவனம் நிர்ணயித்துள்ள தவணை, வட்டி மற்றும் நிபந்தனைகளின்படி
            முழுமையாகத் திருப்பிச் செலுத்துவதாக நிபந்தனையற்ற முறையில் உறுதியளிக்கின்றேன்.
            இந்த உறுதிமொழி பத்திரம் எனது முழு விருப்பத்துடன் வழங்கப்படுகிறது.
        </p>
        @if(!empty($note))<p>{!! nl2br(e($note)) !!}</p>@endif
        <table><tr>
            <td class="sign">உறுப்பினர் கையொப்பம்</td>
            <td class="sign">கணவர் கையொப்பம்</td>
            <td class="sign">மையத்தலைவி கையொப்பம்</td>
        </tr></table>
    </td></tr>
</table>

<table class="form">
    <tr>
        <td class="cell" style="width: 50%; height: 16mm; vertical-align: bottom;">சாட்சி : 1 &nbsp; {{ $form['witnesses'][0] ?? '' }}</td>
        <td class="cell" style="height: 16mm; vertical-align: bottom;">சாட்சி : 2 &nbsp; {{ $form['witnesses'][1] ?? '' }}</td>
    </tr>
</table>

<table class="form">
    <tr>
        <td class="cell" style="width: 25%; height: 24mm; vertical-align: bottom;">இடம் : {{ $form['place'] }}<br>தேதி :</td>
        <td class="cell sign" style="width: 25%;">Approver - 1</td>
        <td class="cell sign" style="width: 25%;">Approver - 2</td>
        <td class="cell sign" style="width: 25%;">Approver - 3</td>
    </tr>
</table>
