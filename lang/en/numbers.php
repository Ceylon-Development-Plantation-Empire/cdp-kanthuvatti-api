<?php

// Number words for amounts on paper (Indian system). Edit the wording here, never in AmountInWords.

$units = ['Zero', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine', 'Ten', 'Eleven', 'Twelve', 'Thirteen', 'Fourteen', 'Fifteen', 'Sixteen', 'Seventeen', 'Eighteen', 'Nineteen'];
$tens = [2 => 'Twenty', 'Thirty', 'Forty', 'Fifty', 'Sixty', 'Seventy', 'Eighty', 'Ninety'];
$belowHundred = $units;
foreach ($tens as $ten => $word) {
    for ($unit = 0; $unit <= 9; $unit++) {
        $belowHundred[$ten * 10 + $unit] = trim($word.' '.($unit ? $units[$unit] : ''));
    }
}

return [
    'below_hundred' => $belowHundred,
    'before_noun' => [],
    'hundreds' => array_map(fn (int $n) => ["{$units[$n]} Hundred", "{$units[$n]} Hundred"], array_combine(range(1, 9), range(1, 9))),
    'thousands' => array_map(fn (int $n) => "{$belowHundred[$n]} Thousand", array_combine(range(1, 99), range(1, 99))),
    'lakh' => 'Lakh',
    'crore' => 'Crore',
    'join' => [],
    'paise' => ':words Paise',
    'and_paise' => ':rupees and :paise',
];
