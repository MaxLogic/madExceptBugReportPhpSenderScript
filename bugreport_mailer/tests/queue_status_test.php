<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';
require dirname(__DIR__) . '/mail_queue.php';

function assertSameValue($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(
            $message . "\nExpected: " . var_export($expected, true) . "\nActual: " . var_export($actual, true)
        );
    }
}

function assertThrows(callable $callback, string $message): void
{
    try {
        $callback();
    } catch (RuntimeException $exception) {
        return;
    }

    throw new RuntimeException($message);
}

function removeTestDirectory(string $directory): void
{
    if (!is_dir($directory)) {
        return;
    }

    foreach (scandir($directory) ?: [] as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }

        $path = $directory . DIRECTORY_SEPARATOR . $item;
        if (is_dir($path)) {
            removeTestDirectory($path);
        } elseif (!unlink($path)) {
            throw new RuntimeException('Cannot remove test file: ' . $path);
        }
    }

    if (!rmdir($directory)) {
        throw new RuntimeException('Cannot remove test directory: ' . $directory);
    }
}

function insertReport(PDO $pdo, string $status, string $receivedAt, int $attemptCount = 0, ?string $lastError = null, ?string $sentAt = null): void
{
    $statement = $pdo->prepare(
        'INSERT INTO reports (received_at, remote_ip, customer_identifier, mail_subject, mail_body,
             extra_post_json, recipients_json, status, attempt_count, next_attempt_at, last_error, sent_at)
         VALUES (:received_at, :ip, :customer, :subject, :body, :extra, :recipients, :status, :attempts, :next, :error, :sent)'
    );
    $statement->execute([
        ':received_at' => $receivedAt,
        ':ip' => '203.0.113.9',
        ':customer' => 'secret-customer',
        ':subject' => 'Secret subject',
        ':body' => 'Secret body',
        ':extra' => '{}',
        ':recipients' => '["support@example.com"]',
        ':status' => $status,
        ':attempts' => $attemptCount,
        ':next' => $receivedAt,
        ':error' => $lastError,
        ':sent' => $sentAt,
    ]);
}

$testRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bugreport-mailer-status-' . bin2hex(random_bytes(6));
if (!mkdir($testRoot, 0700, true) && !is_dir($testRoot)) {
    throw new RuntimeException('Cannot create test directory');
}

