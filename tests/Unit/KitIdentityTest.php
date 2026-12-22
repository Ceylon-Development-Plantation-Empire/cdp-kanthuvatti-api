<?php

// Hashes were taken from cdp-inventory-api. Never regenerate them from this project's files.
$root = dirname(__DIR__, 2);
$kit = json_decode(file_get_contents(dirname(__DIR__).'/kit-hashes.json'), true);

// The only two approved exceptions to "kit files stay identical" (see docs/KIT_BUG_REPORT.md, item 7):
// config/auth.php has the default guard set to 'api', and config/sanctum.php is removed with laravel/sanctum.
// A null hash means the file must not exist.
$approved = [
    'config/auth.php' => 'e59db98d42195e4c7a5754aeaff36176d6c3b587c2bf43a1758c0d2afb5be05f',
    'config/sanctum.php' => null,
];

it('keeps kit files byte identical', function () use ($root, $kit, $approved) {
    $expected = array_merge($kit['identical'], $approved);
    $changed = array_filter(
        array_keys($expected),
        fn (string $f) => $expected[$f] === null
            ? is_file("$root/$f")
            : ! is_file("$root/$f") || hash_file('sha256', "$root/$f") !== $expected[$f],
    );

    expect(array_values($changed))->toBe([]);
});

it('allows exactly two approved kit file exceptions', function () use ($kit, $approved) {
    expect(array_keys($approved))->toBe(['config/auth.php', 'config/sanctum.php'])
        ->and(array_keys($kit['identical']))->toContain('config/auth.php', 'config/sanctum.php');
});

it('only adds lines to the appendable kit files', function (string $file) use ($root, $kit) {
    $expected = $kit['appended'][$file];
    $next = 0;
    foreach (file("$root/$file", FILE_IGNORE_NEW_LINES) as $line) {
        if ($next < count($expected) && substr(sha1($line), 0, 12) === $expected[$next]) {
            $next++;
        }
    }

    // The number of the first kit line that was changed or removed.
    expect($next < count($expected) ? $next + 1 : null)->toBeNull();
})->with(array_keys($kit['appended']));
