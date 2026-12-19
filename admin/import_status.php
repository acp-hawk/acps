<?php
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

$token = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)($_GET['token'] ?? ''));
$progressPath = __DIR__ . '/incoming/progress_' . $token . '.json';
$legacyProgressPath = __DIR__ . '/progress.json';

$import = null;
if ($token !== '' && is_file($progressPath)) {
    $import = json_decode(file_get_contents($progressPath), true);
}
if (!is_array($import) && is_file($legacyProgressPath)) {
    $import = json_decode(file_get_contents($legacyProgressPath), true);
}
if (!is_array($import)) {
    $import = ['processed' => 0, 'total' => 0, 'percent' => 0, 'timestamp' => null];
}
$importStatus = $import['status'] ?? '';
if (in_array($importStatus, ['starting', 'booting'], true)) {
    $startedAt = strtotime((string)($import['timestamp'] ?? ''));
    if ($startedAt !== false && time() - $startedAt > 30) {
        $import['status'] = 'error';
        if ($importStatus === 'booting') {
            $import['error'] = 'The PHP worker started but did not finish bootstrap. Check admin/logs/import_php_error.log.';
        } else {
            $errorLogPath = __DIR__ . '/logs/import_php_error.log';
            $errorLog = is_file($errorLogPath) ? (string)@file_get_contents($errorLogPath) : '';
            $launchPattern = '/Import worker start command returned (\d+) for batch ' . preg_quote($token, '/') . '; worker status: [^;]*; see /';
            if (preg_match($launchPattern, $errorLog, $launchError)) {
                $import['error'] = 'Windows start command failed with exit code ' . $launchError[1] . '. Check admin/logs/import_worker_' . $token . '.log.';
            } else {
                $import['error'] = 'The PHP import worker did not report startup. Check admin/logs/import_worker_' . $token . '.log and PHP_CLI_BINARY.';
            }
        }
    }
}

$faceStatusPath = __DIR__ . '/../photos/face_status.json';
$faces = is_file($faceStatusPath) ? json_decode(file_get_contents($faceStatusPath), true) : null;
if (!is_array($faces)) {
    $faces = [
        'enabled' => true,
        'worker_online' => false,
        'date_path' => date('Y/m/d'),
        'queued' => 0,
        'processing' => 0,
        'done_today' => 0,
        'failed_today' => 0,
        'detected_today' => 0,
        'santa_watch' => ['folder' => null, 'active' => false, 'imported_today' => 0, 'last_image_id' => null, 'last_import_at' => null],
        'updated_at' => null
    ];
}

$workerOnline = false;
if (function_exists('curl_init')) {
    $ch = curl_init('http://127.0.0.1:3100/health');
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT_MS, 120);
    curl_setopt($ch, CURLOPT_TIMEOUT_MS, 200);
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $health = json_decode((string)$response, true);
    $workerOnline = ($httpCode === 200 && is_array($health) && (($health['ok'] ?? false) === true));
    if ($workerOnline && isset($health['santa_watch']) && is_array($health['santa_watch'])) {
        $faces['santa_watch'] = $health['santa_watch'];
    }
}
$faces['worker_online'] = $workerOnline;
if (!$workerOnline && isset($faces['santa_watch']) && is_array($faces['santa_watch'])) {
    $faces['santa_watch']['active'] = false;
}

echo json_encode([
    'import' => $import,
    'faces' => $faces,
    'worker_online' => $workerOnline
], JSON_UNESCAPED_SLASHES);
