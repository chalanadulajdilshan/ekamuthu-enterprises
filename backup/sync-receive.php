<?php
// Runs on the live server: applies the changed rows sent by sync-upload.php (client PC) to the live DB.
// Everything is applied in one transaction: either all changes go in, or none do and the client retries.
// An insert whose key already exists on live is NOT applied (the live row is kept) and is reported as a conflict.

header('Content-Type: text/plain');
date_default_timezone_set('Asia/Colombo');
set_time_limit(0);
ini_set('memory_limit', '512M');

$config = require __DIR__ . '/config.php';

function fail($code, $message)
{
    http_response_code($code);
    exit($message);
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
if (empty($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
    fail(400, 'Upload error ' . ($_FILES['file']['error'] ?? 'no file'));
}
$raw = file_get_contents($_FILES['file']['tmp_name']);
if (!hash_equals((string) ($_POST['sha256'] ?? ''), hash('sha256', $raw))) {
    fail(400, 'Checksum mismatch');
}
$changes = unserialize(gzdecode($raw), ['allowed_classes' => false]);
if (!is_array($changes)) {
    fail(400, 'Invalid payload');
}

function q($name)
{
    return '`' . str_replace('`', '``', $name) . '`';
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = $config['cloud_db'];
try {
    $con = new mysqli($db['host'], $db['user'], $db['password'], $db['name']);
    $con->set_charset('utf8mb4');
    $con->query("SET time_zone = '+00:00'");
    $con->query("SET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO'");
    $con->query('SET FOREIGN_KEY_CHECKS = 0');
} catch (mysqli_sql_exception $e) {
    fail(500, 'Live DB connect failed: ' . $e->getMessage());
}

$val = function ($v) use ($con) {
    return $v === null ? 'NULL' : "'" . $con->real_escape_string($v) . "'";
};

$applied   = ['insert' => 0, 'update' => 0, 'delete' => 0];
$conflicts = [];

$con->begin_transaction();
try {
    foreach ($changes as $table => $c) {
        $cols    = implode(', ', array_map('q', $c['cols']));
        $setList = implode(', ', array_map(function ($col) { return q($col) . ' = VALUES(' . q($col) . ')'; }, $c['cols']));
        $pkWhere = function ($pkValues) use ($c, $val) {
            $parts = [];
            foreach ($c['pk'] as $i => $col) {
                $parts[] = q($col) . ' = ' . $val($pkValues[$i]);
            }
            return implode(' AND ', $parts);
        };

        foreach ($c['deletes'] as $pkValues) {
            $con->query('DELETE FROM ' . q($table) . ' WHERE ' . $pkWhere($pkValues));
            $applied['delete'] += $con->affected_rows;
        }

        foreach ($c['updates'] as $row) {
            $con->query('INSERT INTO ' . q($table) . " ({$cols}) VALUES (" . implode(', ', array_map($val, $row)) . ") ON DUPLICATE KEY UPDATE {$setList}");
            $applied['update']++;
        }

        foreach ($c['inserts'] as $row) {
            try {
                $con->query('INSERT INTO ' . q($table) . " ({$cols}) VALUES (" . implode(', ', array_map($val, $row)) . ')');
                $applied['insert']++;
            } catch (mysqli_sql_exception $e) {
                if ($e->getCode() !== 1062) {
                    throw $e;
                }
                $assoc = array_combine($c['cols'], $row);
                $pk    = [];
                foreach ($c['pk'] as $col) {
                    $pk[] = "{$col}={$assoc[$col]}";
                }
                $conflicts[] = "{$table}(" . implode(',', $pk) . ')';
            }
        }
    }
    $con->commit();
} catch (mysqli_sql_exception $e) {
    $con->rollback();
    fail(500, 'Apply failed, nothing changed: ' . $e->getMessage());
}
$con->close();

echo "Applied {$applied['insert']} insert, {$applied['update']} update, {$applied['delete']} delete";
if ($conflicts) {
    echo '. CONFLICT (key already used on live, live row kept, local row NOT sent): ' . implode(' ', $conflicts);
}
