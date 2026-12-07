<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$appDir = realpath($argv[1] ?? (__DIR__ . '/../php-site'));
if ($appDir === false || !is_file($appDir . '/index.php') || !is_file($appDir . '/storage-cleanup.php')) {
    fwrite(STDERR, "Provide the application directory as the first argument.\n");
    exit(1);
}

define('SIYUAN_CLI_BOOTSTRAP_ONLY', true);
require_once $appDir . '/index.php';
session_write_close();
set_time_limit(0);

$mode = 'inspect';
$options = [];
foreach (array_slice($argv, 2) as $arg) {
    if ($arg === '--inspect') {
        $mode = 'inspect';
    } elseif ($arg === '--clean-physical') {
        $mode = 'clean-physical';
    } elseif (preg_match('/^--grace=([0-9]+)$/D', $arg, $match)) {
        $grace = (int)$match[1];
        if ($grace < 0 || $grace > 31536000) {
            fwrite(STDERR, "Expected --grace=0..31536000.\n");
            exit(1);
        }
        $options['grace_seconds'] = $grace;
    } elseif (preg_match('/^--lock-ttl=([0-9]+)$/D', $arg, $match)) {
        $lockTtl = (int)$match[1];
        if ($lockTtl < 0 || $lockTtl > 31536000) {
            fwrite(STDERR, "Expected --lock-ttl=0..31536000.\n");
            exit(1);
        }
        $options['lock_ttl_seconds'] = $lockTtl;
    } else {
        fwrite(STDERR, "Unknown argument: {$arg}. Expected --inspect, --clean-physical, --grace=N, or --lock-ttl=N.\n");
        exit(1);
    }
}

$pdo = db();
if ($mode === 'clean-physical') {
    $result = clean_storage_physical($pdo, $options);
} else {
    $result = run_storage_cleanup_inspection($pdo, $options, true);
}

echo json_encode($result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
exit(0);
