<?php
// Shared by sync-upload.php, sync-status.php (live) and ajax/php/sync-status.php (local dashboard).

// Base tables of the connected DB.
// Returns [tables, skipped]: tables = [name => ['pk' => [...], 'cols' => [...]]] (only tables with a primary key),
// skipped = names of tables without a primary key (they cannot be matched row by row, so they are not synced).
function syncTables(mysqli $con)
{
    $tables = [];
    $res = $con->query("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE' ORDER BY table_name");
    while ($r = $res->fetch_row()) {
        $tables[$r[0]] = ['pk' => [], 'cols' => []];
    }
    $res = $con->query("SELECT table_name, column_name, extra FROM information_schema.columns WHERE table_schema = DATABASE() ORDER BY table_name, ordinal_position");
    while ($r = $res->fetch_row()) {
        if (isset($tables[$r[0]]) && stripos($r[2], 'GENERATED') === false) {
            $tables[$r[0]]['cols'][] = $r[1];
        }
    }
    $res = $con->query("SELECT table_name, column_name FROM information_schema.key_column_usage WHERE table_schema = DATABASE() AND constraint_name = 'PRIMARY' ORDER BY table_name, ordinal_position");
    while ($r = $res->fetch_row()) {
        if (isset($tables[$r[0]])) {
            $tables[$r[0]]['pk'][] = $r[1];
        }
    }
    $skipped = [];
    foreach ($tables as $name => $t) {
        if (!$t['pk']) {
            $skipped[] = $name;
            unset($tables[$name]);
        }
    }
    return [$tables, $skipped];
}

function syncQuoteName($name)
{
    return '`' . str_replace('`', '``', $name) . '`';
}

// Row count and a data checksum per synced table, computed inside MySQL so it is fast and
// gives the same result on local and live when the data is the same.
// Columns are hashed in name order, so a different column order on live does not matter.
// The connection must use time_zone '+00:00' (TIMESTAMP values) and utf8mb4.
function syncChecksums(mysqli $con)
{
    list($tables, $skipped) = syncTables($con);
    $out = [];
    foreach ($tables as $name => $t) {
        $cols = $t['cols'];
        sort($cols, SORT_STRING);
        $parts = array_map(function ($c) { return 'IFNULL(' . syncQuoteName($c) . ', 0x00)'; }, $cols);
        $sql = 'SELECT COUNT(*), LPAD(HEX(BIT_XOR(CAST(CONV(SUBSTRING(MD5(CONCAT_WS(0x1f, ' . implode(', ', $parts) . ')), 1, 16), 16, 10) AS UNSIGNED))), 16, \'0\') FROM ' . syncQuoteName($name);
        $r = $con->query($sql)->fetch_row();
        $out[$name] = [
            'rows' => (int) $r[0],
            'hash' => $r[1],
            'cols' => md5(implode(',', $cols)),
        ];
    }
    return ['tables' => $out, 'skipped' => $skipped];
}
