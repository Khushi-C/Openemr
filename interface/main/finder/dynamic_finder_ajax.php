<?php
/**
 * Dynamic Finder AJAX Handler
 *
 * @package   OpenEMR
 * @link      http://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2018 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once("../../globals.php");
require_once("$srcdir/patient.inc");
require_once("$srcdir/options.inc.php");
require_once("$srcdir/formatting.inc.php");

use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;

// Helper function for filtering dates
function dateSearch($sSearch) {
    // Handle MMDDYYYY format (e.g., "05151990" for May 15, 1990)
    if (preg_match('/^\d{8}$/', $sSearch)) {
        $month = substr($sSearch, 0, 2);
        $day = substr($sSearch, 2, 2);
        $year = substr($sSearch, 4, 4);
        return "$year-$month-$day";
    }
    
    // Handle MMDDYY format (e.g., "051590" for May 15, 1990)
    if (preg_match('/^\d{6}$/', $sSearch)) {
        $month = substr($sSearch, 0, 2);
        $day = substr($sSearch, 2, 2);
        $year = '19' . substr($sSearch, 4, 2);
        return "$year-$month-$day";
    }
    
    // Handle full DOB search (e.g., "1990-05-15" or "05/15/1990")
    if (preg_match('/^\d{4}-\d{1,2}-\d{1,2}$/', $sSearch)) {
        return $sSearch;
    }
    
    if (preg_match('/^\d{1,2}\/\d{1,2}\/\d{4}$/', $sSearch)) {
        $parts = explode('/', $sSearch);
        $month = str_pad($parts[0], 2, '0', STR_PAD_LEFT);
        $day = str_pad($parts[1], 2, '0', STR_PAD_LEFT);
        $year = $parts[2];
        return "$year-$month-$day";
    }
    
    // If no delimiters and not 8 or 6 digits, then just search the whole date
    return "%$sSearch%";
}

// Helper function to calculate patient balance
function calculatePatientBalance($pid) {
    // Calculate balance for this patient using comprehensive calculation
    // Check for any charges in billing table (including clinical billing) - include unbilled charges
    $billing_charges = sqlQuery(
        "SELECT SUM(fee) AS total_charges FROM billing WHERE pid = ? AND activity = 1 AND fee > 0",
        array($pid)
    );

    // Check for any drug sales
    $drug_charges = sqlQuery(
        "SELECT SUM(fee) AS total_charges FROM drug_sales WHERE pid = ? AND fee > 0",
        array($pid)
    );

    // Check for any payments made
    $payments = sqlQuery(
        "SELECT SUM(pay_amount) AS total_payments FROM ar_activity WHERE pid = ? AND deleted IS NULL AND pay_amount > 0",
        array($pid)
    );

    // Calculate total outstanding balance with explicit type casting and null handling
    $billing_total = 0.0;
    if (is_array($billing_charges) && isset($billing_charges['total_charges']) && $billing_charges['total_charges'] !== null && $billing_charges['total_charges'] !== '') {
        $billing_total = floatval($billing_charges['total_charges']);
    }

    $drug_total = 0.0;
    if (is_array($drug_charges) && isset($drug_charges['total_charges']) && $drug_charges['total_charges'] !== null && $drug_charges['total_charges'] !== '') {
        $drug_total = floatval($drug_charges['total_charges']);
    }

    $payment_total = 0.0;
    if (is_array($payments) && isset($payments['total_payments']) && $payments['total_payments'] !== null && $payments['total_payments'] !== '') {
        $payment_total = floatval($payments['total_payments']);
    }

    $total_charges = $billing_total + $drug_total;
    $calculated_balance = $total_charges - $payment_total;

    // Ensure balance is not negative
    if ($calculated_balance < 0) {
        $calculated_balance = 0;
    }
    
    return $calculated_balance;
}

// Ensure this isn't called directly
if (!CsrfUtils::verifyCsrfToken($_GET['csrf_token_form'])) {
    CsrfUtils::csrfNotVerified();
}

// Check if the user is authorized
if (!AclMain::aclCheckCore('patients', 'demo')) {
    header("HTTP/1.0 403 Forbidden");
    echo "Access Denied";
    exit;
}

// Get search term
$searchTerm = isset($_GET['sSearch']) ? trim($_GET['sSearch']) : '';
$start = isset($_GET['iDisplayStart']) ? intval($_GET['iDisplayStart']) : 0;
$length = isset($_GET['iDisplayLength']) ? intval($_GET['iDisplayLength']) : 10;

// Build facility filter
$facilityFilter = "";
$facilityParams = array();

if (!empty($GLOBALS['restrict_user_facility'])) {
    // Get user's accessible facilities
    $userFacilities = array();
    $facilityQuery = "SELECT DISTINCT facility_id FROM users_facility WHERE tablename = 'users' AND table_id = ?";
    $facilityResult = sqlStatement($facilityQuery, array($_SESSION['authUserID']));
    
    while ($facilityRow = sqlFetchArray($facilityResult)) {
        $userFacilities[] = $facilityRow['facility_id'];
    }
    
    // If no facilities found, use user's default facility
    if (empty($userFacilities)) {
        $userQuery = "SELECT facility_id FROM users WHERE id = ?";
        $userResult = sqlQuery($userQuery, array($_SESSION['authUserID']));
        
        if ($userResult) {
            $userData = null;
            if (is_object($userResult) && method_exists($userResult, 'FetchRow')) {
                $userData = $userResult->FetchRow();
            } elseif (is_array($userResult)) {
                $userData = $userResult;
            }
            
            if ($userData && !empty($userData['facility_id'])) {
                $userFacilities[] = $userData['facility_id'];
            }
        }
    }
    
    // Build facility filter
    if (!empty($userFacilities)) {
        $facilityPlaceholders = implode(',', array_fill(0, count($userFacilities), '?'));
        $facilityFilter = " AND facility_id IN ($facilityPlaceholders)";
        $facilityParams = $userFacilities;
    }
}

// Simple search query
if (!empty($searchTerm)) {
    // Search in multiple fields
    $query = "SELECT pid, lname, fname, mname, phone_cell, phone_home, pubpid, DOB 
              FROM patient_data 
              WHERE (lname LIKE ? 
                 OR fname LIKE ? 
                 OR mname LIKE ? 
                 OR phone_cell LIKE ? 
                 OR phone_home LIKE ? 
                 OR pubpid LIKE ? 
                 OR DOB LIKE ?)
              $facilityFilter
              ORDER BY lname, fname 
              LIMIT ?, ?";
    
    $searchPattern = "%$searchTerm%";
    $dobPattern = dateSearch($searchTerm);
    
    $params = array_merge(
        array(
            $searchPattern, // lname
            $searchPattern, // fname  
            $searchPattern, // mname
            $searchPattern, // phone_cell
            $searchPattern, // phone_home
            $searchPattern, // pubpid
            $dobPattern     // DOB
        ),
        $facilityParams,
        array(
            $start,         // LIMIT start
            $length         // LIMIT length
        )
    );
    

    
    $res = sqlStatement($query, $params);
    
    // Count total matching records
    $countQuery = "SELECT COUNT(*) as total 
                   FROM patient_data 
                   WHERE (lname LIKE ? 
                      OR fname LIKE ? 
                      OR mname LIKE ? 
                      OR phone_cell LIKE ? 
                      OR phone_home LIKE ? 
                      OR pubpid LIKE ? 
                      OR DOB LIKE ?)
                   $facilityFilter";
    
    $countParams = array_merge(
        array(
            $searchPattern, // lname
            $searchPattern, // fname  
            $searchPattern, // mname
            $searchPattern, // phone_cell
            $searchPattern, // phone_home
            $searchPattern, // pubpid
            $dobPattern     // DOB
        ),
        $facilityParams
    );
    
    $countRes = sqlStatement($countQuery, $countParams);
    $totalRecords = sqlFetchArray($countRes)['total'];
    
} else {
    // No search - get all records
    $whereClause = !empty($facilityFilter) ? "WHERE 1=1 $facilityFilter" : "";
    
    $query = "SELECT pid, lname, fname, mname, phone_cell, phone_home, pubpid, DOB 
              FROM patient_data 
              $whereClause
              ORDER BY lname, fname 
              LIMIT ?, ?";
    
    $params = array_merge($facilityParams, array($start, $length));
    

    
    $res = sqlStatement($query, $params);
    
    // Count total records
    $countQuery = "SELECT COUNT(*) as total FROM patient_data $whereClause";
    $countRes = sqlStatement($countQuery, $facilityParams);
    $totalRecords = sqlFetchArray($countRes)['total'];
}

// Build response data
$data = array();
$rowCount = 0;

while ($row = sqlFetchArray($res)) {
    $rowCount++;
    
    // Build the row data in the format expected by DataTables
    $arow = array();
    
    // Add each column in the order expected by the frontend
    // The frontend expects: name, phone_cell, DOB, pid, balance, pay_now
    
    // Name column (will be rendered by wrapInLink)
    $name = $row['lname'];
    if ($name && $row['fname']) {
        $name .= ', ';
    }
    if ($row['fname']) {
        $name .= $row['fname'];
    }
    if ($row['mname']) {
        $name .= ' ' . $row['mname'];
    }
    $arow[] = $name;
    
    // Phone column
    $phone = !empty($row['phone_cell']) ? $row['phone_cell'] : $row['phone_home'];
    $arow[] = $phone;
    
    // DOB column
    $dob = $row['DOB'] ? date('m/d/Y', strtotime($row['DOB'])) : '';
    $arow[] = $dob;
    
    // PID column
    $arow[] = $row['pid'];
    
    // Balance column (calculate actual balance)
    $balance = calculatePatientBalance($row['pid']);
    $arow[] = $balance;
    
    // Pay Now column (will be rendered by formatPayNow)
    $arow[] = $row['pid'] . '|' . $balance; // Pass PID and balance to formatPayNow function
    
    // Add DataTables row properties
    $arow['DT_RowId'] = 'pid_' . $row['pid'];
    
    $data[] = $arow;
}



// Return JSON response
$response = array(
    'sEcho' => isset($_GET['sEcho']) ? intval($_GET['sEcho']) : 1,
    'iTotalRecords' => $totalRecords,
    'iTotalDisplayRecords' => $totalRecords,
    'aaData' => $data
);

header('Content-Type: application/json');
echo json_encode($response);
exit;
?>
