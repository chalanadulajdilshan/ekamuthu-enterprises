<?php
// Local dashboard "Live Sync Status": compares every synced table of the local DB with the live DB
// (row count + data checksum) and returns the last sync result from backup/storage/sync.log.

include '../../class/include.php';
header('Content-Type: application/json; charset=UTF-8');
date_default_timezone_set('Asia/Colombo');
set_time_limit(300);

$USER = new User(NULL);
if (!$USER->authenticate()) {
    http_response_code(401);
    exit(json_encode(['status' => 'error', 'message' => 'Please log in again']));
}

$backupDir = dirname(__DIR__, 2) . '/backup';
$config    = require $backupDir . '/config.php';
require_once $backupDir . '/sync-lib.php';

// Last sync result from the log
$lastSync = null;
$logFile  = $backupDir . '/storage/sync.log';
if (is_file($logFile)) {
    $fh = fopen($logFile, 'rb');
    fseek($fh, max(0, filesize($logFile) - 8192));
    $lines = array_filter(array_map('trim', explode("\n", stream_get_contents($fh))));
    fclose($fh);
    $line = end($lines);
    if ($line && preg_match('/^\[([^\]]+)\] (.*)$/', $line, $m)) {
        $lastSync = [
            'time'    => $m[1],
            'ok'      => strpos($m[2], 'ERROR') !== 0,
            'message' => mb_strimwidth($m[2], 0, 300, '...'),
        ];
    }
}

// Local checksums
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = $config['local_db'];
try {
    $con = new mysqli($db['host'], $db['user'], $db['password'], $db['name']);
    $con->set_charset('utf8mb4');
    $con->query("SET time_zone = '+00:00'");
    $local = syncChecksums($con);
    $con->close();
} catch (mysqli_sql_exception $e) {
    exit(json_encode(['status' => 'error', 'message' => 'Local DB error: ' . $e->getMessage(), 'last_sync' => $lastSync]));
}

// Live checksums
$statusUrl = preg_replace('~sync-receive\.php$~', 'sync-status.php', $config['sync_url']);
$ch = curl_init($statusUrl);
curl_setopt_array($ch, [
    CURLOPT_POST           => true,
    CURLOPT_POSTFIELDS     => ['token' => $config['token']],
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CONNECTTIMEOUT => 15,
    CURLOPT_TIMEOUT        => 240,
]);
$response = curl_exec($ch);
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$curlErr  = curl_error($ch);
curl_close($ch);

$live = $response !== false ? json_decode($response, true) : null;
if ($httpCode !== 200 || !is_array($live) || !isset($live['tables'])) {
    $reason = $curlErr ?: ($live['error'] ?? "HTTP {$httpCode}");
    exit(json_encode(['status' => 'error', 'message' => 'Could not reach the live server: ' . $reason, 'last_sync' => $lastSync]));
}

// Compare
$rows    = [];
$matched = 0;
foreach ($local['tables'] as $name => $l) {
    $v = $live['tables'][$name] ?? null;
    if (!$v) {
        $problem = 'Table missing on live';
    } elseif ($l['cols'] !== $v['cols']) {
        $problem = 'Columns are different on live';
    } elseif ($l['rows'] !== $v['rows']) {
        $problem = 'Row count is different';
    } elseif ($l['hash'] !== $v['hash']) {
        $problem = 'Same row count, but some data is different';
    } else {
        $matched++;
        continue;
    }
    $rows[] = ['table' => $name, 'local_rows' => $l['rows'], 'live_rows' => $v['rows'] ?? null, 'problem' => $problem];
}

echo json_encode([
    'status'      => 'success',
    'checked_at'  => date('Y-m-d H:i:s'),
    'total'       => count($local['tables']),
    'matched'     => $matched,
    'mismatched'  => $rows,
    'live_only'   => array_values(array_diff(array_keys($live['tables']), array_keys($local['tables']))),
    'not_synced'  => $local['skipped'],
    'last_sync'   => $lastSync,
]);
