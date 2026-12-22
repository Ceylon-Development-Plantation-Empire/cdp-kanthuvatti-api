<?php

// One competing process: takes 15 numbers, each in its own transaction, and prints them.
require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

foreach (range(1, 15) as $i) {
    echo Illuminate\Support\Facades\DB::transaction(
        fn () => app(App\Services\NumberGenerator::class)->next('loan', (int) $argv[1])
    ), PHP_EOL;
}
