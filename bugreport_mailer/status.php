<?php

declare(strict_types=1);

// Queue health for monitoring. Returns counts and timestamps as JSON, never report contents.
// Requires the plain token in the X-Status-Token header; config holds only its SHA-256 hash.

date_default_timezone_set('Europe/Berlin');

require __DIR__ . '/vendor/autoload.php';
require __DIR__ . '/mail_queue.php';

$logFile = MAIL_QUEUE_DEFAULT_LOG_FILE;

/**
 * @param array<string, mixed> $body
 */
function sendStatusJson(int $httpCode, array $body): void
{
    http_response_code($httpCode);
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');
    echo json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    exit;
}

try {
    $config = loadMailerConfig(__DIR__ . '/config.php');
    $logFile = $config['log_file'];

    if (!empty($config['security']['require_https']) && !isHttpsRequest($config)) {
        sendStatusJson(403, ['error' => 'HTTPS required']);
    }

    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
        sendStatusJson(405, ['error' => 'Invalid request method']);
    }

    $tokenCheck = checkStatusToken($config, $_SERVER);
    if ($tokenCheck === 404) {
        sendStatusJson(404, ['error' => 'Not found']);
    }

    if ($tokenCheck !== 200) {
        recordSecurityEvent($config, $logFile, 'invalid_status_token', 'Rejected status request with a missing or invalid token.');
        sendStatusJson(401, ['error' => 'Unauthorized']);
    }

    $pdo = openQueueDatabase($config);
    sendStatusJson(200, buildQueueStatus($pdo, $config, time()));
} catch (Throwable $throwable) {
    writeMailerLog(
        $logFile,
        sprintf(
            'Status request failed: %s in %s:%d',
            $throwable->getMessage(),
            $throwable->getFile(),
            $throwable->getLine()
        )
    );
    sendStatusJson(500, ['error' => 'Internal server error']);
}
