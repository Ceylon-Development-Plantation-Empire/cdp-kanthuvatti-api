@include('documents.partials._styles')

@foreach($pages as $pageIndex => $page)
    @if($pageIndex > 0)
        <div class="page-break"></div>
    @endif

    @include('documents.partials._header', ['title' => __('documents.repayment_schedule_title', [], $locale), 'locale' => $locale])

    <table class="bordered" style="margin-bottom: 2.5mm; font-size: 8.5pt;">
        <tr>
            <td style="width: 30mm; font-weight: bold;">{{ __('documents.loan_no', [], $locale) }}</td>
            <td style="width: 35mm;">{{ $loan['loan_no'] }}</td>
            <td style="width: 32mm; font-weight: bold;">{{ __('documents.member_name', [], $locale) }}</td>
            <td>{{ $locale === 'ta' && !empty($member['full_name_ta']) ? $member['full_name_ta'] : $member['full_name'] }} ({{ $member['member_code'] }})</td>
        </tr>
        <tr>
            <td style="font-weight: bold;">{{ __('documents.principal', [], $locale) }}</td>
            <td>{{ $loan['principal_formatted'] }}</td>
            <td style="font-weight: bold;">{{ __('documents.total_payable', [], $locale) }}</td>
            <td>{{ $loan['total_payable_formatted'] }}</td>
        </tr>
    </table>

    <table>
        <tr>
            <td style="width: 91mm; padding: 0; vertical-align: top;">
                <table class="bordered" style="font-size: 8pt;">
                    <thead>
                        <tr>
                            <th style="width: 11mm;">{{ __('documents.installment_no', [], $locale) }}</th>
                            <th style="width: 24mm;">{{ __('documents.due_date', [], $locale) }}</th>
                            <th class="num" style="width: 18mm;">{{ __('documents.principal_due', [], $locale) }}</th>
                            <th class="num" style="width: 18mm;">{{ __('documents.interest_due', [], $locale) }}</th>
                            <th class="num" style="width: 20mm;">{{ __('documents.total_due', [], $locale) }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($page['left'] as $row)
                            <tr>
                                <td>{{ $row['installment_no'] }}</td>
                                <td>{{ $row['due_date'] }}</td>
                                <td class="num">{{ $row['principal_due'] }}</td>
                                <td class="num">{{ $row['interest_due'] }}</td>
                                <td class="num">{{ $row['total_due'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </td>
            <td style="width: 4mm; padding: 0;"></td>
            <td style="width: 91mm; padding: 0; vertical-align: top;">
                @if(count($page['right']) > 0)
                    <table class="bordered" style="font-size: 8pt;">
                        <thead>
                            <tr>
                                <th style="width: 11mm;">{{ __('documents.installment_no', [], $locale) }}</th>
                                <th style="width: 24mm;">{{ __('documents.due_date', [], $locale) }}</th>
                                <th class="num" style="width: 18mm;">{{ __('documents.principal_due', [], $locale) }}</th>
                                <th class="num" style="width: 18mm;">{{ __('documents.interest_due', [], $locale) }}</th>
                                <th class="num" style="width: 20mm;">{{ __('documents.total_due', [], $locale) }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($page['right'] as $row)
                                <tr>
                                    <td>{{ $row['installment_no'] }}</td>
                                    <td>{{ $row['due_date'] }}</td>
                                    <td class="num">{{ $row['principal_due'] }}</td>
                                    <td class="num">{{ $row['interest_due'] }}</td>
                                    <td class="num">{{ $row['total_due'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                @endif
            </td>
        </tr>
    </table>
@endforeach

@if(!empty($note))
    <p style="margin-top: 3mm;">{!! nl2br(e($note)) !!}</p>
@endif

@php
    $signers = [
        ['label' => __('documents.member_signature', [], $locale), 'name' => $member['full_name']],
        ['label' => __('documents.branch_manager_signature', [], $locale), 'name' => ''],
    ];
@endphp
@include('documents.partials._signature-block', ['signers' => $signers, 'locale' => $locale])
