<?php

// Every fixed sentence the API answers with has its Tamil in lang/ta.json (SetLocale looks it up by the English text).
it('has Tamil for every fixed message in the code', function () {
    $ta = json_decode(file_get_contents(base_path('lang/ta.json')), true);
    $missing = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path('app')));
    foreach ($files as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }
        $source = file_get_contents($file->getPathname());
        preg_match_all("/RuleException\(\s*'((?:[^'\\\\]|\\\\.)*)'|'message'\s*=>\s*'((?:[^'\\\\]|\\\\.)*)'/", $source, $found, PREG_SET_ORDER);
        foreach ($found as $match) {
            $text = str_replace("\\'", "'", $match[2] ?? '' ?: $match[1]);
            // Messages built from several parts (they end in a space or a colon) are not looked up whole.
            if ($text === '' || str_contains($text, '$') || str_contains($text, '{') || str_ends_with($text, ' ') || ! isset($ta[$text])) {
                if ($text !== '' && ! str_contains($text, '$') && ! str_contains($text, '{') && ! str_ends_with($text, ' ') && ! isset($ta[$text])) {
                    $missing[] = $file->getFilename().': '.$text;
                }
            }
        }
    }

    expect($missing)->toBe([]);
});

it('translates a message with a list in it whole, then fills the list in', function () {
    $rule = new App\Exceptions\RuleException('Upload and verify these loan documents before submitting: :documents.', 'documents', 422, ['documents' => 'Income proof, Ration card']);

    app()->setLocale('en');
    expect($rule->text())->toBe('Upload and verify these loan documents before submitting: Income proof, Ration card.');

    app()->setLocale('ta');
    expect($rule->text())->toContain('Income proof, Ration card')->not->toContain('Upload and verify')->not->toContain(':documents');
});
