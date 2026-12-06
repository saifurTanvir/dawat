<?php

use App\Services\Admin\DashboardData;
use App\Support\DhakaTime;
use Illuminate\Contracts\Console\Kernel;

// Live dashboard check (run by the "Live errors" workflow, read-only): times every number the admin
// dashboard asks for and shows which one fails. Prints only names, seconds and error class/line —
// never data. php deploy/ops-dashboard-check.php  (from the release folder)
require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$d = app(DashboardData::class);
$today = now(DhakaTime::TZ)->toDateString();
$checks = [
    'people' => fn () => $d->people(null, $today),
    'capacity' => fn () => $d->capacity(null),
    'orders' => fn () => $d->orders(null, $today),
    'funnel' => fn () => $d->funnel(null, $today),
    'menus' => fn () => $d->menus(null),
    'money' => fn () => $d->money(null, $today),
    'tomorrow' => fn () => $d->tomorrow(null),
    'zoneTable' => fn () => $d->zoneTable($today),
    'attention' => fn () => $d->attention(null),
    'trend7' => fn () => $d->trend(null, 7),
];
foreach ($checks as $name => $fn) {
    $t = microtime(true);
    try {
        $r = $fn();
        $extra = $name === 'money' ? ' '.json_encode($r) : ''; // totals only (the same numbers the dashboard shows)
        printf("%-10s ok   %6.2fs%s\n", $name, microtime(true) - $t, $extra);
    } catch (Throwable $e) {
        printf("%-10s FAIL %6.2fs %s: %s @ %s:%d\n", $name, microtime(true) - $t, get_class($e),
            preg_replace('/\d{6,}/', '#', mb_substr($e->getMessage(), 0, 300)), basename($e->getFile()), $e->getLine());
    }
}