try {
    $config = loadMailerConfig(dirname(__DIR__) . '/config.example.php');
    assertSameValue('', $config['status']['token_sha256'], 'The status endpoint should be disabled by default.');

    $config['database_path'] = $testRoot . '/queue.sqlite';
    $config['worker']['heartbeat_file'] = $testRoot . '/runtime/worker_heartbeat.json';
    $config['status']['max_listed_dead_reports'] = 2;
    $now = gmmktime(12, 0, 0, 11, 3, 2026);

    $pdo = openQueueDatabase($config);
    $status = buildQueueStatus($pdo, $config, $now);
    assertSameValue(null, $status['worker']['last_run_at'], 'Without a heartbeat the last run should be unknown.');
    assertSameValue(null, $status['worker']['last_run_succeeded'], 'Without a heartbeat the result should be unknown.');
    assertSameValue(0, $status['queue']['queued'], 'An empty queue should report zero queued reports.');
    assertSameValue(null, $status['queue']['oldest_queued_age_seconds'], 'An empty queue should have no oldest report.');
    assertSameValue('2026-11-03T12:00:00Z', $status['generated_at'], 'The generation time should be UTC ISO 8601.');

    insertReport($pdo, 'queued', '2026-11-03 10:00:00');
    insertReport($pdo, 'queued', '2026-11-03 11:30:00', 2, 'SMTP timeout');
    insertReport($pdo, 'sent', '2026-11-03 09:00:00', 1, null, '2026-11-03 09:05:00');
    insertReport($pdo, 'dead', '2026-11-01 08:00:00', 5, 'Mailbox unavailable');
    insertReport($pdo, 'dead', '2026-11-01 09:00:00', 5, 'Mailbox unavailable');
    insertReport($pdo, 'dead', '2026-11-01 10:00:00', 5, "Final\nerror");
    writeWorkerHeartbeat($config['worker']['heartbeat_file'], true, 3, null, $now - 600);

    $status = buildQueueStatus($pdo, $config, $now);
    assertSameValue('2026-11-03T11:50:00Z', $status['worker']['last_run_at'], 'The heartbeat time should be reported.');
    assertSameValue(600, $status['worker']['last_run_age_seconds'], 'The heartbeat age should be computed.');
    assertSameValue(true, $status['worker']['last_run_succeeded'], 'The heartbeat result should be reported.');
    assertSameValue(3, $status['worker']['last_run_processed'], 'The processed count should be reported.');
    assertSameValue(2, $status['queue']['queued'], 'Queued reports should be counted.');
    assertSameValue(1, $status['queue']['retrying'], 'Queued reports with attempts should count as retrying.');
    assertSameValue('2026-11-03T10:00:00Z', $status['queue']['oldest_queued_at'], 'The oldest queued report should be reported.');
    assertSameValue(7200, $status['queue']['oldest_queued_age_seconds'], 'The oldest queued age should be computed.');
    assertSameValue(3, $status['queue']['dead'], 'Dead reports should be counted.');
    assertSameValue([6, 5], $status['queue']['dead_report_ids'], 'The newest dead report IDs should be listed up to the limit.');
    assertSameValue('2026-11-03T09:05:00Z', $status['queue']['last_sent_at'], 'The last delivery time should be reported.');
    assertSameValue('Final error', $status['queue']['last_send_error'], 'The newest send error should be reported without control characters.');

    $json = json_encode($status, JSON_THROW_ON_ERROR);
    foreach (['Secret subject', 'Secret body', 'secret-customer', 'support@example.com', '203.0.113.9'] as $privateValue) {
        assertSameValue(false, strpos($json, $privateValue) !== false, 'The status must not expose report data: ' . $privateValue);
    }

    writeWorkerHeartbeat($config['worker']['heartbeat_file'], false, 0, "Cannot connect\r\nto SMTP", $now - 60);
    $status = buildQueueStatus($pdo, $config, $now);
    assertSameValue(false, $status['worker']['last_run_succeeded'], 'A failed run should be reported.');
    assertSameValue('Cannot connect to SMTP', $status['worker']['last_run_error'], 'The run error should be reported on one line.');
    assertSameValue([], glob($testRoot . '/runtime/*.tmp'), 'No temporary heartbeat files should remain.');

    file_put_contents($config['worker']['heartbeat_file'], '{"finished_at":"2026-11-03 11:00:00"}');
    assertThrows(
        static function () use ($pdo, $config, $now): void {
            buildQueueStatus($pdo, $config, $now);
        },
        'An incomplete heartbeat must be rejected, not reported as healthy.'
    );

    assertSameValue(404, checkStatusToken($config, ['HTTP_X_STATUS_TOKEN' => 'anything']), 'An empty token hash should disable the endpoint.');
    $config['status']['token_sha256'] = hash('sha256', 'monitoring-token');
    assertSameValue(200, checkStatusToken($config, ['HTTP_X_STATUS_TOKEN' => 'monitoring-token']), 'The right token should be accepted.');
    assertSameValue(401, checkStatusToken($config, ['HTTP_X_STATUS_TOKEN' => 'wrong']), 'A wrong token should be rejected.');
    assertSameValue(401, checkStatusToken($config, []), 'A missing token should be rejected.');

    $invalidConfigPath = $testRoot . '/invalid-config.php';
    file_put_contents(
        $invalidConfigPath,
        '<?php $c = require ' . var_export(dirname(__DIR__) . '/config.example.php', true) . '; $c["status"]["token_sha256"] = "plain-token"; return $c;'
    );
    assertThrows(
        static function () use ($invalidConfigPath): void {
            loadMailerConfig($invalidConfigPath);
        },
        'A plain token in place of its hash must be rejected.'
    );

    echo "queue_status_test: PASS\n";
} finally {
    unset($pdo);
    removeTestDirectory($testRoot);
}
