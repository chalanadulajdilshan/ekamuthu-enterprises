<?php
/**
 * Equipment (item-wise) Stock Movement Report.
 *
 * For a period (from - to) per equipment:
 *   OUT      = qty rented out (equipment_rent_items.rental_date in the period)
 *   IN       = qty returned   (equipment_rent_returns.return_date in the period)
 *   Now out  = qty still with customers (rented - returned, not cancelled)
 *   In yard  = total qty - now out
 *   Max / avg days out for what is still out, last OUT / IN date and idle days.
 *
 * action=list    -> all rows + summary totals
 * action=details -> rent lines of one equipment (in the period, or still out)
 */
include '../../class/include.php';
header('Content-Type: application/json; charset=UTF-8');

$db = Database::getInstance();
$con = $db->DB_CON;

$validDate = function ($d) {
    return is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && strtotime($d) !== false;
};
$from = $validDate($_POST['from_date'] ?? '') ? $_POST['from_date'] : date('Y-m-d', strtotime('-29 days'));
$to = $validDate($_POST['to_date'] ?? '') ? $_POST['to_date'] : date('Y-m-d');
if ($from > $to) {
    [$from, $to] = [$to, $from];
}
$today = date('Y-m-d');
$action = $_POST['action'] ?? 'list';

// Rent lines that count (bill and line not cancelled)
$activeLine = "COALESCE(eri.is_cancelled, 0) = 0 AND COALESCE(er.is_cancelled, 0) = 0";

if ($action === 'list') {
    $categoryId = (int) ($_POST['category_id'] ?? 0);
    $show = $_POST['show'] ?? 'all';
    $search = mysqli_real_escape_string($con, trim($_POST['search'] ?? ''));

    $where = "WHERE 1=1";
    if ($categoryId > 0) {
        $where .= " AND e.category = $categoryId";
    }
    if ($search !== '') {
        $where .= " AND (e.code LIKE '%$search%' OR e.item_name LIKE '%$search%')";
    }

    $sql = "SELECT e.id, e.code, e.item_name, e.quantity AS total_qty, e.no_sub_items, c.name AS category,
                COALESCE(o.out_qty, 0) AS out_qty, COALESCE(o.out_bills, 0) AS out_bills,
                COALESCE(r.in_qty, 0) AS in_qty,
                COALESCE(p.now_out, 0) AS now_out, p.oldest_out, p.avg_days_out,
                lo.last_out, li.last_in
            FROM equipment e
            LEFT JOIN equipment_category c ON c.id = e.category
            LEFT JOIN (
                SELECT eri.equipment_id, SUM(eri.quantity) AS out_qty, COUNT(DISTINCT eri.rent_id) AS out_bills
                FROM equipment_rent_items eri
                JOIN equipment_rent er ON er.id = eri.rent_id
                WHERE eri.rental_date BETWEEN '$from' AND '$to' AND $activeLine
                GROUP BY eri.equipment_id
            ) o ON o.equipment_id = e.id
            LEFT JOIN (
                SELECT eri.equipment_id, SUM(rr.return_qty) AS in_qty
                FROM equipment_rent_returns rr
                JOIN equipment_rent_items eri ON eri.id = rr.rent_item_id
                JOIN equipment_rent er ON er.id = eri.rent_id
                WHERE rr.return_date BETWEEN '$from' AND '$to' AND $activeLine
                GROUP BY eri.equipment_id
            ) r ON r.equipment_id = e.id
            LEFT JOIN (
                SELECT x.equipment_id, SUM(x.pending) AS now_out, MIN(x.rental_date) AS oldest_out,
                       ROUND(SUM(x.pending * DATEDIFF('$today', x.rental_date)) / SUM(x.pending), 1) AS avg_days_out
                FROM (
                    SELECT eri.equipment_id, eri.rental_date,
                           eri.quantity - COALESCE(ret.q, 0) AS pending
                    FROM equipment_rent_items eri
                    JOIN equipment_rent er ON er.id = eri.rent_id
                    LEFT JOIN (SELECT rent_item_id, SUM(return_qty) AS q FROM equipment_rent_returns GROUP BY rent_item_id) ret
                           ON ret.rent_item_id = eri.id
                    WHERE eri.status = 'rented' AND $activeLine
                ) x
                WHERE x.pending > 0
                GROUP BY x.equipment_id
            ) p ON p.equipment_id = e.id
            LEFT JOIN (
                SELECT eri.equipment_id, MAX(eri.rental_date) AS last_out
                FROM equipment_rent_items eri
                JOIN equipment_rent er ON er.id = eri.rent_id
                WHERE eri.rental_date <= '$to' AND $activeLine
                GROUP BY eri.equipment_id
            ) lo ON lo.equipment_id = e.id
            LEFT JOIN (
                SELECT eri.equipment_id, MAX(rr.return_date) AS last_in
                FROM equipment_rent_returns rr
                JOIN equipment_rent_items eri ON eri.id = rr.rent_item_id
                JOIN equipment_rent er ON er.id = eri.rent_id
                WHERE rr.return_date <= '$to' AND $activeLine
                GROUP BY eri.equipment_id
            ) li ON li.equipment_id = e.id
            $where
            ORDER BY out_qty DESC, e.code ASC";

    $result = $db->readQuery($sql);
    if (!$result) {
        echo json_encode(['status' => 'error', 'message' => 'Query failed: ' . mysqli_error($con)]);
        exit;
    }

    $rows = [];
    $totals = ['items' => 0, 'out_qty' => 0, 'in_qty' => 0, 'now_out' => 0, 'in_yard' => 0, 'moved' => 0, 'idle' => 0];
    $toTs = strtotime($to);
    $todayTs = strtotime($today);

    while ($row = mysqli_fetch_assoc($result)) {
        $total = (float) $row['total_qty'];
        $out = (float) $row['out_qty'];
        $in = (float) $row['in_qty'];
        $nowOut = (float) $row['now_out'];
        $inYard = max(0, $total - $nowOut);
        $moved = ($out > 0 || $in > 0);

        $last = max((string) $row['last_out'], (string) $row['last_in']);
        $lastType = $last === '' ? null : ($last === (string) $row['last_in'] ? 'IN' : 'OUT');
        $idleDays = $last === '' ? null : (int) floor(($toTs - strtotime($last)) / 86400);

        if ($nowOut <= 0) {
            $status = 'in';
        } elseif ($inYard <= 0) {
            $status = 'out';
        } else {
            $status = 'partial';
        }

        $totals['items']++;
        $totals['out_qty'] += $out;
        $totals['in_qty'] += $in;
        $totals['now_out'] += $nowOut;
        $totals['in_yard'] += $inYard;
        $totals[$moved ? 'moved' : 'idle']++;

        $keep = true;
        switch ($show) {
            case 'moved': $keep = $moved; break;
            case 'out': $keep = $out > 0; break;
            case 'in': $keep = $in > 0; break;
            case 'now_out': $keep = $nowOut > 0; break;
            case 'idle': $keep = !$moved; break;
        }
        if (!$keep) {
            continue;
        }

        $rows[] = [
            'id' => (int) $row['id'],
            'code' => $row['code'],
            'item_name' => $row['item_name'],
            'category' => $row['category'] ?? '-',
            'total_qty' => $total,
            'out_qty' => $out,
            'out_bills' => (int) $row['out_bills'],
            'in_qty' => $in,
            'now_out' => $nowOut,
            'in_yard' => $inYard,
            'status' => $status,
            'max_days_out' => $row['oldest_out'] ? (int) floor(($todayTs - strtotime($row['oldest_out'])) / 86400) : null,
            'avg_days_out' => $row['avg_days_out'] !== null ? (float) $row['avg_days_out'] : null,
            'last_move' => $last === '' ? null : $last,
            'last_type' => $lastType,
            'idle_days' => $idleDays,
        ];
    }

    $days = (int) floor((strtotime($to) - strtotime($from)) / 86400) + 1;
    echo json_encode(['status' => 'success', 'from' => $from, 'to' => $to, 'days' => $days, 'totals' => $totals, 'data' => $rows]);
    exit;
}

