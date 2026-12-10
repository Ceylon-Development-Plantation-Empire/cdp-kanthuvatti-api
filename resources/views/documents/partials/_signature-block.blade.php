<table class="bordered keep" style="margin-top: 4mm;">
    <tr>
        @foreach($signers as $signer)
            <td style="height: 24mm;">
                <div style="font-weight: bold; font-size: 8.5pt;">{{ $signer['label'] }}</div>
                <div style="font-size: 7.5pt; color: #444; margin-top: 1mm;">{{ __('documents.signature_or_thumb', [], $locale) }}</div>
                <div style="margin-top: 10mm; font-size: 8pt;">{{ $signer['name'] ?? '' }}</div>
            </td>
        @endforeach
    </tr>
</table>
