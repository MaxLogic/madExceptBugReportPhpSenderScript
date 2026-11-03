<?php

declare(strict_types=1);

date_default_timezone_set('Europe/Berlin');

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    echo "Forbidden\n";
    exit;
}

require __DIR__ . '/vendor/autoload.php';
require __DIR__ . '/mail_queue.php';

$logFile = MAIL_QUEUE_DEFAULT_LOG_FILE;
$lockHandle = null;

try {
    $config = loadMailerConfig(__DIR__ . '/config.php');
    $logFile = $config['log_file'];

    $lockHandle = acquireProcessLock($config['worker']['lock_file']);
    rotateLogFile($logFile, (int) $config['log_rotation_max_bytes']);

    $pdo = openQueueDatabase($config);
    $processed = processQueuedReports($pdo, $config, $logFile);

    writeMailerLog($logFile, 'Queue worker processed ' . $processed . ' report(s).');
    writeWorkerHeartbeat($config['worker']['heartbeat_file'], true, $processed, null);
    echo 'Processed ' . $processed . " report(s)\n";
} catch (Throwable $throwable) {
    writeMailerLog(
        $logFile,
        sprintf(
            'Queue worker failed: %s in %s:%d',
            $throwable->getMessage(),
            $throwable->getFile(),
            $throwable->getLine()
        )
    );
    // Only the run that holds the lock records a failure, so a run that finds the
    // lock taken does not overwrite the heartbeat of the active worker.
    if (is_resource($lockHandle)) {
        try {
            writeWorkerHeartbeat($config['worker']['heartbeat_file'], false, 0, $throwable->getMessage());
        } catch (Throwable $heartbeatError) {
            writeMailerLog($logFile, 'Cannot record worker failure heartbeat: ' . $heartbeatError->getMessage());
        }
    }
    fwrite(STDERR, $throwable->getMessage() . PHP_EOL);
    exit(1);
} finally {
    if (is_resource($lockHandle)) {
        releaseProcessLock($lockHandle);
    }
}