if ($action === 'details') {
    $equipmentId = (int) ($_POST['equipment_id'] ?? 0);

    // Lines rented in the period, returned in the period, or still out.
    $sql = "SELECT eri.id, er.id AS rent_id, er.bill_number, eri.rental_date, eri.quantity,
                CAST(CONCAT(COALESCE(cm.code, ''), ' - ', COALESCE(cm.name, '')) AS CHAR) AS customer_name,
                cm.mobile_number, se.code AS sub_code,
                COALESCE(ret.q, 0) AS returned_qty, ret.last_return,
                COALESCE(retp.q, 0) AS returned_in_period
            FROM equipment_rent_items eri
            JOIN equipment_rent er ON er.id = eri.rent_id
            LEFT JOIN customer_master cm ON cm.id = er.customer_id
            LEFT JOIN sub_equipment se ON se.id = eri.sub_equipment_id
            LEFT JOIN (SELECT rent_item_id, SUM(return_qty) AS q, MAX(return_date) AS last_return
                       FROM equipment_rent_returns GROUP BY rent_item_id) ret ON ret.rent_item_id = eri.id
            LEFT JOIN (SELECT rent_item_id, SUM(return_qty) AS q FROM equipment_rent_returns
                       WHERE return_date BETWEEN '$from' AND '$to' GROUP BY rent_item_id) retp ON retp.rent_item_id = eri.id
            WHERE eri.equipment_id = $equipmentId AND $activeLine
              AND (eri.rental_date BETWEEN '$from' AND '$to'
                   OR retp.q > 0
                   OR (eri.status = 'rented' AND eri.quantity - COALESCE(ret.q, 0) > 0))
            ORDER BY eri.rental_date DESC, eri.id DESC";

    $result = $db->readQuery($sql);
    if (!$result) {
        echo json_encode(['status' => 'error', 'message' => 'Query failed: ' . mysqli_error($con)]);
        exit;
    }

    $rows = [];
    while ($row = mysqli_fetch_assoc($result)) {
        $qty = (float) $row['quantity'];
        $returned = (float) $row['returned_qty'];
        $pending = max(0, $qty - $returned);
        $endDate = $pending > 0 ? $today : ($row['last_return'] ?: $today);
        $rows[] = [
            'rent_id' => (int) $row['rent_id'],
            'bill_number' => $row['bill_number'],
            'customer' => trim($row['customer_name'], ' -'),
            'mobile' => $row['mobile_number'],
            'sub_code' => $row['sub_code'],
            'rental_date' => $row['rental_date'],
            'qty' => $qty,
            'returned' => $returned,
            'pending' => $pending,
            'last_return' => $row['last_return'],
            'days_out' => (int) floor((strtotime($endDate) - strtotime($row['rental_date'])) / 86400),
            'state' => $pending > 0 ? ($returned > 0 ? 'Partly returned' : 'Out') : 'Returned',
        ];
    }

    echo json_encode(['status' => 'success', 'data' => $rows]);
    exit;
}

echo json_encode(['status' => 'error', 'message' => 'Invalid action']);
