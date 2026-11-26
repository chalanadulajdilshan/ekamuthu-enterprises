<?php
// Runs on the live server: returns the row count and checksum of every synced table,
// so the local dashboard can check that live matches local. Read only.

header('Content-Type: application/json');
set_time_limit(300);

$config = require __DIR__ . '/config.php';
require __DIR__ . '/sync-lib.php';

function fail($code, $message)
{
    http_response_code($code);
    exit(json_encode(['error' => $message]));
}

if (empty($config['sync_enabled'])) {
    fail(403, 'Sync is disabled');
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    fail(405, 'POST only');
}
if (!hash_equals($config['token'], (string) ($_POST['token'] ?? ''))) {
    fail(403, 'Invalid token');
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = $config['cloud_db'];
try {
    $con = new mysqli($db['host'], $db['user'], $db['password'], $db['name']);
    $con->set_charset('utf8mb4');
    $con->query("SET time_zone = '+00:00'");
    echo json_encode(syncChecksums($con));
} catch (mysqli_sql_exception $e) {
    fail(500, 'Live DB error: ' . $e->getMessage());
}
