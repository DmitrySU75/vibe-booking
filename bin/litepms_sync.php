<?php
declare(strict_types=1);

/**
 * Автообновление из LitePMS: только чтение.
 *
 * Догружает новые и изменённые брони за последние дни и свежие операции
 * кассы, чтобы локальная база не отставала. Ничего в LitePMS не отправляет.
 *
 *   php bin/litepms_sync.php              # обычный запуск (для cron)
 *   php bin/litepms_sync.php --days=14    # глубже по датам
 */

$config = require __DIR__ . '/../src/config.php';
$GLOBALS['APP_CONFIG'] = $config;

$args = $argv ?? [];
$days = 7;
$cashboxDays = 45;
foreach ($args as $arg) {
    if (preg_match('/^--days=(\d+)$/', (string)$arg, $m)) {
        $days = max(1, min(90, (int)$m[1]));
    }
    if (preg_match('/^--cashbox-days=(\d+)$/', (string)$arg, $m)) {
        $cashboxDays = max(1, min(365, (int)$m[1]));
    }
}

$php = PHP_BINARY;
$root = dirname(__DIR__);
$from = date('Y-m-d', strtotime('-' . $days . ' days'));
$to = date('Y-m-d', strtotime('+' . 90 . ' days'));
$cashboxFrom = date('Y-m-d', strtotime('-' . $cashboxDays . ' days'));

$stamp = date('Y-m-d H:i:s');
echo "[", $stamp, "] синхронизация LitePMS: брони ", $from, " — ", $to, ", касса с ", $cashboxFrom, "\n";

$commands = [
    'брони' => $php . ' ' . escapeshellarg($root . '/bin/import_litepms_bookings.php')
        . ' --from=' . escapeshellarg($from) . ' --to=' . escapeshellarg($to)
        . ' --limit=2000 --apply 2>&1',
    'касса' => $php . ' ' . escapeshellarg($root . '/bin/import_litepms_cashbox.php')
        . ' --from=' . escapeshellarg($cashboxFrom) . ' --apply 2>&1',
];

$failed = 0;
foreach ($commands as $label => $command) {
    $output = [];
    $code = 0;
    exec($command, $output, $code);
    $tail = array_slice($output, -4);
    echo $label, ': ', $code === 0 ? 'успешно' : 'ошибка (код ' . $code . ')', "\n";
    foreach ($tail as $line) {
        echo '  ', $line, "\n";
    }
    if ($code !== 0) {
        $failed++;
    }
}

echo $failed === 0 ? "готово\n" : "завершено с ошибками: " . $failed . "\n";
exit($failed === 0 ? 0 : 1);
