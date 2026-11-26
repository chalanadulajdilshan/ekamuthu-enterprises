<?php
// Runs on the client PC (Windows Task Scheduler): sends only the rows that changed in the local DB
// since the last successful sync to the live server (sync-receive.php).
//   C:\xampp\php\php.exe C:\xampp\htdocs\ekamuthu-enterprises\backup\sync-upload.php
//
// How changes are found: every row of every table is hashed and compared with the hashes saved at the
// previous successful sync (storage/sync-state.dat).
//   - row not in the saved state       -> insert  (never overwrites an existing live row; reported as conflict)
//   - row in the state, hash differs   -> update  (upsert on live)
//   - row in the state, gone locally   -> delete on live
// The first run (no state file yet) only records the current local data and sends nothing,
// so old local data never overwrites newer live data. A table seen for the first time is handled the same way.
// Rows that exist only on live are never touched. Schema changes are not synced.

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

date_default_timezone_set('Asia/Colombo');
set_time_limit(0);
ini_set('memory_limit', '1024M');

$config    = require __DIR__ . '/config.php';
$dir       = __DIR__ . '/storage';
$logFile   = $dir . '/sync.log';
$stateFile = $dir . '/sync-state.dat';

if (!is_dir($dir)) {
    mkdir($dir, 0755, true);
}

function syncLog($message)
{
    global $logFile;
    $line = '[' . date('Y-m-d H:i:s') . '] ' . $message . PHP_EOL;
    file_put_contents($logFile, $line, FILE_APPEND);
    echo $line;
}

// Never run two syncs at once
$lock = fopen($dir . '/sync.lock', 'c');
if (!flock($lock, LOCK_EX | LOCK_NB)) {
    exit(0);
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = $config['local_db'];
try {
    $con = new mysqli($db['host'], $db['user'], $db['password'], $db['name']);
    $con->set_charset('utf8mb4');
    $con->query("SET time_zone = '+00:00'");
} catch (mysqli_sql_exception $e) {
    syncLog('ERROR local DB connect failed: ' . $e->getMessage());
    exit(1);
}

// Base tables with a primary key (tables without one cannot be matched row by row, so they are skipped)
$tables  = [];
$skipped = [];
$res = $con->query("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE' ORDER BY table_name");
while ($r = $res->fetch_row()) {
    $tables[$r[0]] = ['pk' => [], 'cols' => []];
}
$res = $con->query("SELECT table_name, column_name, column_key, extra FROM information_schema.columns WHERE table_schema = DATABASE() ORDER BY table_name, ordinal_position");
while ($r = $res->fetch_row()) {
    if (!isset($tables[$r[0]]) || stripos($r[3], 'GENERATED') !== false) {
        continue;
    }
    $tables[$r[0]]['cols'][] = $r[1];
}
$res = $con->query("SELECT table_name, column_name FROM information_schema.key_column_usage WHERE table_schema = DATABASE() AND constraint_name = 'PRIMARY' ORDER BY table_name, ordinal_position");
while ($r = $res->fetch_row()) {
    if (isset($tables[$r[0]])) {
        $tables[$r[0]]['pk'][] = $r[1];
    }
}
foreach ($tables as $name => $t) {
    if (!$t['pk']) {
        $skipped[] = $name;
        unset($tables[$name]);
    }
}

$firstRun = !file_exists($stateFile);
$oldState = $firstRun ? [] : unserialize(gzdecode(file_get_contents($stateFile)), ['allowed_classes' => false]);
if (!is_array($oldState)) {
    syncLog('ERROR state file is unreadable, delete storage/sync-state.dat to start a new baseline');
    exit(1);
}

$newState = [];
$changes  = [];
$counts   = ['insert' => 0, 'update' => 0, 'delete' => 0];
$newTables = [];

foreach ($tables as $name => $t) {
    $known   = isset($oldState[$name]);
    $old     = $known ? $oldState[$name] : [];
    $current = [];
    $inserts = [];
    $updates = [];

    $colList = implode(', ', array_map(function ($c) { return '`' . str_replace('`', '``', $c) . '`'; }, $t['cols']));
    $res = $con->query("SELECT {$colList} FROM `" . str_replace('`', '``', $name) . '`', MYSQLI_USE_RESULT);
    while ($row = $res->fetch_row()) {
        $assoc = array_combine($t['cols'], $row);
        $key   = implode("\x1f", array_map(function ($c) use ($assoc) { return $assoc[$c]; }, $t['pk']));
        $hash  = md5(serialize($row));
        $current[$key] = $hash;

        if (!$known) {
            continue;
        }
        if (!isset($old[$key])) {
            $inserts[] = $row;
        } elseif ($old[$key] !== $hash) {
            $updates[] = $row;
        }
    }
    $res->free();

    $deletes = [];
    if ($known) {
        foreach (array_diff_key($old, $current) as $key => $unused) {
            $deletes[] = explode("\x1f", (string) $key);
        }
    } else {
        $newTables[] = $name;
    }

    $newState[$name] = $current;
    if ($inserts || $updates || $deletes) {
        $changes[$name] = [
            'pk'      => $t['pk'],
            'cols'    => $t['cols'],
            'inserts' => $inserts,
            'updates' => $updates,
            'deletes' => $deletes,
        ];
        $counts['insert'] += count($inserts);
        $counts['update'] += count($updates);
        $counts['delete'] += count($deletes);
    }
}
$con->close();

function saveState($stateFile, $state)
{
    $tmp = $stateFile . '.tmp';
    file_put_contents($tmp, gzencode(serialize($state), 6));
    rename($tmp, $stateFile);
}

if ($firstRun) {
    saveState($stateFile, $newState);
    syncLog('Baseline saved (' . count($newState) . ' tables). Nothing sent; changes made from now on will be synced.'
        . ($skipped ? ' Skipped (no primary key): ' . implode(', ', $skipped) : ''));
    exit(0);
}
if ($newTables) {
    syncLog('New tables baselined, existing rows not sent: ' . implode(', ', $newTables));
}

if (!$changes) {
    saveState($stateFile, $newState);
    exit(0);
}

// Send the changes; the state only moves forward once the live server has applied them
$payload = gzencode(serialize($changes), 6);
$ch = curl_init($config['sync_url']);
curl_setopt_array($ch, [
    CURLOPT_POST           => true,
    CURLOPT_POSTFIELDS     => [
        'token'  => $config['token'],
        'sha256' => hash('sha256', $payload),
        'file'   => new CURLStringFile($payload, 'changes.bin', 'application/octet-stream'),
    ],
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CONNECTTIMEOUT => 30,
    CURLOPT_TIMEOUT        => 600,
]);
$response = curl_exec($ch);
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$curlErr  = curl_error($ch);
curl_close($ch);

$summary = "{$counts['insert']} insert, {$counts['update']} update, {$counts['delete']} delete in " . implode(', ', array_keys($changes));
if ($response === false || $httpCode !== 200) {
    syncLog("ERROR sync failed ({$httpCode}), will retry next run. {$summary}: " . ($curlErr ?: $response));
    exit(1);
}

saveState($stateFile, $newState);
syncLog("OK {$summary} -> " . trim($response));
exit(0);
