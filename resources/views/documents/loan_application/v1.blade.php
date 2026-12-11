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
    $lang = $locale ?? 'ta';
    $l = fn (string $key, array $with = []) => __('application.'.$key, $with, $lang);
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

<div class="section">{{ ($heading ?? null) ?: $l('title') }}</div>

<table class="form">
    <tr>
        <td class="cell label">{{ $l('member_name') }}</td><td class="cell colon">:</td>
        <td class="value" style="width: 34%;">{{ $member['full_name_ta'] }}</td>
        <td rowspan="6" style="width: 36%; text-align: right;">
            <table><tr>
                <td class="photo">@if(!empty($member['photo_path']))<img src="{{ $member['photo_path'] }}" style="width: 28mm; height: 35mm;">@else {{ $l('photo_member') }} @endif</td>
                <td style="width: 3mm;"></td>
                <td class="photo">@if(!empty($member['nominee_photo_path']))<img src="{{ $member['nominee_photo_path'] }}" style="width: 28mm; height: 35mm;">@else {{ $l('photo_husband') }} @endif</td>
            </tr></table>
        </td>
    </tr>
    <tr><td class="cell label">{{ $l('husband_name') }}</td><td class="cell colon">:</td><td class="value">{{ $form['husband_name'] }}</td></tr>
    <tr><td class="cell label">{{ $l('address') }}</td><td class="cell colon">:</td><td class="value">{{ $member['address'] }}</td></tr>
    <tr><td class="cell label">{{ $l('district') }}</td><td class="cell colon">:</td><td class="value">{{ $form['district'] }}</td></tr>
    <tr><td class="cell label">{{ $l('mobile1') }}</td><td class="cell colon">:</td><td class="value">{{ $member['phone_primary'] }}</td></tr>
    <tr><td class="cell label">{{ $l('mobile2') }}</td><td class="cell colon">:</td><td class="value">{{ $form['mobile2'] }}</td></tr>
</table>

<table class="form">
    <tr>
        <td class="cell label">{{ $l('branch') }}</td><td class="cell colon">:</td><td class="cell value" style="width: 20%;">{{ $loan['branch_name'] }}</td>
        <td class="cell label">{{ $l('joined_on') }}</td><td class="cell colon">:</td><td class="cell value" style="width: 20%;">{{ $form['joined_on'] }}</td>
    </tr>
    <tr>
        <td class="cell label">{{ $l('centre_no') }}</td><td class="cell colon">:</td><td class="cell value">{{ $form['centre_no'] }}</td>
        <td class="cell label">{{ $l('loan_date') }}</td><td class="cell colon">:</td><td class="cell value">{{ $form['loan_date'] }}</td>
    </tr>
    <tr>
        <td class="cell label">{{ $l('group_no') }}</td><td class="cell colon">:</td><td class="cell value">{{ $loan['group_code'] }}</td>
        <td class="cell label">{{ $l('end_date') }}</td><td class="cell colon">:</td><td class="cell value">{{ $form['end_date'] }}</td>
    </tr>
</table>

<div class="section">{{ $l('details') }}</div>
<table class="form">
    <tr>
        <td style="width: 33%;">{{ $l('amount') }}</td>
        <td style="width: 40%; text-align: center;">{{ $l('purpose') }}</td>
        <td style="text-align: right;">{{ $l('term') }}</td>
    </tr>
    <tr>
        <td class="value">{{ $form['amount'] }}</td>
        <td class="value" style="text-align: center;">{{ $loan['purpose'] }}</td>
        <td class="value" style="text-align: right;">{{ $form['term'] }}</td>
    </tr>
    @if(!empty($loan['documentation_fee_formatted']))
    <tr><td colspan="3">{{ $l('documentation_fee') }} : <b>{{ $loan['documentation_fee_formatted'] }}</b></td></tr>
    @endif
</table>

<div class="section">{{ $l('note_title') }}</div>
<table class="form">
    <tr><td class="cell">
        <p>{{ $l('date') }} : <b>{{ $form['loan_date'] }}</b></p>
        <p>{{ $l('i') }} <b>{{ $member['full_name_ta'] }}</b></p>
        <p style="text-align: justify; line-height: 1.6;">
            {!! $l('promise', [
                'amount' => '<b>'.e($form['amount']).'</b>',
                'words' => '<b>'.e($form['amount_words'] ?: '..................................................').'</b>',
            ]) !!}
        </p>
        @if(!empty($note))<p>{!! nl2br(e($note)) !!}</p>@endif
        <table><tr>
            <td class="sign">{{ $l('sign_member') }}</td>
            <td class="sign">{{ $l('sign_husband') }}</td>
            <td class="sign">{{ $loan['centre_leader_name'] ?? '' }}<br>{{ $l('sign_leader') }}</td>
        </tr></table>
    </td></tr>
</table>

<table class="form">
    <tr>
        <td class="cell" style="width: 50%; height: 16mm; vertical-align: bottom;">{{ $l('witness') }} : 1 &nbsp; {{ $form['witnesses'][0] ?? '' }}</td>
        <td class="cell" style="height: 16mm; vertical-align: bottom;">{{ $l('witness') }} : 2 &nbsp; {{ $form['witnesses'][1] ?? '' }}</td>
    </tr>
</table>

<table class="form">
    <tr>
        <td class="cell" style="width: 25%; height: 24mm; vertical-align: bottom;">{{ $l('place') }} : {{ $form['place'] }}<br>{{ $l('date') }} :</td>
        @foreach($approvers ?? [] as $name)
        <td class="cell sign" style="width: {{ 75 / count($approvers) }}%;">{{ $name }}</td>
        @endforeach
    </tr>
</table>
