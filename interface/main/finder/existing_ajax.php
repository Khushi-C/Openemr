<?php
require_once("../../globals.php");
require_once($GLOBALS['srcdir'] . "/sql.inc");

use OpenEMR\Common\Acl\AclMain;

header('Content-Type: application/json; charset=utf-8');
ini_set('display_errors', '0');
error_reporting(0);

// ACL check (still protected)
if (!AclMain::aclCheckCore('patients', 'demo')) {
    http_response_code(403);
    echo json_encode(["error" => "Unauthorized"]);
    exit;
}

$draw   = (int)($_POST['draw'] ?? 0);
$start  = max(0, (int)($_POST['start'] ?? 0));
$length = (int)($_POST['length'] ?? 25);
if ($length < 1 || $length > 200) $length = 25;

$search = trim($_POST['search']['value'] ?? '');

$orderCol = (int)($_POST['order'][0]['column'] ?? 0);
$orderDir = strtolower($_POST['order'][0]['dir'] ?? 'desc') === 'asc' ? 'ASC' : 'DESC';

$colMap = [
    0 => 'pd.pid',
    1 => 'pd.lname',
    2 => 'pd.DOB',
    3 => 'pd.phone_cell'
];
$orderBy = $colMap[$orderCol] ?? 'pd.pid';

$where = " WHERE 1=1 ";
$params = [];

if ($search !== '') {
    $where .= " AND (
        pd.fname LIKE ? OR
        pd.lname LIKE ? OR
        pd.phone_cell LIKE ? OR
        pd.DOB LIKE ? OR
        CAST(pd.pid AS CHAR) LIKE ?
    )";
    $like = "%" . $search . "%";
    $params = [$like, $like, $like, $like, $like];
}

// totals
$totalRow = sqlQuery("SELECT COUNT(*) AS cnt FROM patient_data");
$recordsTotal = (int)($totalRow['cnt'] ?? 0);

$filteredRow = sqlQuery("SELECT COUNT(*) AS cnt FROM patient_data pd $where", $params);
$recordsFiltered = (int)($filteredRow['cnt'] ?? 0);

// rows
$sql = "
    SELECT pd.pid, pd.fname, pd.lname, pd.DOB, pd.phone_cell
    FROM patient_data pd
    $where
    ORDER BY $orderBy $orderDir
    LIMIT ? OFFSET ?
";
$params2 = array_merge($params, [$length, $start]);

$res = sqlStatement($sql, $params2);

$data = [];
while ($row = sqlFetchArray($res)) {
    $data[] = [
        'pid' => (int)$row['pid'],
        'name' => trim(($row['lname'] ?? '') . ', ' . ($row['fname'] ?? '')),
        'dob' => $row['DOB'] ?? '',
        'mobile' => $row['phone_cell'] ?? ''
    ];
}

echo json_encode([
    'draw' => $draw,
    'recordsTotal' => $recordsTotal,
    'recordsFiltered' => $recordsFiltered,
    'data' => $data
]);
exit;
