<?php
/**
 * Enhanced DCR (Daily Collection Report) System - Fully Dynamic POS Integration
 * 
 * Complete integration with POS system including:
 * - All transaction types (purchase, dispense, administer, transfers, refunds, switches)
 * - Marketplace vs Administered medicine breakdown
 * - Individual medicine-level statistics
 * - Credit transfers and refunds
 * - Date range reporting (daily, weekly, monthly, yearly)
 * - Facility-specific and comparison reports
 * - Real-time revenue and patient tracking
 * 
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once("../globals.php");
require_once("../../library/patient.inc");
require_once("../../library/options.inc.php");

use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Core\Header;

// Check if user has access
if (!AclMain::aclCheckCore('acct', 'rep_a')) {
    echo "<div class='alert alert-danger'>Access Denied. Accounting reports access required.</div>";
    exit;
}

// CSRF protection
if (!empty($_POST)) {
    if (!CsrfUtils::verifyCsrfToken($_POST["csrf_token_form"])) {
        CsrfUtils::csrfNotVerified();
    }
}

// Get report parameters
$form_date = $_POST['form_date'] ?? date('Y-m-d');
$form_to_date = $_POST['form_to_date'] ?? date('Y-m-d');
$form_facility = $_POST['form_facility'] ?? '';
$form_report_type = $_POST['form_report_type'] ?? 'daily';
$form_medicine = $_POST['form_medicine'] ?? '';
$form_payment_method = $_POST['form_payment_method'] ?? '';
$form_export = $_POST['form_export'] ?? '';
$form_month = $_POST['form_month'] ?? '';

if ($form_report_type === 'monthly') {
    if (empty($form_month)) {
        $form_month = date('Y-m');
    }
    $month_obj = DateTime::createFromFormat('Y-m', $form_month);
    if ($month_obj instanceof DateTime) {
        $first_day = (clone $month_obj)->setDate((int)$month_obj->format('Y'), (int)$month_obj->format('m'), 1);
        $last_day = (clone $first_day)->modify('last day of this month');
        $form_date = $first_day->format('Y-m-d');
        $form_to_date = $last_day->format('Y-m-d');
    }
}

// Parse dates
$date_obj = DateTime::createFromFormat('Y-m-d', $form_date);
$to_date_obj = DateTime::createFromFormat('Y-m-d', $form_to_date);

if (!$date_obj) {
    $date_obj = new DateTime();
    $form_date = $date_obj->format('Y-m-d');
}
if (!$to_date_obj) {
    $to_date_obj = new DateTime();
    $form_to_date = $to_date_obj->format('Y-m-d');
}

$date_formatted = $date_obj->format('m/d/Y');
$to_date_formatted = $to_date_obj->format('m/d/Y');
$day_of_week = $date_obj->format('D');
$month_year = $date_obj->format('F Y');
if ($form_report_type === 'monthly' && !empty($form_month)) {
    $month_obj_display = DateTime::createFromFormat('Y-m', $form_month);
    if ($month_obj_display instanceof DateTime) {
        $month_year = $month_obj_display->format('F Y');
    }
}

/**
 * Get comprehensive POS transaction data for date range
 */
function getComprehensivePOSData($start_date, $end_date, $facility_id = '') {
    $data = [
        // Revenue tracking
        'total_revenue' => 0,
        'purchase_revenue' => 0,
        'dispense_revenue' => 0,
        'administer_revenue' => 0,
        'external_payment_revenue' => 0,
        'refunds_total' => 0,
        'credits_transferred' => 0,
        'net_revenue' => 0,
        
        // Transaction counts
        'transaction_counts' => [
            'purchase' => 0,
            'dispense' => 0,
            'administer' => 0,
            'medicine_switch' => 0,
            'refund' => 0,
            'credit_transfer' => 0,
            'external_payment' => 0
        ],
        
        // Payment method breakdown
        'payment_methods' => [],
        
        // Patient tracking
        'unique_patients' => [],
        'new_patients' => 0,
        'returning_patients' => 0,
        'patient_rows' => [],
        
        // Medicine breakdown (by individual medicine)
        'medicines' => [],
        
        // Category breakdown
        'categories' => [],

        // Detailed per-patient metrics and summary breakdowns
        'breakdown' => initializeBreakdownStructure(),
        
        // Transaction details
        'transactions' => [],
        
        // Marketplace vs Administered
        'marketplace_quantity' => 0,
        'administered_quantity' => 0,
        'marketplace_revenue' => 0,
        'administered_revenue' => 0
    ];
    
    try {
        // Build facility filter
        $facility_filter = '';
        $bind_array = [$start_date, $end_date];
        
        if ($facility_id) {
            // Check if pos_transactions has facility_id column
            $check_column = "SHOW COLUMNS FROM pos_transactions LIKE 'facility_id'";
            $col_result = sqlStatement($check_column);
            if ($col_result && sqlFetchArray($col_result)) {
                $facility_filter = ' AND facility_id = ?';
                $bind_array[] = $facility_id;
            }
        }
        
        // Get all POS transactions for date range
        $query = "SELECT pt.*, 
                         p.fname, p.lname, p.DOB,
                         u.username as created_by_username
                  FROM pos_transactions pt
                  LEFT JOIN patient_data p ON pt.pid = p.pid
                  LEFT JOIN users u ON pt.user_id = u.id
                  WHERE DATE(pt.created_date) BETWEEN ? AND ?" . $facility_filter . "
                  ORDER BY pt.created_date DESC";
        
        error_log("Enhanced DCR Query: $query");
        error_log("Enhanced DCR Query Params: " . json_encode($bind_array));
        
        $result = sqlStatement($query, $bind_array);
        error_log("Enhanced DCR: Query executed, processing results...");
        
        if ($result) {
            while ($row = sqlFetchArray($result)) {
                $transaction_type = $row['transaction_type'];
                $amount = floatval($row['amount']);
                $items = json_decode($row['items'], true) ?: [];
                
                // Patient tracking
                $patient_key = $row['pid'];
                if (!isset($data['unique_patients'][$patient_key])) {
                    $patient_name = trim(($row['fname'] ?? '') . ' ' . ($row['lname'] ?? ''));
                    $data['unique_patients'][$patient_key] = [
                        'pid' => $row['pid'],
                        'name' => $patient_name ?: 'Unknown',
                        'dob' => $row['DOB'] ?? '',
                        'total_spent' => 0,
                        'transactions' => 0,
                        'first_visit' => $row['created_date'],
                        'first_visit_timestamp' => strtotime($row['created_date']),
                        'is_new' => false,
                        'order_number' => 0,  // Will be assigned after all data is collected
                        'details' => initializePatientDetails()
                    ];
                    
                    // Check if new patient
                    $is_new = isNewPatient($row['pid'], $start_date);
                    $data['unique_patients'][$patient_key]['is_new'] = $is_new;
                    if ($is_new) {
                        $data['new_patients']++;
                    } else {
                        $data['returning_patients']++;
                    }
                } else {
                    // Update first_visit if this transaction is earlier
                    $current_timestamp = strtotime($row['created_date']);
                    if ($current_timestamp < $data['unique_patients'][$patient_key]['first_visit_timestamp']) {
                        $data['unique_patients'][$patient_key]['first_visit'] = $row['created_date'];
                        $data['unique_patients'][$patient_key]['first_visit_timestamp'] = $current_timestamp;
                    }
                }
                
               $patient_ref =& $data['unique_patients'][$patient_key];

// Ensure details exists first
if (!isset($patient_ref['details']) || !is_array($patient_ref['details'])) {
    $patient_ref['details'] = initializePatientDetails();
}

// Set visit_type strictly from DB (no previous logic)
// Ensure details exists
if (!isset($patient_ref['details']) || !is_array($patient_ref['details'])) {
    $patient_ref['details'] = initializePatientDetails();
}

// Lock visit_type to the MOST RECENT transaction for that patient (query is DESC)
if (empty($patient_ref['details']['__visit_type_set'])) {
    $patient_ref['details']['visit_type'] = $row['visit_type'] ?? '-';
    $patient_ref['details']['__visit_type_set'] = 1;
}
// Capture price override notes
if (!empty($row['price_override_notes'])) {
    $note = trim((string)$row['price_override_notes']);
    if ($note !== '') {
        if (empty($patient_ref['details']['price_override_notes'])) {
            $patient_ref['details']['price_override_notes'] = $note;
        } else {
            $patient_ref['details']['price_override_notes'] .= ' | ' . $note;
        }
    }
}
                
                // Only add to total_spent if it's not a refund or transfer (to match total_revenue calculation)
                if (!in_array($transaction_type, ['credit_for_remaining', 'transfer_out'])) {
                    $patient_ref['total_spent'] += $amount;
                }
                $patient_ref['transactions']++;
                
                if (is_array($items)) {
                    foreach ($items as $item) {
                        updatePatientDetails($patient_ref, $item);
                    }
                }
                
                // Track payment method
                $payment_method = $row['payment_method'] ?? 'N/A';
                if (!empty($payment_method) && $payment_method != 'NULL' && $amount > 0) {
                    if (!isset($data['payment_methods'][$payment_method])) {
                        $data['payment_methods'][$payment_method] = [
                            'name' => $payment_method,
                            'total_revenue' => 0,
                            'transaction_count' => 0
                        ];
                    }
                    $data['payment_methods'][$payment_method]['total_revenue'] += $amount;
                    $data['payment_methods'][$payment_method]['transaction_count']++;
                                                                                                                    
                    // Track payment method per patient for breakdown
                    if (!isset($patient_ref['payment_methods'])) {
                        $patient_ref['payment_methods'] = [];
                    }
                    if (!isset($patient_ref['payment_methods'][$payment_method])) {
                        $patient_ref['payment_methods'][$payment_method] = 0;
                    }
                    $patient_ref['payment_methods'][$payment_method] += $amount;
                }
                
                // Process based on transaction type
                switch ($transaction_type) {
                    case 'purchase':
                    case 'purchase_and_dispens':
                    case 'purchase_and_alterna':
                        $data['purchase_revenue'] += $amount;
                        $data['transaction_counts']['purchase']++;
                        
                        // Process items
                        foreach ($items as $item) {
                            processMedicineItem($data, $item, $row, 'purchase');
                        }
                        break;
                        
                    case 'dispense':
                        $data['dispense_revenue'] += $amount;
                        $data['transaction_counts']['dispense']++;
                        
                        foreach ($items as $item) {
                            processMedicineItem($data, $item, $row, 'dispense');
                        }
                        break;
                        
                    case 'administer':
                        $data['administer_revenue'] += $amount;
                        $data['transaction_counts']['administer']++;
                        
                        foreach ($items as $item) {
                            processMedicineItem($data, $item, $row, 'administer');
                        }
                        break;
                        
                    case 'external_payment':
                        $data['external_payment_revenue'] += $amount;
                        $data['transaction_counts']['external_payment']++;
                        
                        // Process items for external payments (they also have medicine data)
                        foreach ($items as $item) {
                            processMedicineItem($data, $item, $row, 'external_payment');
                        }
                        break;
                        
                    case 'medicine_switch':
                        $data['transaction_counts']['medicine_switch']++;
                        // Medicine switches tracked separately
                        break;
                        
                    case 'credit_payment':
                    case 'transfer_in':
                    case 'transfer_out':
                        $data['credits_transferred'] += abs($amount);
                        $data['transaction_counts']['credit_transfer']++;
                        // Track credit per patient (positive for transfer_in, negative for transfer_out)
                        if (isset($patient_ref)) {
                            if (!isset($patient_ref['details'])) {
                                $patient_ref['details'] = initializePatientDetails();
                            }
                            if ($transaction_type === 'transfer_in' || $transaction_type === 'credit_payment') {
                                $patient_ref['details']['credit_amount'] = ($patient_ref['details']['credit_amount'] ?? 0) + abs($amount);
                            }
                        }
                        
                        // Process items if any
                        if (is_array($items) && !empty($items)) {
                            foreach ($items as $item) {
                                processMedicineItem($data, $item, $row, 'credit_transfer');
                            }
                        }
                        break;
                        
                    case 'credit_for_remaining':
                        $data['refunds_total'] += abs($amount);
                        $data['transaction_counts']['refund']++;
                        // Track refund per patient
                        if (isset($patient_ref)) {
                            if (!isset($patient_ref['details'])) {
                                $patient_ref['details'] = initializePatientDetails();
                            }
                            $patient_ref['details']['refund_amount'] = ($patient_ref['details']['refund_amount'] ?? 0) + abs($amount);
                        }
                        break;
                }
                
                // Add to transactions list
                $data['transactions'][] = [
                    'id' => $row['id'],
                    'pid' => $row['pid'],
                    'patient_name' => $data['unique_patients'][$patient_key]['name'],
                    'receipt_number' => $row['receipt_number'],
                    'transaction_type' => $transaction_type,
                    'payment_method' => $row['payment_method'] ?? 'N/A',
                    'amount' => $amount,
                    'items' => $items,
                    'created_date' => $row['created_date'],
                    'created_by' => $row['created_by_username'] ?? 'System'
                ];
                
                // Update total revenue (excluding refunds and transfers)
                if (!in_array($transaction_type, ['credit_for_remaining', 'transfer_out'])) {
                    $data['total_revenue'] += $amount;
                }

                unset($patient_ref);
            }
        }
        
        // Calculate net revenue
        $data['net_revenue'] = $data['total_revenue'] - $data['refunds_total'];
        
        rebuildPatientSummaries($data);
        
    } catch (Exception $e) {
        error_log("Error getting comprehensive POS data: " . $e->getMessage());
    }
    
    return $data;
}

/**
 * Initialize the breakdown structure for summary statistics
 */
function initializeBreakdownStructure() {
    return [
        'sema' => [
            'new_patients' => 0,
            'follow_patients' => 0,
            'total_patients' => 0,
            'new_revenue' => 0,
            'follow_revenue' => 0,
            'total_revenue' => 0,
            'cards_sold' => 0,
            'injection_amount' => 0,  // Sema injection revenue only (not total patient revenue)
        ],
        'tirz' => [
            'new_patients' => 0,
            'follow_patients' => 0,
            'total_patients' => 0,
            'new_revenue' => 0,
            'follow_revenue' => 0,
            'total_revenue' => 0,
            'cards_sold' => 0,
        ],
        'pills' => [
            'new_patients' => 0,
            'follow_patients' => 0,
            'total_patients' => 0,
            'new_revenue' => 0,
            'follow_revenue' => 0,
            'total_revenue' => 0,
        ],
        'other' => [
            'new_patients' => 0,
            'follow_patients' => 0,
            'total_patients' => 0,
            'new_revenue' => 0,
            'follow_revenue' => 0,
            'total_revenue' => 0,
        ],
        'other_revenue' => 0,
        'total_trz_patients' => 0,
        'total_trz_revenue' => 0,
        'sema_trz_cards_sold' => 0,
        'total_revenue' => 0,
        'total_patients' => 0
    ];
}

/**
 * Initialize the per-patient detail structure
 */
function initializePatientDetails() {
    return [
        'action_code' => '',
        'ov_amount' => 0,
        'bw_amount' => 0,
        'card_punch_in_office' => 0,
        'card_punch_take_home' => 0,
        'card_punch_amount' => 0,
        'card_punch_purchased' => 0,
        'lipo_admin_count' => 0,
        'lipo_takehome_count' => 0,
        'lipo_amount' => 0,
        'lipo_purchased_count' => 0,
        'lipo_doses' => [],
        'sema_admin_count' => 0,
        'sema_takehome_count' => 0,
        'sema_amount' => 0,
        'sema_purchased_count' => 0,
        'sema_doses' => [],
        'tirz_admin_count' => 0,
        'tirz_takehome_count' => 0,
        'tirz_amount' => 0,
        'tirz_purchased_count' => 0,
        'tirz_doses' => [],
        'supplement_amount' => 0,
        'supplement_count' => 0,
        'drink_amount' => 0,
        'drink_count' => 0,
        'afterpay_fee' => 0,
        'tax_amount' => 0,
        'subtotal' => 0,
        'discount_amount' => 0,
        'refund_amount' => 0,
        'credit_amount' => 0,
        'pill_amount' => 0,
        'pill_count' => 0,
        'lab_amount' => 0,
        'lab_count' => 0,
        'total_amount' => 0,
        'primary_category' => 'other',
        'categories_involved' => [],
        'price_override_notes' => ''
    ];
}

/**
 * Determine the classification of an item based on its name
 */
function classifyItemType($item_name) {
    $normalized = strtolower($item_name ?? '');
    
    if ($normalized === '') {
        return 'other';
    }
    
    // Check OV and BW first (before pills and other items)
    // OV keywords: consult, office visit, ov, office, consultation, provider visit
    if (strpos($normalized, 'consult') !== false || strpos($normalized, 'office visit') !== false || 
        strpos($normalized, 'ov') !== false || strpos($normalized, 'office') !== false || 
        strpos($normalized, 'consultation') !== false || strpos($normalized, 'provider visit') !== false) {
        return 'ov';
    }
    // BW keywords: lab, blood, bw, blood work, laboratory
    if (strpos($normalized, 'lab') !== false || strpos($normalized, 'blood') !== false || 
        strpos($normalized, 'bw') !== false || strpos($normalized, 'blood work') !== false || 
        strpos($normalized, 'laboratory') !== false) {
        return 'bw';
    }
    
    // Then check other specific items
    if (strpos($normalized, 'afterpay') !== false) {
        return 'afterpay';
    }
    if (strpos($normalized, 'tax') !== false) {
        return 'tax';
    }
    if (strpos($normalized, 'tirz') !== false || strpos($normalized, 'tirzep') !== false) {
        return 'tirz';
    }
    if (strpos($normalized, 'sema') !== false || strpos($normalized, 'semaglutide') !== false) {
        return 'sema';
    }
    if (strpos($normalized, 'lipo') !== false || strpos($normalized, 'b12') !== false) {
        return 'lipo';
    }
    if (strpos($normalized, 'phentermine') !== false || strpos($normalized, 'bontril') !== false) {
        return 'pills';
    }
    if (strpos($normalized, 'supplement') !== false || strpos($normalized, 'bari') !== false || strpos($normalized, 'metatrim') !== false || strpos($normalized, 'lipobc') !== false) {
        return 'supplement';
    }
    if (strpos($normalized, 'shake') !== false || strpos($normalized, 'drink') !== false || strpos($normalized, 'protein') !== false) {
        return 'drink';
    }
    if (strpos($normalized, 'card') !== false && strpos($normalized, 'shot') !== false) {
        return 'card';
    }
    if (strpos($normalized, 'card') !== false) {
        return 'card';
    }
    if (strpos($normalized, 'testo') !== false || strpos($normalized, 'testosterone') !== false) {
        return 'testosterone';
    }
    
    return 'other';
}

/**
 * Attempt to extract dosage information from an item name
 */
function extractDoseFromName($item_name) {
    if (empty($item_name)) {
        return '';
    }
    
    if (preg_match('/(\d+(?:\.\d+)?)\s*mg/i', $item_name, $matches)) {
        return trim($matches[0]);
    }
    
    return '';
}

/**
 * Get tax rate from POS configuration
 */
function getTaxRate() {
    static $tax_rate = null;
    
    if ($tax_rate === null) {
        // Get tax rates from database (same as POS system)
        $res = sqlStatement(
            "SELECT option_id, title, option_value " .
            "FROM list_options WHERE list_id = 'taxrate' AND activity = 1 ORDER BY seq, title, option_id LIMIT 1"
        );
        $row = sqlFetchArray($res);
        if ($row && !empty($row['option_value'])) {
            // option_value is stored as percentage (e.g., 8.5 for 8.5%)
            $tax_rate = floatval($row['option_value']) / 100; // Convert percentage to decimal
        } else {
            // Default tax rate: 8.5% (0.085 as decimal)
            $tax_rate = 0.085;
        }
        
        // Ensure tax rate is valid (should be between 0 and 1)
        if ($tax_rate <= 0 || $tax_rate > 1) {
            $tax_rate = 0.085; // Fallback to 8.5%
        }
    }
    
    return $tax_rate;
}

/**
 * Update per-patient metrics based on a transaction item
 */
function updatePatientDetails(&$patient, $item) {
    if (!isset($patient['details'])) {
        $patient['details'] = initializePatientDetails();
    }
    
    $details =& $patient['details'];
    $type = classifyItemType($item['name'] ?? '');
    
    $quantity = intval($item['quantity'] ?? 0);
    $dispense_qty = intval($item['dispense_quantity'] ?? 0);
    $admin_qty = intval($item['administer_quantity'] ?? 0);
    
    // Fallbacks when dispense/admin quantities are absent
    if ($dispense_qty === 0 && $admin_qty === 0 && $quantity > 0) {
        $dispense_qty = $quantity;
    }
    
    $price = floatval($item['price'] ?? 0);
    $item_total = floatval($item['total'] ?? ($price * $quantity));
    $dose = extractDoseFromName($item['name'] ?? '');
    
    switch ($type) {
        case 'ov':
            $details['ov_amount'] += $item_total;
            break;
        case 'bw':
            $details['bw_amount'] += $item_total;
            $details['lab_amount'] += $item_total;
            $details['lab_count'] += $quantity;
            break;
        case 'lipo':
            $details['lipo_admin_count'] += $admin_qty;
            $details['lipo_takehome_count'] += $dispense_qty;
            $details['lipo_amount'] += $item_total;
            $details['lipo_purchased_count'] += $quantity;
            if ($dose) {
                $details['lipo_doses'][] = $dose;
            }
            $details['categories_involved']['lipo'] = true;
            break;
        case 'sema':
            $details['sema_admin_count'] += $admin_qty;
            $details['sema_takehome_count'] += $dispense_qty;
            $details['sema_amount'] += $item_total;
            $details['sema_purchased_count'] += $quantity;
            if ($dose) {
                $details['sema_doses'][] = $dose;
            }
            $details['categories_involved']['sema'] = true;
            break;
        case 'tirz':
            $details['tirz_admin_count'] += $admin_qty;
            $details['tirz_takehome_count'] += $dispense_qty;
            $details['tirz_amount'] += $item_total;
            $details['tirz_purchased_count'] += $quantity;
            if ($dose) {
                $details['tirz_doses'][] = $dose;
            }
            $details['categories_involved']['tirz'] = true;
            break;
        case 'supplement':
            $details['supplement_amount'] += $item_total;
            $details['supplement_count'] += $quantity;
            $details['categories_involved']['supplement'] = true;
            // Tax will be calculated in finalizePatientDetails on total supplement amount
            break;
        case 'drink':
            $details['drink_amount'] += $item_total;
            $details['drink_count'] += $quantity;
            $details['categories_involved']['drink'] = true;
            // Tax will be calculated in finalizePatientDetails on total drink amount
            break;
        case 'afterpay':
            $details['afterpay_fee'] += $item_total;
            break;
        case 'tax':
            $details['tax_amount'] += $item_total;
            break;
        case 'pills':
            $details['pill_amount'] += $item_total;
            $details['pill_count'] += $quantity;
            $details['categories_involved']['pills'] = true;
            $details['ov_amount'] += $item_total;
            break;
        case 'card':
            $details['card_punch_take_home'] += $dispense_qty;
            $details['card_punch_in_office'] += $admin_qty;
            $details['card_punch_amount'] += $item_total;
            $details['card_punch_purchased'] += $quantity;
            $details['categories_involved']['card'] = true;
            break;
        case 'testosterone':
            $details['categories_involved']['testosterone'] = true;
            $details['testosterone_revenue'] += $item_total;
            break;
        default:
            // Other items are still counted towards total through transactions
            break;
    }
}

/**
 * Finalize per-patient details after all transactions have been processed
 */
function finalizePatientDetails(&$patient) {
    if (!isset($patient['details'])) {
        $patient['details'] = initializePatientDetails();
    }
    
    $details =& $patient['details'];
    
    // Calculate subtotal from all item amounts (before tax and adjustments)
    $subtotal = 0;
    $subtotal += floatval($details['ov_amount'] ?? 0);
    $subtotal += floatval($details['bw_amount'] ?? 0);
    $subtotal += floatval($details['lipo_amount'] ?? 0);
    $subtotal += floatval($details['sema_amount'] ?? 0);
    $subtotal += floatval($details['tirz_amount'] ?? 0);
    $subtotal += floatval($details['testosterone_revenue'] ?? 0);
    $subtotal += floatval($details['afterpay_fee'] ?? 0);
    $subtotal += floatval($details['supplement_amount'] ?? 0);
    $subtotal += floatval($details['drink_amount'] ?? 0);
    $details['subtotal'] = $subtotal;
    
    // Calculate tax on subtotal (8.5% sales tax on all items)
    $tax_rate = getTaxRate();
    $calculated_tax = $subtotal * $tax_rate;
    $details['tax_amount'] = $calculated_tax;
    
    // Calculate adjustments (discounts, refunds, credits)
    $refunds = floatval($details['refund_amount'] ?? 0);
    $credits = floatval($details['credit_amount'] ?? 0);
    
    // Calculate discount: (Subtotal + Tax) - Refunds + Credits - Actual Total = Discount
    $expected_total = $subtotal + $calculated_tax - $refunds + $credits;
    $actual_total = floatval($patient['total_spent'] ?? 0);
    $discount = $expected_total - $actual_total;
    if ($discount > 0) {
        $details['discount_amount'] = $discount;
    } else {
        $details['discount_amount'] = 0;
    }
    
    // Total = Actual transaction total (includes all adjustments)
    // This matches what was actually collected
    $details['total_amount'] = $actual_total;
    
    // Deduplicate dose lists
    $details['sema_doses'] = array_values(array_unique(array_filter($details['sema_doses'])));
    $details['tirz_doses'] = array_values(array_unique(array_filter($details['tirz_doses'])));
    $details['lipo_doses'] = array_values(array_unique(array_filter($details['lipo_doses'])));
    
    // Determine primary category priority: SEMA > TRZ > TESTOSTERONE > Pills > Lipo > Other
    if (!empty($details['categories_involved']['sema'])) {
        $details['primary_category'] = 'sema';
    } elseif (!empty($details['categories_involved']['tirz'])) {
        $details['primary_category'] = 'tirz';
    } elseif (!empty($details['categories_involved']['testosterone'])) {
        $details['primary_category'] = 'testosterone';
    } elseif (!empty($details['categories_involved']['pills'])) {
        $details['primary_category'] = 'pills';
    } elseif (!empty($details['categories_involved']['lipo'])) {
        $details['primary_category'] = 'lipo';
    } else {
        $details['primary_category'] = 'other';
    }
    
    $received_injections = (
        $details['sema_admin_count'] + $details['sema_takehome_count'] +
        $details['tirz_admin_count'] + $details['tirz_takehome_count'] +
        $details['lipo_admin_count'] + $details['lipo_takehome_count']
    );
    
    if ($details['ov_amount'] > 0) {
        $details['action_code'] = $patient['is_new'] ? 'N' : 'F';
    } elseif ($received_injections > 0) {
        $details['action_code'] = '-';
    } else {
        $details['action_code'] = $patient['is_new'] ? 'N' : 'F';
    }
}

/**
 * Update breakdown totals based on a patient's finalized details
 */
function updateBreakdownMetrics(&$breakdown, $patient) {
    $details = $patient['details'] ?? initializePatientDetails();
    $action = $details['action_code'] ?? ($patient['is_new'] ? 'N' : 'F');
    $revenue = $details['total_amount'] ?? 0;
    $category = $details['primary_category'] ?? 'other';
    
    // Ensure totals exist
    $breakdown['total_patients']++;
    $breakdown['total_revenue'] += $revenue;
    
    switch ($category) {
        case 'sema':
            $breakdown['sema']['total_patients']++;
            $breakdown['sema']['total_revenue'] += $revenue;
            $breakdown['sema']['injection_amount'] += floatval($details['sema_amount'] ?? 0);  // Track Sema injection amount separately
            $breakdown['sema']['cards_sold'] += $details['sema_takehome_count'];
            if ($action === 'N') {
                $breakdown['sema']['new_patients']++;
                $breakdown['sema']['new_revenue'] += $revenue;
            } else {
                $breakdown['sema']['follow_patients']++;
                $breakdown['sema']['follow_revenue'] += $revenue;
            }
            break;
        case 'tirz':
            $breakdown['tirz']['total_patients']++;
            $breakdown['tirz']['total_revenue'] += $revenue;
            $breakdown['tirz']['cards_sold'] += $details['tirz_takehome_count'];
            if ($action === 'N') {
                $breakdown['tirz']['new_patients']++;
                $breakdown['tirz']['new_revenue'] += $revenue;
            } else {
                $breakdown['tirz']['follow_patients']++;
                $breakdown['tirz']['follow_revenue'] += $revenue;
            }
            break;
        case 'pills':
            $breakdown['pills']['total_patients']++;
            $breakdown['pills']['total_revenue'] += $revenue;
            if ($action === 'N') {
                $breakdown['pills']['new_patients']++;
                $breakdown['pills']['new_revenue'] += $revenue;
            } else {
                $breakdown['pills']['follow_patients']++;
                $breakdown['pills']['follow_revenue'] += $revenue;
            }
            break;
        default:
            $breakdown['other_revenue'] += $revenue;
            $breakdown['other']['total_patients']++;
            $breakdown['other']['total_revenue'] += $revenue;
            if ($action === 'N') {
                $breakdown['other']['new_patients']++;
                $breakdown['other']['new_revenue'] += $revenue;
            } else {
                $breakdown['other']['follow_patients']++;
                $breakdown['other']['follow_revenue'] += $revenue;
            }
            break;
    }
    
    $breakdown['total_trz_patients'] = $breakdown['tirz']['total_patients'];
    $breakdown['total_trz_revenue'] = $breakdown['tirz']['total_revenue'];
    $breakdown['sema_trz_cards_sold'] = $breakdown['sema']['cards_sold'] + $breakdown['tirz']['cards_sold'];
}

/**
 * Rebuild patient_rows and breakdown summaries from unique_patients array
 */
function rebuildPatientSummaries(&$data) {
    if (!isset($data['breakdown']) || !is_array($data['breakdown'])) {
        $data['breakdown'] = initializeBreakdownStructure();
    } else {
        $data['breakdown'] = initializeBreakdownStructure();
    }
    
    $data['patient_rows'] = [];
    $data['new_patients'] = 0;
    $data['returning_patients'] = 0;
    
    if (empty($data['unique_patients'])) {
        $data['daily_breakdown'] = [
            'rows' => [],
            'totals' => [],
            'averages' => [],
            'day_count' => 0
        ];
        return;
    }
    
    // Ensure patients are sorted by first visit timestamp
    uasort($data['unique_patients'], function($a, $b) {
        return ($a['first_visit_timestamp'] ?? 0) <=> ($b['first_visit_timestamp'] ?? 0);
    });
    
    $order = 1;
    foreach ($data['unique_patients'] as $key => &$patient) {
        if (!isset($patient['details']) || !is_array($patient['details'])) {
            $patient['details'] = initializePatientDetails();
        }
        
        finalizePatientDetails($patient);
        $patient['order_number'] = $order++;
        $data['patient_rows'][] = $patient;
        updateBreakdownMetrics($data['breakdown'], $patient);
        
        if (!empty($patient['is_new'])) {
            $data['new_patients']++;
        } else {
            $data['returning_patients']++;
        }
    }
    unset($patient);
    
    // Compute daily breakdown for Excel summary
    $data['daily_breakdown'] = computeDailyBreakdown($data['patient_rows']);
    $data['monthly_breakdown'] = computeMonthlyBreakdown($data['patient_rows']);
    $data['monthly_revenue_grid'] = computeMonthlyRevenueGrid($data['patient_rows']);
    $data['shot_tracker'] = computeShotTracker($data['patient_rows']);
}

/**
 * Helper: format currency values for display
 */
function formatCurrencyCell($value) {
    $amount = floatval($value);
    return $amount != 0.0 ? '$' . number_format($amount, 2) : '';
}

/**
 * Helper: format patient name as "LAST, FIRST" for Excel display
 */
function formatPatientNameExcel($name) {
    $parts = explode(' ', trim($name));
    if (count($parts) >= 2) {
        $last = array_pop($parts);
        $first = implode(' ', $parts);
        return strtoupper($last . ', ' . $first);
    }
    return strtoupper($name);
}

/**
 * Helper: format numeric counts for display (blank when zero)
 */
function formatNumberCell($value, $precision = 0) {
    if ($value === null || $value === '') {
        return '';
    }
    
    $number = is_numeric($value) ? floatval($value) : 0;
    if ($number == 0) {
        return '';
    }
    
    if ($precision > 0) {
        return number_format($number, $precision);
    }
    
    if (floor($number) != $number) {
        return number_format($number, 2);
    }
    
    return number_format($number, 0);
}

/**
 * Helper: format currency for Excel-style tables (always show value)
 */
function formatCurrencyExcelValue($value, $decimals = 2) {
    return '$' . number_format(floatval($value), $decimals);
}

/**
 * Helper: format numeric values for Excel-style tables (always show value)
 */
function formatNumberExcelValue($value, $decimals = 0) {
    return number_format(floatval($value), $decimals);
}

/**
 * Compute daily category breakdown for Excel-style summary
 */
function computeDailyBreakdown($patient_rows) {
    $daily = [];
    
    // First, collect all unique payment methods
    $all_payment_methods = [];
    foreach ($patient_rows as $patient) {
        if (isset($patient['payment_methods']) && is_array($patient['payment_methods'])) {
            foreach ($patient['payment_methods'] as $method => $amount) {
                if (!in_array($method, $all_payment_methods)) {
                    $all_payment_methods[] = $method;
                }
            }
        }
    }
    sort($all_payment_methods); // Sort for consistent ordering
    
    foreach ($patient_rows as $patient) {
        $first_visit = $patient['first_visit'] ?? null;
        $timestamp = $first_visit ? strtotime($first_visit) : false;
        if (!$timestamp) {
            continue;
        }
        
        $date_key = date('Y-m-d', $timestamp);
        if (!isset($daily[$date_key])) {
            $daily[$date_key] = [
                'display_date' => date('l, F j, Y', $timestamp),
                'sema_new_pts' => 0,
                'sema_new_rev' => 0,
                'sema_fu_pts' => 0,
                'sema_fu_rev' => 0,
                'tirz_new_pts' => 0,
                'tirz_new_rev' => 0,
                'tirz_fu_pts' => 0,
                'tirz_fu_rev' => 0,
                'pills_new_pts' => 0,
                'pills_new_rev' => 0,
                'pills_fu_pts' => 0,
                'pills_fu_rev' => 0,
                'test_new_pts' => 0,
                'test_new_rev' => 0,
                'test_fu_pts' => 0,
                'test_fu_rev' => 0,
                'test_total_pts' => 0,
                'test_total_rev' => 0,
                'payment_methods' => [] // Track payment methods per day
            ];
            // Initialize all payment methods to 0
            foreach ($all_payment_methods as $method) {
                $daily[$date_key]['payment_methods'][$method] = 0;
            }
        }
        
        $details = $patient['details'] ?? initializePatientDetails();
        $category = $details['primary_category'] ?? 'other';
        if (!in_array($category, ['sema', 'tirz', 'pills', 'testosterone'], true)) {
            continue;
        }
        
        $action_code = strtoupper($details['action_code'] ?? ($patient['is_new'] ? 'N' : 'F'));
        $revenue = floatval($details['total_amount'] ?? $patient['total_spent'] ?? 0);
        
        switch ($category) {
            case 'sema':
                if ($action_code === 'N') {
                    $daily[$date_key]['sema_new_pts'] += 1;
                    $daily[$date_key]['sema_new_rev'] += $revenue;
                } else {
                    $daily[$date_key]['sema_fu_pts'] += 1;
                    $daily[$date_key]['sema_fu_rev'] += $revenue;
                }
                break;
            case 'tirz':
                if ($action_code === 'N') {
                    $daily[$date_key]['tirz_new_pts'] += 1;
                    $daily[$date_key]['tirz_new_rev'] += $revenue;
                } else {
                    $daily[$date_key]['tirz_fu_pts'] += 1;
                    $daily[$date_key]['tirz_fu_rev'] += $revenue;
                }
                break;
            case 'pills':
                if ($action_code === 'N') {
                    $daily[$date_key]['pills_new_pts'] += 1;
                    $daily[$date_key]['pills_new_rev'] += $revenue;
                } else {
                    $daily[$date_key]['pills_fu_pts'] += 1;
                    $daily[$date_key]['pills_fu_rev'] += $revenue;
                }
                break;
            case 'testosterone':
                if ($action_code === 'N') {
                    $daily[$date_key]['test_new_pts'] += 1;
                    $daily[$date_key]['test_new_rev'] += $revenue;
                } else {
                    $daily[$date_key]['test_fu_pts'] += 1;
                    $daily[$date_key]['test_fu_rev'] += $revenue;
                }
                break;
        }
        
        // Aggregate payment methods for this day
        if (isset($patient['payment_methods']) && is_array($patient['payment_methods'])) {
            foreach ($patient['payment_methods'] as $method => $amount) {
                if (isset($daily[$date_key]['payment_methods'][$method])) {
                    $daily[$date_key]['payment_methods'][$method] += floatval($amount);
                } else {
                    $daily[$date_key]['payment_methods'][$method] = floatval($amount);
                }
            }
        }
    }
    
    if (empty($daily)) {
        return [
            'rows' => [],
            'totals' => [],
            'averages' => [],
            'day_count' => 0
        ];
    }
    
    ksort($daily);
    
    $rows = [];
    $totals = [
        'sema_new_pts' => 0,
        'sema_new_rev' => 0,
        'sema_fu_pts' => 0,
        'sema_fu_rev' => 0,
        'sg_total_pts' => 0,
        'sg_total_rev' => 0,
        'tirz_new_pts' => 0,
        'tirz_new_rev' => 0,
        'tirz_fu_pts' => 0,
        'tirz_fu_rev' => 0,
        'trz_total_pts' => 0,
        'trz_total_rev' => 0,
        'pills_new_pts' => 0,
        'pills_new_rev' => 0,
        'pills_fu_pts' => 0,
        'pills_fu_rev' => 0,
        'pills_total_pts' => 0,
        'pills_total_rev' => 0,
        'test_new_pts' => 0,
        'test_new_rev' => 0,
        'test_fu_pts' => 0,
        'test_fu_rev' => 0,
        'test_total_pts' => 0,
        'test_total_rev' => 0,
    ];
    
    // Initialize payment method totals
    $payment_method_totals = [];
    foreach ($all_payment_methods as $method) {
        $payment_method_totals[$method] = 0;
    }
    
    foreach ($daily as $date_key => $row) {
        $row['sg_total_pts'] = $row['sema_new_pts'] + $row['sema_fu_pts'];
        $row['sg_total_rev'] = $row['sema_new_rev'] + $row['sema_fu_rev'];
        $row['trz_total_pts'] = $row['tirz_new_pts'] + $row['tirz_fu_pts'];
        $row['trz_total_rev'] = $row['tirz_new_rev'] + $row['tirz_fu_rev'];
        $row['pills_total_pts'] = $row['pills_new_pts'] + $row['pills_fu_pts'];
        $row['pills_total_rev'] = $row['pills_new_rev'] + $row['pills_fu_rev'];
        $row['test_total_pts'] = $row['test_new_pts'] + $row['test_fu_pts'];
        $row['test_total_rev'] = $row['test_new_rev'] + $row['test_fu_rev'];
        
        foreach ($totals as $key => $value) {
            $totals[$key] += $row[$key] ?? 0;
        }
        
        // Aggregate payment methods
        if (isset($row['payment_methods']) && is_array($row['payment_methods'])) {
            foreach ($row['payment_methods'] as $method => $amount) {
                if (isset($payment_method_totals[$method])) {
                    $payment_method_totals[$method] += floatval($amount);
                } else {
                    $payment_method_totals[$method] = floatval($amount);
                }
            }
        }
        
        $rows[] = $row;
    }
    
    $day_count = count($rows);
    $averages = [];
    foreach ($totals as $key => $value) {
        $averages[$key] = $day_count > 0 ? ($value / $day_count) : 0;
    }
    
    return [
        'rows' => $rows,
        'totals' => $totals,
        'averages' => $averages,
        'day_count' => $day_count,
        'payment_methods' => $all_payment_methods,
        'payment_method_totals' => $payment_method_totals
    ];
}

/**
 * Compute monthly category breakdown for Excel-style summary
 */
function computeMonthlyBreakdown($patient_rows) {
    $monthly = [];
    
    // First, collect all unique payment methods
    $all_payment_methods = [];
    foreach ($patient_rows as $patient) {
        if (isset($patient['payment_methods']) && is_array($patient['payment_methods'])) {
            foreach ($patient['payment_methods'] as $method => $amount) {
                if (!in_array($method, $all_payment_methods)) {
                    $all_payment_methods[] = $method;
                }
            }
        }
    }
    sort($all_payment_methods); // Sort for consistent ordering
    
    foreach ($patient_rows as $patient) {
        $first_visit = $patient['first_visit'] ?? null;
        $timestamp = $first_visit ? strtotime($first_visit) : false;
        if (!$timestamp) {
            continue;
        }
        
        $month_key = date('Y-m', $timestamp);
        if (!isset($monthly[$month_key])) {
            $monthly[$month_key] = [
                'display_label' => date('F Y', $timestamp),
                'sema_new_pts' => 0,
                'sema_new_rev' => 0,
                'sema_fu_pts' => 0,
                'sema_fu_rev' => 0,
                'tirz_new_pts' => 0,
                'tirz_new_rev' => 0,
                'tirz_fu_pts' => 0,
                'tirz_fu_rev' => 0,
                'pills_new_pts' => 0,
                'pills_new_rev' => 0,
                'pills_fu_pts' => 0,
                'pills_fu_rev' => 0,
                'test_new_pts' => 0,
                'test_new_rev' => 0,
                'test_fu_pts' => 0,
                'test_fu_rev' => 0,
                'test_total_pts' => 0,
                'test_total_rev' => 0,
                'payment_methods' => [] // Track payment methods per month
            ];
            // Initialize all payment methods to 0
            foreach ($all_payment_methods as $method) {
                $monthly[$month_key]['payment_methods'][$method] = 0;
            }
        }
        
        $details = $patient['details'] ?? initializePatientDetails();
        $category = $details['primary_category'] ?? 'other';
        if (!in_array($category, ['sema', 'tirz', 'pills', 'testosterone'], true)) {
            continue;
        }
        
        $action_code = strtoupper($details['action_code'] ?? ($patient['is_new'] ? 'N' : 'F'));
        $revenue = floatval($details['total_amount'] ?? $patient['total_spent'] ?? 0);
        
        switch ($category) {
            case 'sema':
                if ($action_code === 'N') {
                    $monthly[$month_key]['sema_new_pts'] += 1;
                    $monthly[$month_key]['sema_new_rev'] += $revenue;
                } else {
                    $monthly[$month_key]['sema_fu_pts'] += 1;
                    $monthly[$month_key]['sema_fu_rev'] += $revenue;
                }
                break;
            case 'tirz':
                if ($action_code === 'N') {
                    $monthly[$month_key]['tirz_new_pts'] += 1;
                    $monthly[$month_key]['tirz_new_rev'] += $revenue;
                } else {
                    $monthly[$month_key]['tirz_fu_pts'] += 1;
                    $monthly[$month_key]['tirz_fu_rev'] += $revenue;
                }
                break;
            case 'pills':
                if ($action_code === 'N') {
                    $monthly[$month_key]['pills_new_pts'] += 1;
                    $monthly[$month_key]['pills_new_rev'] += $revenue;
                } else {
                    $monthly[$month_key]['pills_fu_pts'] += 1;
                    $monthly[$month_key]['pills_fu_rev'] += $revenue;
                }
                break;
            case 'testosterone':
                if ($action_code === 'N') {
                    $monthly[$month_key]['test_new_pts'] += 1;
                    $monthly[$month_key]['test_new_rev'] += $revenue;
                } else {
                    $monthly[$month_key]['test_fu_pts'] += 1;
                    $monthly[$month_key]['test_fu_rev'] += $revenue;
                }
                break;
        }
        
        // Aggregate payment methods for this month
        if (isset($patient['payment_methods']) && is_array($patient['payment_methods'])) {
            foreach ($patient['payment_methods'] as $method => $amount) {
                if (isset($monthly[$month_key]['payment_methods'][$method])) {
                    $monthly[$month_key]['payment_methods'][$method] += floatval($amount);
                } else {
                    $monthly[$month_key]['payment_methods'][$method] = floatval($amount);
                }
            }
        }
    }
    
    if (empty($monthly)) {
        return [
            'rows' => [],
            'totals' => [],
            'averages' => [],
            'month_count' => 0,
            'payment_methods' => [],
            'payment_method_totals' => []
        ];
    }
    
    ksort($monthly);
    
    $rows = [];
    $totals = [
        'sema_new_pts' => 0,
        'sema_new_rev' => 0,
        'sema_fu_pts' => 0,
        'sema_fu_rev' => 0,
        'sg_total_pts' => 0,
        'sg_total_rev' => 0,
        'tirz_new_pts' => 0,
        'tirz_new_rev' => 0,
        'tirz_fu_pts' => 0,
        'tirz_fu_rev' => 0,
        'trz_total_pts' => 0,
        'trz_total_rev' => 0,
        'pills_new_pts' => 0,
        'pills_new_rev' => 0,
        'pills_fu_pts' => 0,
        'pills_fu_rev' => 0,
        'pills_total_pts' => 0,
        'pills_total_rev' => 0,
        'test_new_pts' => 0,
        'test_new_rev' => 0,
        'test_fu_pts' => 0,
        'test_fu_rev' => 0,
        'test_total_pts' => 0,
        'test_total_rev' => 0,
    ];
    
    // Initialize payment method totals
    $payment_method_totals = [];
    foreach ($all_payment_methods as $method) {
        $payment_method_totals[$method] = 0;
    }
    
    foreach ($monthly as $month_key => $row) {
        $row['sg_total_pts'] = $row['sema_new_pts'] + $row['sema_fu_pts'];
        $row['sg_total_rev'] = $row['sema_new_rev'] + $row['sema_fu_rev'];
        $row['trz_total_pts'] = $row['tirz_new_pts'] + $row['tirz_fu_pts'];
        $row['trz_total_rev'] = $row['tirz_new_rev'] + $row['tirz_fu_rev'];
        $row['pills_total_pts'] = $row['pills_new_pts'] + $row['pills_fu_pts'];
        $row['pills_total_rev'] = $row['pills_new_rev'] + $row['pills_fu_rev'];
        $row['test_total_pts'] = $row['test_new_pts'] + $row['test_fu_pts'];
        $row['test_total_rev'] = $row['test_new_rev'] + $row['test_fu_rev'];
        
        // Aggregate payment methods
        if (isset($row['payment_methods']) && is_array($row['payment_methods'])) {
            foreach ($row['payment_methods'] as $method => $amount) {
                if (isset($payment_method_totals[$method])) {
                    $payment_method_totals[$method] += floatval($amount);
                } else {
                    $payment_method_totals[$method] = floatval($amount);
                }
            }
        }
        
        $monthly[$month_key] = $row;
        $rows[] = $row;
        
        foreach ($totals as $key => $value) {
            $totals[$key] += $row[$key] ?? 0;
        }
    }
    
    $month_count = count($rows);
    $averages = [];
    foreach ($totals as $key => $value) {
        $averages[$key] = $month_count > 0 ? ($value / $month_count) : 0;
    }
    
    return [
        'rows' => $rows,
        'totals' => $totals,
        'averages' => $averages,
        'month_count' => $month_count,
        'payment_methods' => $all_payment_methods,
        'payment_method_totals' => $payment_method_totals
    ];
}

/**
 * Build monthly revenue grid (per-date totals within the month)
 */
function computeMonthlyRevenueGrid($patient_rows) {
    $per_day = [];
    
    // First, collect all unique payment methods
    $all_payment_methods = [];
    foreach ($patient_rows as $patient) {
        if (isset($patient['payment_methods']) && is_array($patient['payment_methods'])) {
            foreach ($patient['payment_methods'] as $method => $amount) {
                if (!in_array($method, $all_payment_methods)) {
                    $all_payment_methods[] = $method;
                }
            }
        }
    }
    sort($all_payment_methods);
    
    foreach ($patient_rows as $patient) {
        $first_visit = $patient['first_visit'] ?? null;
        $timestamp = $first_visit ? strtotime($first_visit) : false;
        if (!$timestamp) {
            continue;
        }
        
        $date_key = date('Y-m-d', $timestamp);
        if (!isset($per_day[$date_key])) {
            $per_day[$date_key] = [
                'date' => $timestamp,
                'office_visit' => 0,
                'lab' => 0,
                'lipo' => 0,
                'sema' => 0,
                'tirz' => 0,
                'testosterone' => 0,
                'afterpay' => 0,
                'supplements' => 0,
                'protein' => 0,
                'taxes' => 0,
                'total' => 0,
                'payment_methods' => []
            ];
            // Initialize all payment methods to 0
            foreach ($all_payment_methods as $method) {
                $per_day[$date_key]['payment_methods'][$method] = 0;
            }
        }
        
        $details = $patient['details'] ?? initializePatientDetails();
        $per_day[$date_key]['office_visit'] += floatval($details['ov_amount'] ?? 0);
        $per_day[$date_key]['lab'] += floatval($details['lab_amount'] ?? $details['bw_amount'] ?? 0);
        $per_day[$date_key]['lipo'] += floatval($details['lipo_amount'] ?? 0);
        $per_day[$date_key]['sema'] += floatval($details['sema_amount'] ?? 0);
        $per_day[$date_key]['tirz'] += floatval($details['tirz_amount'] ?? 0);
        $per_day[$date_key]['testosterone'] += floatval($details['testosterone_revenue'] ?? 0);
        $per_day[$date_key]['afterpay'] += floatval($details['afterpay_fee'] ?? 0);
        $per_day[$date_key]['supplements'] += floatval($details['supplement_amount'] ?? 0);
        $per_day[$date_key]['protein'] += floatval($details['drink_amount'] ?? 0);
        $per_day[$date_key]['taxes'] += floatval($details['tax_amount'] ?? 0);
        $per_day[$date_key]['total'] += floatval($details['total_amount'] ?? $patient['total_spent'] ?? 0);
        
        // Aggregate payment methods
        if (isset($patient['payment_methods']) && is_array($patient['payment_methods'])) {
            foreach ($patient['payment_methods'] as $method => $amount) {
                if (isset($per_day[$date_key]['payment_methods'][$method])) {
                    $per_day[$date_key]['payment_methods'][$method] += floatval($amount);
                } else {
                    $per_day[$date_key]['payment_methods'][$method] = floatval($amount);
                }
            }
        }
    }
    
    if (empty($per_day)) {
        return [
            'rows' => [],
            'totals' => [
                'running_total' => 0,
                'office_visit' => 0,
                'lab' => 0,
                'lipo' => 0,
                'sema' => 0,
                'tirz' => 0,
                'testosterone' => 0,
                'afterpay' => 0,
                'supplements' => 0,
                'protein' => 0,
                'taxes' => 0,
                'total' => 0,
            ],
        ];
    }
    
    ksort($per_day);
    $rows = [];
    $running_total = 0;
    $totals = [
        'office_visit' => 0,
        'lab' => 0,
        'lipo' => 0,
        'sema' => 0,
        'tirz' => 0,
        'testosterone' => 0,
        'afterpay' => 0,
        'supplements' => 0,
        'protein' => 0,
        'taxes' => 0,
        'total' => 0,
    ];
    
    // Initialize payment method totals
    $payment_method_totals = [];
    foreach ($all_payment_methods as $method) {
        $payment_method_totals[$method] = 0;
    }
    
    foreach ($per_day as $date_key => $values) {
        foreach ($totals as $cat => $val) {
            $totals[$cat] += $values[$cat];
        }
        
        // Aggregate payment methods
        if (isset($values['payment_methods']) && is_array($values['payment_methods'])) {
            foreach ($values['payment_methods'] as $method => $amount) {
                if (isset($payment_method_totals[$method])) {
                    $payment_method_totals[$method] += floatval($amount);
                } else {
                    $payment_method_totals[$method] = floatval($amount);
                }
            }
        }
        
        $running_total += $values['total'];
        $row_data = [
            'date_label' => date('F j, Y', $values['date']),
            'label' => 'TOTAL',
            'running_total' => $running_total,
            'office_visit' => $values['office_visit'],
            'lab' => $values['lab'],
            'lipo' => $values['lipo'],
            'sema' => $values['sema'],
            'tirz' => $values['tirz'],
            'testosterone' => $values['testosterone'],
            'afterpay' => $values['afterpay'],
            'supplements' => $values['supplements'],
            'protein' => $values['protein'],
            'taxes' => $values['taxes'],
            'total' => $values['total'],
        ];
        
        // Add payment methods to row data
        foreach ($all_payment_methods as $method) {
            $row_data['payment_' . $method] = $values['payment_methods'][$method] ?? 0;
        }
        
        $rows[] = $row_data;
    }
    
    // Add payment method totals to totals array
    foreach ($all_payment_methods as $method) {
        $totals['payment_' . $method] = $payment_method_totals[$method] ?? 0;
    }
    
    return [
        'rows' => $rows,
        'totals' => array_merge(['running_total' => $running_total], $totals),
    ];
}

/**
 * Compute shot tracker breakdown by date (LIPO, SG & TRZ, TES cards)
 */
function computeShotTracker($patient_rows) {
    $per_day = [];
    
    foreach ($patient_rows as $patient) {
        $first_visit = $patient['first_visit'] ?? null;
        $timestamp = $first_visit ? strtotime($first_visit) : false;
        if (!$timestamp) {
            continue;
        }
        
        $date_key = date('Y-m-d', $timestamp);
        if (!isset($per_day[$date_key])) {
            $per_day[$date_key] = [
                'date' => $timestamp,
                'lipo_cards' => 0,
                'lipo_total' => 0,
                'sg_trz_cards' => 0,
                'sg_trz_total' => 0,
                'tes_cards' => 0,
                'tes_total' => 0,
            ];
        }
        
        $details = $patient['details'] ?? initializePatientDetails();
        
        // LIPO Cards: divisible by 5, total = cards * 5
        $lipo_takehome = intval($details['lipo_takehome_count'] ?? 0);
        $lipo_cards = floor($lipo_takehome / 5);
        $per_day[$date_key]['lipo_cards'] += $lipo_cards;
        $per_day[$date_key]['lipo_total'] += $lipo_cards * 5; // LIPO: 5 units per card
        
        // SG & TRZ Cards: divisible by 4, total = cards * 4
        $sema_takehome = intval($details['sema_takehome_count'] ?? 0);
        $tirz_takehome = intval($details['tirz_takehome_count'] ?? 0);
        $sg_trz_total_takehome = $sema_takehome + $tirz_takehome;
        $sg_trz_cards = floor($sg_trz_total_takehome / 4);
        $per_day[$date_key]['sg_trz_cards'] += $sg_trz_cards;
        $per_day[$date_key]['sg_trz_total'] += $sg_trz_cards * 4;
        
        // TES Cards: divisible by 4, total = cards * 4
        // Testosterone doesn't have takehome count, so it's 0 for now
        // If needed in future, we can add testosterone_takehome_count
        $tes_takehome = 0; // intval($details['testosterone_takehome_count'] ?? 0);
        $tes_cards = floor($tes_takehome / 4);
        $per_day[$date_key]['tes_cards'] += $tes_cards;
        $per_day[$date_key]['tes_total'] += $tes_cards * 4;
    }
    
    if (empty($per_day)) {
        return [
            'rows' => [],
            'totals' => [
                'lipo_cards' => 0,
                'lipo_total' => 0,
                'sg_trz_cards' => 0,
                'sg_trz_total' => 0,
                'tes_cards' => 0,
                'tes_total' => 0,
            ],
        ];
    }
    
    ksort($per_day);
    $rows = [];
    $totals = [
        'lipo_cards' => 0,
        'lipo_total' => 0,
        'sg_trz_cards' => 0,
        'sg_trz_total' => 0,
        'tes_cards' => 0,
        'tes_total' => 0,
    ];
    
    foreach ($per_day as $date_key => $values) {
        $totals['lipo_cards'] += $values['lipo_cards'];
        $totals['lipo_total'] += $values['lipo_total'];
        $totals['sg_trz_cards'] += $values['sg_trz_cards'];
        $totals['sg_trz_total'] += $values['sg_trz_total'];
        $totals['tes_cards'] += $values['tes_cards'];
        $totals['tes_total'] += $values['tes_total'];
        
        // Format date as "Sat 8-2"
        $day_abbr = date('D', $values['date']); // "Sat", "Wed", etc.
        $month_day = date('n-j', $values['date']); // "8-2", "8-6", etc.
        $date_label = substr($day_abbr, 0, 3) . ' ' . $month_day; // "Sat 8-2"
        
        $rows[] = [
            'date_label' => $date_label,
            'lipo_cards' => $values['lipo_cards'],
            'lipo_total' => $values['lipo_total'],
            'sg_trz_cards' => $values['sg_trz_cards'],
            'sg_trz_total' => $values['sg_trz_total'],
            'tes_cards' => $values['tes_cards'],
            'tes_total' => $values['tes_total'],
        ];
    }
    
    return [
        'rows' => $rows,
        'totals' => $totals,
    ];
}

/**
 * Process individual medicine item from transaction
 */
function processMedicineItem(&$data, $item, $transaction_row, $transaction_type) {
    // Extract drug_id - it might be in 'drug_id' field or in 'id' field (format: drug_148_lot_100)
    $drug_id = intval($item['drug_id'] ?? 0);
    
    // If drug_id is 0, try to extract from 'id' field
    if ($drug_id === 0 && isset($item['id']) && is_string($item['id'])) {
        if (preg_match('/drug_(\d+)/', $item['id'], $matches)) {
            $drug_id = intval($matches[1]);
        }
    }
    
    $drug_name = $item['name'] ?? $item['display_name'] ?? 'Unknown';
    $quantity = intval($item['quantity'] ?? 0);
    $dispense_qty = intval($item['dispense_quantity'] ?? 0);
    $administer_qty = intval($item['administer_quantity'] ?? 0);
    $price = floatval($item['price'] ?? 0);
    $total = floatval($item['total'] ?? ($price * $quantity));
    
    // Get medicine details from database
    $medicine_info = getMedicineInfo($drug_id);
    $category = $medicine_info['category'] ?? 'Other';
    
    // Initialize medicine tracking
    if (!isset($data['medicines'][$drug_id])) {
        $data['medicines'][$drug_id] = [
            'drug_id' => $drug_id,
            'name' => $drug_name,
            'category' => $category,
            'total_quantity' => 0,
            'total_dispensed' => 0,
            'total_administered' => 0,
            'total_revenue' => 0,
            'transaction_count' => 0,
            'patients' => [],
            'dosage' => $medicine_info['dosage'] ?? 'N/A'
        ];
    }
    
    // Update medicine stats
    $data['medicines'][$drug_id]['total_quantity'] += $quantity;
    $data['medicines'][$drug_id]['total_dispensed'] += $dispense_qty;
    $data['medicines'][$drug_id]['total_administered'] += $administer_qty;
    $data['medicines'][$drug_id]['total_revenue'] += $total;
    $data['medicines'][$drug_id]['transaction_count']++;
    
    // Track unique patients for this medicine
    if (!in_array($transaction_row['pid'], $data['medicines'][$drug_id]['patients'])) {
        $data['medicines'][$drug_id]['patients'][] = $transaction_row['pid'];
    }
    
    // Update category breakdown
    if (!isset($data['categories'][$category])) {
        $data['categories'][$category] = [
            'name' => $category,
            'total_quantity' => 0,
            'total_revenue' => 0,
            'patient_count' => 0,
            'transaction_count' => 0
        ];
    }
    
    $data['categories'][$category]['total_quantity'] += $quantity;
    $data['categories'][$category]['total_revenue'] += $total;
    $data['categories'][$category]['transaction_count']++;
    
    // Track marketplace vs administered
    $data['marketplace_quantity'] += $dispense_qty;
    $data['administered_quantity'] += $administer_qty;
    
    // Estimate revenue split (proportional to quantity)
    if ($quantity > 0) {
        $dispense_revenue = ($dispense_qty / $quantity) * $total;
        $administer_revenue = ($administer_qty / $quantity) * $total;
        $data['marketplace_revenue'] += $dispense_revenue;
        $data['administered_revenue'] += $administer_revenue;
    }
}

/**
 * Get medicine information from database
 */
function getMedicineInfo($drug_id) {
    if (!$drug_id || $drug_id == 0) {
        return ['category' => 'Other', 'dosage' => 'N/A'];
    }
    
    try {
        $query = "SELECT name, category_name, strength, form, size, unit FROM drugs WHERE drug_id = ?";
        $stmt = sqlStatement($query, [$drug_id]);
        
        if ($stmt) {
            $result = sqlFetchArray($stmt);
            if ($result) {
                $dosage = trim(($result['strength'] ?? '') . ' ' . ($result['form'] ?? '') . ' ' . 
                              ($result['size'] ?? '') . ' ' . ($result['unit'] ?? ''));
                
                return [
                    'name' => $result['name'] ?? 'Unknown',
                    'category' => $result['category_name'] ?? 'Other',
                    'dosage' => $dosage ?: 'N/A'
                ];
            }
        }
    } catch (Exception $e) {
        error_log("Error getting medicine info: " . $e->getMessage());
    }
    
    return ['category' => 'Other', 'dosage' => 'N/A'];
}

/**
 * Check if patient is new for a specific date
 * A patient is "New" if they have NO transactions before the reference date
 * A patient is "Returning" if they have transactions on previous dates
 */
function isNewPatient($pid, $reference_date) {
    try {
        // Check if patient has any transactions BEFORE the reference date
        $query = "SELECT COUNT(*) as previous_visits 
                  FROM pos_transactions 
                  WHERE pid = ? AND DATE(created_date) < ?";
        $stmt = sqlStatement($query, [$pid, $reference_date]);
        
        if ($stmt) {
            $result = sqlFetchArray($stmt);
            if ($result) {
                $previous_visits = intval($result['previous_visits'] ?? 0);
                
                // If there are any visits before this date, patient is returning
                return $previous_visits == 0;
            }
        }
    } catch (Exception $e) {
        error_log("Error checking new patient: " . $e->getMessage());
    }
    
    return true; // Default to new if can't determine
}

// Set cache control headers to prevent caching
header('Cache-Control: no-cache, no-store, must-revalidate');
header('Pragma: no-cache');
header('Expires: 0');

/**
 * Get list of all medicines used in transactions
 */
function getAllMedicinesFromTransactions() {
    $medicines = [];
    $drug_ids_found = [];
    
    try {
        // Get all transactions
        $query = "SELECT items FROM pos_transactions WHERE items IS NOT NULL AND items != ''";
        $result = sqlStatement($query);
        
        if ($result) {
            while ($row = sqlFetchArray($result)) {
                $items = json_decode($row['items'], true);
                if (is_array($items)) {
                    foreach ($items as $item) {
                        // Extract drug_id
                        $drug_id = intval($item['drug_id'] ?? 0);
                        
                        // If drug_id is 0, try to extract from 'id' field
                        if ($drug_id === 0 && isset($item['id']) && is_string($item['id'])) {
                            if (preg_match('/drug_(\d+)/', $item['id'], $matches)) {
                                $drug_id = intval($matches[1]);
                            }
                        }
                        
                        if ($drug_id > 0 && !in_array($drug_id, $drug_ids_found)) {
                            $drug_ids_found[] = $drug_id;
                        }
                    }
                }
            }
        }
        
        // Now get medicine names for found drug IDs
        if (!empty($drug_ids_found)) {
            $placeholders = implode(',', array_fill(0, count($drug_ids_found), '?'));
            $query = "SELECT drug_id, name FROM drugs WHERE drug_id IN ($placeholders) ORDER BY name";
            $result = sqlStatement($query, $drug_ids_found);
            
            if ($result) {
                while ($row = sqlFetchArray($result)) {
                    $medicines[] = [
                        'drug_id' => $row['drug_id'],
                        'name' => $row['name']
                    ];
                }
            }
        }
        
    } catch (Exception $e) {
        // Fallback: Get all active drugs
        error_log("Error getting medicines from transactions, using fallback: " . $e->getMessage());
        try {
            $query = "SELECT drug_id, name FROM drugs WHERE active = 1 ORDER BY name";
            $result = sqlStatement($query);
            if ($result) {
                while ($row = sqlFetchArray($result)) {
                    $medicines[] = [
                        'drug_id' => $row['drug_id'],
                        'name' => $row['name']
                    ];
                }
            }
        } catch (Exception $e2) {
            error_log("Error in fallback medicine query: " . $e2->getMessage());
        }
    }
    
    return $medicines;
}

// Get report data
$report_generated_at = date('Y-m-d H:i:s');
try {
    error_log("Enhanced DCR: Generating report for dates $form_date to $form_to_date, facility: " . ($form_facility ?: 'All') . ", medicine: " . ($form_medicine ?: 'All') . ", payment method: " . ($form_payment_method ?: 'All'));
    $report_data = getComprehensivePOSData($form_date, $form_to_date, $form_facility);
    
    // Apply payment method filter if selected
    if ($form_payment_method) {
        $filtered_transactions = [];
        $filtered_patients = [];
        $filtered_medicines = [];
        
        $total_revenue = 0;
        $marketplace_qty = 0;
        $administered_qty = 0;
        
        // Filter transactions by payment method
        foreach ($report_data['transactions'] as $transaction) {
            if (($transaction['payment_method'] ?? 'N/A') == $form_payment_method) {
                $filtered_transactions[] = $transaction;
                $filtered_patients[$transaction['pid']] = $report_data['unique_patients'][$transaction['pid']] ?? [];
                
                $total_revenue += $transaction['amount'];
                
                // Process items to get medicine data
                if (is_array($transaction['items'])) {
                    foreach ($transaction['items'] as $item) {
                        $drug_id = intval($item['drug_id'] ?? 0);
                        if ($drug_id == 0 && isset($item['id']) && is_string($item['id'])) {
                            if (preg_match('/drug_(\d+)/', $item['id'], $matches)) {
                                $drug_id = intval($matches[1]);
                            }
                        }
                        
                        if ($drug_id > 0) {
                            if (!isset($filtered_medicines[$drug_id])) {
                                $filtered_medicines[$drug_id] = $report_data['medicines'][$drug_id] ?? [
                                    'drug_id' => $drug_id,
                                    'name' => $item['name'] ?? 'Unknown',
                                    'category' => 'Other',
                                    'total_quantity' => 0,
                                    'total_dispensed' => 0,
                                    'total_administered' => 0,
                                    'total_revenue' => 0,
                                    'transaction_count' => 0,
                                    'patients' => []
                                ];
                                // Reset counters for filtered view
                                $filtered_medicines[$drug_id]['total_quantity'] = 0;
                                $filtered_medicines[$drug_id]['total_dispensed'] = 0;
                                $filtered_medicines[$drug_id]['total_administered'] = 0;
                                $filtered_medicines[$drug_id]['total_revenue'] = 0;
                                $filtered_medicines[$drug_id]['transaction_count'] = 0;
                                $filtered_medicines[$drug_id]['patients'] = [];
                            }
                            
                            $qty = intval($item['quantity'] ?? 0);
                            $disp_qty = intval($item['dispense_quantity'] ?? 0);
                            $admin_qty = intval($item['administer_quantity'] ?? 0);
                            $item_total = floatval($item['total'] ?? 0);
                            
                            $filtered_medicines[$drug_id]['total_quantity'] += $qty;
                            $filtered_medicines[$drug_id]['total_dispensed'] += $disp_qty;
                            $filtered_medicines[$drug_id]['total_administered'] += $admin_qty;
                            $filtered_medicines[$drug_id]['total_revenue'] += $item_total;
                            $filtered_medicines[$drug_id]['transaction_count']++;
                            
                            if (!in_array($transaction['pid'], $filtered_medicines[$drug_id]['patients'])) {
                                $filtered_medicines[$drug_id]['patients'][] = $transaction['pid'];
                            }
                            
                            $marketplace_qty += $disp_qty;
                            $administered_qty += $admin_qty;
                        }
                    }
                }
            }
        }
        
        // Update report data with filtered results
        $report_data['transactions'] = $filtered_transactions;
        $report_data['unique_patients'] = $filtered_patients;
        $report_data['medicines'] = $filtered_medicines;
        $report_data['total_revenue'] = $total_revenue;
        $report_data['marketplace_quantity'] = $marketplace_qty;
        $report_data['administered_quantity'] = $administered_qty;
        $report_data['net_revenue'] = $total_revenue - $report_data['refunds_total'];
    }
    
    // Apply medicine filter if selected
    if ($form_medicine) {
        $filtered_medicines = [];
        $filtered_transactions = [];
        $filtered_patients = [];
        
        // Filter medicines
        foreach ($report_data['medicines'] as $drug_id => $medicine) {
            if ($drug_id == $form_medicine) {
                $filtered_medicines[$drug_id] = $medicine;
            }
        }
        
        // Filter transactions to only those containing the selected medicine
        foreach ($report_data['transactions'] as $transaction) {
            $has_medicine = false;
            if (is_array($transaction['items'])) {
                foreach ($transaction['items'] as $item) {
                    $item_drug_id = intval($item['drug_id'] ?? 0);
                    if ($item_drug_id == 0 && isset($item['id']) && is_string($item['id'])) {
                        if (preg_match('/drug_(\d+)/', $item['id'], $matches)) {
                            $item_drug_id = intval($matches[1]);
                        }
                    }
                    if ($item_drug_id == $form_medicine) {
                        $has_medicine = true;
                        break;
                    }
                }
            }
            if ($has_medicine) {
                $filtered_transactions[] = $transaction;
                $filtered_patients[$transaction['pid']] = $report_data['unique_patients'][$transaction['pid']] ?? [];
            }
        }
        
        // Update report data with filtered results
        $report_data['medicines'] = $filtered_medicines;
        $report_data['transactions'] = $filtered_transactions;
        $report_data['unique_patients'] = $filtered_patients;
        
        // Recalculate totals
        $report_data['total_revenue'] = 0;
        $report_data['marketplace_quantity'] = 0;
        $report_data['administered_quantity'] = 0;
        
        if (!empty($filtered_medicines)) {
            $medicine = reset($filtered_medicines);
            $report_data['total_revenue'] = $medicine['total_revenue'];
            $report_data['marketplace_quantity'] = $medicine['total_dispensed'];
            $report_data['administered_quantity'] = $medicine['total_administered'];
        }
        
        // Recalculate net revenue
        $report_data['net_revenue'] = $report_data['total_revenue'] - $report_data['refunds_total'];
    }
    
    error_log("Enhanced DCR: Found " . count($report_data['transactions']) . " transactions, " . count($report_data['medicines']) . " medicines, " . count($report_data['unique_patients']) . " patients");
    error_log("Enhanced DCR: Total revenue: $" . $report_data['total_revenue']);

    // Rebuild patient rows and breakdown after filters
    rebuildPatientSummaries($report_data);
} catch (Exception $e) {
    error_log("Error generating enhanced DCR report: " . $e->getMessage());
    error_log("Error trace: " . $e->getTraceAsString());
    $report_data = [
        'total_revenue' => 0,
        'net_revenue' => 0,
        'new_patients' => 0,
        'returning_patients' => 0,
        'transactions' => [],
        'unique_patients' => [],
        'patient_rows' => [],
        'medicines' => [],
        'categories' => [],
        'breakdown' => initializeBreakdownStructure()
    ];
}

// Get medicine list for dropdown
$available_medicines = getAllMedicinesFromTransactions();

// Handle CSV export
if ($form_export === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="dcr_report_' . $form_date . '_to_' . $form_to_date . '.csv"');
    
    $output = fopen('php://output', 'w');
    
    // Get facility name
    $csv_facility_name = 'ALL FACILITIES';
    if ($form_facility) {
        try {
            $stmt = sqlStatement("SELECT name FROM facility WHERE id = ?", [$form_facility]);
            if ($stmt) {
                $fac_name = sqlFetchArray($stmt);
                if ($fac_name && isset($fac_name['name'])) {
                    $csv_facility_name = strtoupper($fac_name['name']);
                }
            }
        } catch (Exception $e) {
            // Use default
        }
    }
    
    // Add BOM for Excel UTF-8 support
    fprintf($output, chr(0xEF).chr(0xBB).chr(0xBF));
    
    // ===== SHEET 1: PATIENT DCR GRID =====
    fputcsv($output, ['=== PATIENT DCR GRID ===']);
    fputcsv($output, ['Report Period: ' . $date_formatted . ' to ' . $to_date_formatted]);
    fputcsv($output, ['Facility: ' . $csv_facility_name]);
    fputcsv($output, []);
    
    // Patient grid headers
    $gridHeaders = [
        'Sign In #', 'Patient Name', 'Action', 'OV', 'BW',
        'B12 Lipo - Card Punch #', 'B12 Lipo - TH', 'B12 Lipo - Amount', 'B12 Lipo - #',
        'Semaglutide - Card Punch #', 'Semaglutide - TH', 'Sema Injection', 'Semaglutide - #', 'Sema DOSE (mg)',
        'Tirzepatide - Card Punch #', 'Tirzepatide - TH', 'TRZ Injection', 'Tirzepatide - #', 'TRZ DOSE (mg)',
        'AfterPay Fee', 'Supplements - Amount', 'Supplements - #', 'Protein Shakes - Amount', 'Protein Shakes - #',
        'Subtotal', 'Tax', 'Discounts', 'Refunds', 'Credits', 'Total', 'Notes'
    ];
    fputcsv($output, $gridHeaders);
    
    // Calculate totals for patient grid
    $csvTotals = [
        'ov' => 0,
        'bw' => 0,
        'lipo_admin' => 0,
        'lipo_home' => 0,
        'lipo_amount' => 0,
        'lipo_purchased' => 0,
        'sema_admin' => 0,
        'sema_home' => 0,
        'sema_amount' => 0,
        'sema_purchased' => 0,
        'tirz_admin' => 0,
        'tirz_home' => 0,
        'tirz_amount' => 0,
        'tirz_purchased' => 0,
        'afterpay' => 0,
        'supp_amount' => 0,
        'supp_count' => 0,
        'drink_amount' => 0,
        'drink_count' => 0,
        'subtotal' => 0,
        'tax' => 0,
        'discount' => 0,
        'refund' => 0,
        'credit' => 0,
        'total' => 0
    ];
    
    // Patient rows
    foreach ($report_data['patient_rows'] as $patient) {
        $details = $patient['details'] ?? initializePatientDetails();
        $actionCode = $details['visit_type'] ?? '-';
        $semaDose = !empty($details['sema_doses']) ? implode(', ', $details['sema_doses']) : '';
        $tirzDose = !empty($details['tirz_doses']) ? implode(', ', $details['tirz_doses']) : '';
        
        // Accumulate totals
        $csvTotals['ov'] += floatval($details['ov_amount'] ?? 0);
        $csvTotals['bw'] += floatval($details['bw_amount'] ?? 0);
        $csvTotals['lipo_admin'] += floatval($details['lipo_admin_count'] ?? 0);
        $csvTotals['lipo_home'] += floatval($details['lipo_takehome_count'] ?? 0);
        $csvTotals['lipo_amount'] += floatval($details['lipo_amount'] ?? 0);
        $csvTotals['lipo_purchased'] += floatval($details['lipo_purchased_count'] ?? 0);
        $csvTotals['sema_admin'] += floatval($details['sema_admin_count'] ?? 0);
        $csvTotals['sema_home'] += floatval($details['sema_takehome_count'] ?? 0);
        $csvTotals['sema_amount'] += floatval($details['sema_amount'] ?? 0);
        $csvTotals['sema_purchased'] += floatval($details['sema_purchased_count'] ?? 0);
        $csvTotals['tirz_admin'] += floatval($details['tirz_admin_count'] ?? 0);
        $csvTotals['tirz_home'] += floatval($details['tirz_takehome_count'] ?? 0);
        $csvTotals['tirz_amount'] += floatval($details['tirz_amount'] ?? 0);
        $csvTotals['tirz_purchased'] += floatval($details['tirz_purchased_count'] ?? 0);
        $csvTotals['afterpay'] += floatval($details['afterpay_fee'] ?? 0);
        $csvTotals['supp_amount'] += floatval($details['supplement_amount'] ?? 0);
        $csvTotals['supp_count'] += floatval($details['supplement_count'] ?? 0);
        $csvTotals['drink_amount'] += floatval($details['drink_amount'] ?? 0);
        $csvTotals['drink_count'] += floatval($details['drink_count'] ?? 0);
        $csvTotals['subtotal'] += floatval($details['subtotal'] ?? 0);
        $csvTotals['tax'] += floatval($details['tax_amount'] ?? 0);
        $csvTotals['discount'] += floatval($details['discount_amount'] ?? 0);
        $csvTotals['refund'] += floatval($details['refund_amount'] ?? 0);
        $csvTotals['credit'] += floatval($details['credit_amount'] ?? 0);
        $csvTotals['total'] += floatval($details['total_amount'] ?? $patient['total_spent']);
        $totalAmount = number_format(
            floatval($details['total_amount'] ?? $patient['total_spent']),
            2
        );

        // Keep override notes in a separate CSV column (do NOT append into Total)
        $overrideNotes = $details['price_override_notes'] ?? '';
        $overrideNotes = preg_replace("/\r\n|\r|\n/", " ", (string)$overrideNotes);
        
        fputcsv($output, [
            $patient['order_number'],
            $patient['name'],
            $actionCode,
            number_format(floatval($details['ov_amount'] ?? 0), 2),
            number_format(floatval($details['bw_amount'] ?? 0), 2),
            floatval($details['lipo_admin_count'] ?? 0),
            floatval($details['lipo_takehome_count'] ?? 0),
            number_format(floatval($details['lipo_amount'] ?? 0), 2),
            floatval($details['lipo_purchased_count'] ?? 0),
            floatval($details['sema_admin_count'] ?? 0),
            floatval($details['sema_takehome_count'] ?? 0),
            number_format(floatval($details['sema_amount'] ?? 0), 2),
            floatval($details['sema_purchased_count'] ?? 0),
            $semaDose,
            floatval($details['tirz_admin_count'] ?? 0),
            floatval($details['tirz_takehome_count'] ?? 0),
            number_format(floatval($details['tirz_amount'] ?? 0), 2),
            floatval($details['tirz_purchased_count'] ?? 0),
            $tirzDose,
            number_format(floatval($details['afterpay_fee'] ?? 0), 2),
            number_format(floatval($details['supplement_amount'] ?? 0), 2),
            floatval($details['supplement_count'] ?? 0),
            number_format(floatval($details['drink_amount'] ?? 0), 2),
            floatval($details['drink_count'] ?? 0),
            number_format(floatval($details['subtotal'] ?? 0), 2),
            number_format(floatval($details['tax_amount'] ?? 0), 2),
            number_format(floatval($details['discount_amount'] ?? 0), 2),
            number_format(floatval($details['refund_amount'] ?? 0), 2),
            number_format(floatval($details['credit_amount'] ?? 0), 2),
            $totalAmount,
            $overrideNotes
        ]);
        
    }
    
    // Add totals row
    fputcsv($output, ['TOTALS', '', '', 
        number_format($csvTotals['ov'], 2),
        number_format($csvTotals['bw'], 2),
        $csvTotals['lipo_admin'],
        $csvTotals['lipo_home'],
        number_format($csvTotals['lipo_amount'], 2),
        $csvTotals['lipo_purchased'],
        $csvTotals['sema_admin'],
        $csvTotals['sema_home'],
        number_format($csvTotals['sema_amount'], 2),
        $csvTotals['sema_purchased'],
        '',
        $csvTotals['tirz_admin'],
        $csvTotals['tirz_home'],
        number_format($csvTotals['tirz_amount'], 2),
        $csvTotals['tirz_purchased'],
        '',
        number_format($csvTotals['afterpay'], 2),
        number_format($csvTotals['supp_amount'], 2),
        $csvTotals['supp_count'],
        number_format($csvTotals['drink_amount'], 2),
        $csvTotals['drink_count'],
        number_format($csvTotals['subtotal'], 2),
        number_format($csvTotals['tax'], 2),
        number_format($csvTotals['discount'], 2),
        number_format($csvTotals['refund'], 2),
        number_format($csvTotals['credit'], 2),
        number_format($csvTotals['total'], 2),
        ''
    ]);
    
    fputcsv($output, []);
    fputcsv($output, []);
    
    // ===== SHEET 2: DAILY BREAKDOWN =====
    if ($form_report_type === 'daily' && !empty($report_data['daily_breakdown']['rows'])) {
        fputcsv($output, ['=== DAILY BREAKDOWN ===']);
        fputcsv($output, []);
        
        $breakdownHeaders = [
            'Day of week & date',
            'Semaglutide - New Pts', 'Semaglutide - New Revenue',
            'Semaglutide - FU Pts', 'Semaglutide - FU Revenue',
            'Semaglutide - Total Pts', 'Semaglutide - Total Revenue',
            'Tirzepatide - New Pts', 'Tirzepatide - New Revenue',
            'Tirzepatide - FU Pts', 'Tirzepatide - FU Revenue',
            'Tirzepatide - Total Pts', 'Tirzepatide - Total Revenue',
            'Pills - New Pts', 'Pills - New Revenue',
            'Pills - FU Pts', 'Pills - FU Revenue',
            'Pills - Total Pts', 'Pills - Total Revenue',
            'Testosterone - New Pts', 'Testosterone - New Revenue',
            'Testosterone - FU Pts', 'Testosterone - FU Revenue',
            'Testosterone - Total Pts', 'Testosterone - Total Revenue'
        ];
        fputcsv($output, $breakdownHeaders);
        
        $dailyBreakdown = $report_data['daily_breakdown'];
        foreach ($dailyBreakdown['rows'] as $row) {
            fputcsv($output, [
                $row['display_date'],
                $row['sema_new_pts'], number_format($row['sema_new_rev'], 2),
                $row['sema_fu_pts'], number_format($row['sema_fu_rev'], 2),
                $row['sg_total_pts'], number_format($row['sg_total_rev'], 2),
                $row['tirz_new_pts'], number_format($row['tirz_new_rev'], 2),
                $row['tirz_fu_pts'], number_format($row['tirz_fu_rev'], 2),
                $row['trz_total_pts'], number_format($row['trz_total_rev'], 2),
                $row['pills_new_pts'], number_format($row['pills_new_rev'], 2),
                $row['pills_fu_pts'], number_format($row['pills_fu_rev'], 2),
                $row['pills_total_pts'], number_format($row['pills_total_rev'], 2),
                $row['test_new_pts'], number_format($row['test_new_rev'], 2),
                $row['test_fu_pts'], number_format($row['test_fu_rev'], 2),
                $row['test_total_pts'], number_format($row['test_total_rev'], 2)
            ]);
        }
        
        // Totals row
        fputcsv($output, ['TOTAL']);
        $totals = $dailyBreakdown['totals'];
        fputcsv($output, [
            '',
            $totals['sema_new_pts'], number_format($totals['sema_new_rev'], 2),
            $totals['sema_fu_pts'], number_format($totals['sema_fu_rev'], 2),
            $totals['sg_total_pts'], number_format($totals['sg_total_rev'], 2),
            $totals['tirz_new_pts'], number_format($totals['tirz_new_rev'], 2),
            $totals['tirz_fu_pts'], number_format($totals['tirz_fu_rev'], 2),
            $totals['trz_total_pts'], number_format($totals['trz_total_rev'], 2),
            $totals['pills_new_pts'], number_format($totals['pills_new_rev'], 2),
            $totals['pills_fu_pts'], number_format($totals['pills_fu_rev'], 2),
            $totals['pills_total_pts'], number_format($totals['pills_total_rev'], 2),
            $totals['test_new_pts'], number_format($totals['test_new_rev'], 2),
            $totals['test_fu_pts'], number_format($totals['test_fu_rev'], 2),
            $totals['test_total_pts'], number_format($totals['test_total_rev'], 2)
        ]);
        
        fputcsv($output, []);
        fputcsv($output, []);
    }
    
    // ===== SHEET 3: MONTHLY REVENUE GRID =====
    if ($form_report_type === 'monthly' && !empty($report_data['monthly_revenue_grid']['rows'])) {
        fputcsv($output, ['=== MONTHLY REVENUE BREAKDOWN ===']);
        fputcsv($output, ['Month: ' . $month_year]);
        fputcsv($output, []);
        
        $monthlyHeaders = [
            'Date', 'Label', 'Running Totals',
            'Office Visit', 'LAB', 'LIPO Inj', 'Semaglutide', 'Tirzepatide', 'Testosterone',
            'AfterPay', 'Supplements', 'Protein Drinks', 'Taxes', 'Total'
        ];
        fputcsv($output, $monthlyHeaders);
        
        $monthlyGrid = $report_data['monthly_revenue_grid'];
        foreach ($monthlyGrid['rows'] as $row) {
            fputcsv($output, [
                $row['date_label'],
                $row['label'],
                number_format($row['running_total'], 2),
                number_format($row['office_visit'], 2),
                number_format($row['lab'], 2),
                number_format($row['lipo'], 2),
                number_format($row['sema'], 2),
                number_format($row['tirz'], 2),
                number_format($row['testosterone'], 2),
                number_format($row['afterpay'], 2),
                number_format($row['supplements'], 2),
                number_format($row['protein'], 2),
                number_format($row['taxes'], 2),
                number_format($row['total'], 2)
            ]);
        }
        
        // Running totals row
        fputcsv($output, ['Running Totals', 'TOTAL']);
        $monthlyTotals = $monthlyGrid['totals'];
        fputcsv($output, [
            '',
            '',
            number_format($monthlyTotals['running_total'], 2),
            number_format($monthlyTotals['office_visit'], 2),
            number_format($monthlyTotals['lab'], 2),
            number_format($monthlyTotals['lipo'], 2),
            number_format($monthlyTotals['sema'], 2),
            number_format($monthlyTotals['tirz'], 2),
            number_format($monthlyTotals['testosterone'], 2),
            number_format($monthlyTotals['afterpay'], 2),
            number_format($monthlyTotals['supplements'], 2),
            number_format($monthlyTotals['protein'], 2),
            number_format($monthlyTotals['taxes'], 2),
            number_format($monthlyTotals['total'], 2)
        ]);
        
        fputcsv($output, []);
        fputcsv($output, []);
    }
    
    // ===== SHEET 4: SUMMARY STATISTICS =====
    fputcsv($output, ['=== SUMMARY STATISTICS ===']);
    fputcsv($output, []);
    fputcsv($output, ['Metric', 'Value']);
    fputcsv($output, ['Total Revenue', number_format($report_data['total_revenue'], 2)]);
    fputcsv($output, ['Net Revenue', number_format($report_data['net_revenue'], 2)]);
    fputcsv($output, ['Purchase Revenue', number_format($report_data['purchase_revenue'] ?? 0, 2)]);
    fputcsv($output, ['Dispense Revenue', number_format($report_data['dispense_revenue'] ?? 0, 2)]);
    fputcsv($output, ['Administer Revenue', number_format($report_data['administer_revenue'] ?? 0, 2)]);
    fputcsv($output, ['Refunds Total', number_format($report_data['refunds_total'] ?? 0, 2)]);
    fputcsv($output, ['Total Patients', count($report_data['patient_rows'])]);
    fputcsv($output, ['New Patients', $report_data['new_patients'] ?? 0]);
    fputcsv($output, ['Returning Patients', $report_data['returning_patients'] ?? 0]);
    fputcsv($output, ['Total Transactions', count($report_data['transactions'] ?? [])]);
    fputcsv($output, []);
    
    fclose($output);
    exit;
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Enhanced DCR Report - OpenEMR</title>
    <?php Header::setupHeader(['datetime-picker', 'datatables', 'datatables-bs']); ?>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        
        body { 
            font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Arial, sans-serif; 
            background: #f8f9fa; 
            padding: 0;
            margin: 0;
        }
        
        .dcr-container { 
            max-width: 100%; 
            margin: 0; 
            background: white;
        }
        
        .dcr-header { 
            background: #fff; 
            color: #333; 
            padding: 20px 30px; 
            border-bottom: 1px solid #e0e0e0;
        }
        
        .dcr-title { 
            font-size: 24px; 
            font-weight: 600; 
            margin-bottom: 5px;
            color: #1a1a1a;
        }
        
        .dcr-subtitle { 
            font-size: 14px; 
            color: #666;
        }
        
        .dcr-controls { 
            padding: 20px 30px; 
            background: #fff; 
            border-bottom: 1px solid #e0e0e0;
        }
        
        .controls-grid { 
            display: grid; 
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); 
            gap: 15px; 
            margin-bottom: 15px;
        }
        
        .control-group label { 
            display: block; 
            font-weight: 500; 
            margin-bottom: 6px; 
            color: #333;
            font-size: 13px;
        }
        
        .control-group input,
        .control-group select { 
            width: 100%; 
            padding: 8px 12px; 
            border: 1px solid #ddd; 
            border-radius: 4px; 
            font-size: 14px;
            background: #fff;
        }
        
        .control-group input:focus,
        .control-group select:focus { 
            outline: none; 
            border-color: #007bff; 
            box-shadow: 0 0 0 2px rgba(0, 123, 255, 0.1);
        }
        
        .button-group { 
            display: flex; 
            gap: 10px; 
            flex-wrap: wrap;
        }
        
        .btn { 
            padding: 8px 16px; 
            border: 1px solid transparent; 
            border-radius: 4px; 
            font-weight: 500; 
            cursor: pointer; 
            font-size: 14px;
            text-decoration: none;
            display: inline-block;
            transition: all 0.15s;
        }
        
        .btn-primary { 
            background: #007bff; 
            color: white;
            border-color: #007bff;
        }
        
        .btn-primary:hover { 
            background: #0056b3; 
            border-color: #0056b3;
        }
        
        .btn-success { 
            background: #28a745; 
            color: white;
            border-color: #28a745;
        }
        
        .btn-success:hover { 
            background: #218838;
            border-color: #1e7e34;
        }
        
        .btn-info { 
            background: #17a2b8; 
            color: white;
            border-color: #17a2b8;
        }
        
        .btn-info:hover { 
            background: #138496;
            border-color: #117a8b;
        }
        
        .dcr-content { 
            padding: 20px;
            background: #ffffff;
        }
        
        .stats-grid { 
            display: grid; 
            grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); 
            gap: 15px; 
            margin-bottom: 25px;
        }
        
        .stat-card { 
            background: #fff; 
            padding: 18px; 
            border-radius: 4px; 
            border: 1px solid #e0e0e0;
        }
        
        .stat-label { 
            font-size: 12px; 
            color: #666; 
            margin-bottom: 8px; 
            font-weight: 500;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }
        
        .stat-value { 
            font-size: 24px; 
            font-weight: 600;
            color: #1a1a1a;
        }
        
        .stat-card.revenue .stat-value { color: #007bff; }
        .stat-card.purchase .stat-value { color: #28a745; }
        .stat-card.dispense .stat-value { color: #17a2b8; }
        .stat-card.administer .stat-value { color: #fd7e14; }
        .stat-card.patients .stat-value { color: #6610f2; }
        .stat-card.transactions .stat-value { color: #6c757d; }
        
        .section { 
            margin-bottom: 25px; 
            background: #fff; 
            border-radius: 4px; 
            padding: 20px; 
            border: 1px solid #e0e0e0;
        }
        
        .section-title { 
            font-size: 16px; 
            font-weight: 600; 
            margin-bottom: 15px; 
            color: #333;
            padding-bottom: 8px;
            border-bottom: 1px solid #e0e0e0;
        }
        
        .data-table { 
            width: 100%; 
            border-collapse: collapse; 
            background: white; 
            font-size: 13px;
        }
        
        .data-table thead { 
            background: #f8f9fa; 
            color: #333;
        }
        
        .data-table th { 
            padding: 10px 12px; 
            text-align: left; 
            font-weight: 600; 
            font-size: 12px;
            border-bottom: 2px solid #dee2e6;
        }
        
        .data-table td { 
            padding: 10px 12px; 
            border-bottom: 1px solid #e9ecef; 
            font-size: 13px;
        }
        
        .data-table tbody tr:hover { 
            background: #f8f9fa;
        }
        
        /* Excel-like spreadsheet styling */
        .excel-container {
            background: #ffffff;
            padding: 20px;
            font-family: 'Segoe UI', Arial, sans-serif;
        }
        
        .excel-header {
            margin-bottom: 20px;
            display: flex;
            align-items: flex-start;
            gap: 30px;
        }
        
        .excel-facility-name {
            font-size: 18px;
            font-weight: bold;
            color: #000000;
        }
        
        .excel-summary-box {
            display: flex;
            gap: 20px;
        }
        
        .excel-summary-value {
            font-size: 14px;
            font-weight: 600;
            color: #000000;
        }
        
        .excel-top-summary-row th {
            background: #b8cce4;
            border: 1px solid #95b3d7;
            font-weight: 600;
            font-size: 10px;
            text-align: center;
            padding: 6px 4px;
        }
        
        .excel-top-summary-cell {
            background: #dfe7f3 !important;
            color: #000000;
            text-transform: uppercase;
            letter-spacing: 0.05em;
        }
        
        .excel-top-summary-value {
            display: block;
            margin-top: 3px;
            font-size: 12px;
            font-weight: 700;
        }
        
        .excel-facility-title-row th {
            background: #ffffff;
            border: 1px solid #95b3d7;
            padding: 8px 6px;
        }
        
        .excel-facility-title-cell {
            font-size: 18px;
            font-weight: 700;
            text-decoration: underline;
            text-align: left;
            color: #000000;
        }
        
        .excel-title-cell {
            font-size: 18px;
            font-weight: 700;
            text-align: center;
            letter-spacing: 0.1em;
            color: #000000;
        }
        
        .excel-breakdown-table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 12px;
            font-size: 11px;
            font-family: 'Segoe UI', Arial, sans-serif;
        }
        
        .excel-breakdown-section {
            margin-top: 15px;
        }
        
        .excel-breakdown-table td {
            border: 1px solid #95b3d7;
            padding: 4px 6px;
            text-align: center;
            color: #000000;
            background: #ffffff;
            font-variant-numeric: tabular-nums;
            white-space: nowrap;
            min-width: 85px;
        }
        
        .excel-daily-scroll {
            overflow-x: auto;
            margin-top: 20px;
            border: 1px solid #95b3d7;
            padding: 8px;
            background: #ffffff;
        }
        
        .excel-daily-table {
            border-collapse: collapse;
            width: 1500px;
            min-width: 1500px;
            font-size: 11px;
            font-family: 'Segoe UI', Arial, sans-serif;
        }
        
        .excel-daily-table th,
        .excel-daily-table td {
            border: 1px solid #95b3d7;
            padding: 4px 6px;
            text-align: center;
            white-space: nowrap;
            font-variant-numeric: tabular-nums;
        }
        
        .excel-daily-table th {
            font-size: 10px;
            font-weight: 700;
        }
        
        .excel-daily-date {
            text-align: left !important;
            font-weight: 600;
            min-width: 220px;
        }
        
        .excel-daily-sema {
            background: #f4b084 !important;
            color: #000000;
        }
        
        .excel-daily-trz {
            background: #d8c1dd !important;
            color: #000000;
        }
        
        .excel-daily-pills {
            background: #9bc2e6 !important;
            color: #000000;
        }
        
        .excel-daily-test {
            background: #c5e0b4 !important;
            color: #000000;
        }
        
        .excel-daily-payment {
            background: #d9e1f2 !important;
            color: #000000;
            font-weight: 600;
        }
        
        .excel-daily-total-row td {
            color: #c00000;
            font-weight: 700;
        }
        
        .excel-daily-average-row td {
            color: #c00000;
            font-style: italic;
            font-weight: 600;
        }
        
        .excel-label-cell {
            text-align: left;
            font-weight: 700;
        }
        
        .excel-value-cell {
            text-align: right;
            font-weight: 600;
        }
        
        .excel-orange-cell { background: #f4b084 !important; }
        .excel-blue-cell { background: #9bc2e6 !important; }
        .excel-pink-cell { background: #dab6d8 !important; }
        .excel-yellow-cell { background: #fff2cc !important; }
        .excel-green-cell { background: #92d050 !important; font-weight: 700; }
        
        .dcr-grid-table {
            width: 100%;
            border-collapse: collapse;
            background: #ffffff;
            font-size: 11px;
            font-family: 'Segoe UI', Arial, sans-serif;
            border: 1px solid #d0d7e5;
        }
        
        .dcr-grid-table th,
        .dcr-grid-table td {
            border: 1px solid #d0d7e5;
            padding: 4px 6px;
            font-size: 11px;
            font-variant-numeric: tabular-nums;
            white-space: nowrap;
            min-width: 85px;
        }
        
        .dcr-grid-table thead th {
            background: #d9e1f2;
            color: #000000;
            font-weight: 700;
            text-align: center;
            font-size: 10px;
            padding: 6px 4px;
            border: 1px solid #95b3d7;
        }
        
        .dcr-grid-table thead tr:first-child th {
            background: #b8cce4;
            border: 1px solid #95b3d7;
        }
        
        /* Header color accents matching Excel */
        .dcr-grid-table th.header-b12 { background: #9bc2e6 !important; }
        .dcr-grid-table th.header-sema { background: #f4b084 !important; }
        .dcr-grid-table th.header-trz { background: #d8c1dd !important; }
        .dcr-grid-table th.header-card { background: #b8cce4 !important; }
        
        /* Patient name column - left aligned */
        .dcr-grid-table tbody td:nth-child(2) {
            text-align: left;
            font-weight: 600;
            color: #000000;
        }
        
        /* Sign in # column - center */
        .dcr-grid-table tbody td:first-child {
            text-align: center;
            font-weight: 600;
            color: #000000;
        }
        
        /* Action column - center */
        .dcr-grid-table tbody td:nth-child(3) {
            text-align: center;
        }
        
        /* All number/amount columns - right aligned */
        .dcr-grid-table tbody td:nth-child(n+4) {
            text-align: right;
        }
        
        .dcr-grid-table tbody td {
            background: #ffffff;
            color: #000000;
        }
        
        .dcr-grid-table tbody tr:nth-child(even) td {
            background: #f2f2f2;
        }
        
        .dcr-grid-table tbody tr:nth-child(even) td.col-card-punch,
        .dcr-grid-table tbody tr:nth-child(even) td.col-th,
        .dcr-grid-table tbody tr:nth-child(even) td.col-injection,
        .dcr-grid-table tbody tr:nth-child(even) td.col-count {
            background: #fff2cc;
        }
        
        .dcr-grid-table tfoot td {
            background: #d9e1f2;
            font-weight: 700;
            border: 1px solid #95b3d7;
            text-align: right;
        }
        
        .dcr-grid-table tfoot td:first-child,
        .dcr-grid-table tfoot td:nth-child(2),
        .dcr-grid-table tfoot td:nth-child(3) {
            text-align: left;
        }
        
        .amount-cell {
            text-align: right !important;
            font-weight: 400;
            color: #000000;
        }
        
        .number-cell {
            text-align: right !important;
            font-weight: 400;
            color: #000000;
        }
        
        .status-indicator {
            display: inline-block;
            min-width: 20px;
            padding: 2px 4px;
            text-align: center;
            font-size: 11px;
            font-weight: 700;
            color: #000000;
            background: transparent;
            border: none;
        }
        
        .status-new {
            color: #000000;
        }
        
        .status-follow {
            color: #000000;
        }
        
        .status-shot {
            color: #000000;
        }
        
        /* Breakdown rows styling */
        .breakdown-row {
            background: #d9e1f2 !important;
            font-weight: 700;
            border: 1px solid #95b3d7;
        }
        
        .breakdown-label {
            text-align: left !important;
            font-weight: 700;
        }
        
        .dcr-summary-table {
            width: 100%;
            border-collapse: collapse;
            background: #fff;
            font-size: 12px;
            box-shadow: inset 0 0 0 1px #dde2ea;
        }
        
        .dcr-summary-table th,
        .dcr-summary-table td {
            border: 1px solid #d7dce3;
            padding: 6px 10px;
            text-align: center;
            font-variant-numeric: tabular-nums;
        }
        
        .dcr-summary-table thead th {
            background: #edf1f7;
            color: #2f3e4d;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            font-size: 11px;
            font-weight: 600;
        }
        
        .dcr-summary-table tbody td:first-child {
            text-align: left;
            font-weight: 600;
            color: #2f3e4d;
        }
        
        .dcr-summary-table tfoot td {
            background: #f4f6fb;
            font-weight: 600;
        }
        
        .badge { 
            padding: 3px 8px; 
            border-radius: 3px; 
            font-size: 11px; 
            font-weight: 500;
            display: inline-block;
        }
        
        .badge-new { 
            background: #d4edda; 
            color: #155724;
            border: 1px solid #c3e6cb;
        }
        
        .badge-returning { 
            background: #d1ecf1; 
            color: #0c5460;
            border: 1px solid #bee5eb;
        }
        
        .badge-purchase { 
            background: #d4edda; 
            color: #155724;
            border: 1px solid #c3e6cb;
        }
        
        .badge-dispense { 
            background: #d1ecf1; 
            color: #0c5460;
            border: 1px solid #bee5eb;
        }
        
        .badge-administer { 
            background: #fff3cd; 
            color: #856404;
            border: 1px solid #ffeeba;
        }
        
        .amount-positive { 
            color: #28a745; 
            font-weight: 600;
        }
        
        .amount-negative { 
            color: #dc3545; 
            font-weight: 600;
        }
        
        .section-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 15px;
            padding-bottom: 8px;
            border-bottom: 1px solid #e0e0e0;
            width: 100%;
        }
        
        .section-title-flex {
            font-size: 16px; 
            font-weight: 600; 
            color: #333;
            margin: 0;
            flex: 0 0 auto;
        }
        
        .download-btn {
            padding: 6px 12px;
            background: #fff;
            border: 1px solid #ddd;
            border-radius: 4px;
            font-size: 12px;
            font-weight: 500;
            color: #333;
            cursor: pointer;
            transition: all 0.15s;
            text-decoration: none;
            display: inline-block;
            margin-left: auto;
            flex-shrink: 0;
        }
        
        .download-btn:hover {
            background: #f8f9fa;
            border-color: #007bff;
            color: #007bff;
        }
        
        .download-btn:before {
            content: '⬇ ';
        }
        
        @media print {
            @page {
                size: A4 landscape;
                margin: 10mm;
            }
            
            * {
                -webkit-print-color-adjust: exact !important;
                color-adjust: exact !important;
                print-color-adjust: exact !important;
            }
            
            body { 
                background: white !important; 
                padding: 0 !important; 
                margin: 0 !important;
                font-size: 9pt !important;
            }
            
            .dcr-controls, 
            .button-group, 
            .download-btn,
            .btn,
            button { 
                display: none !important; 
            }
            
            .dcr-container { 
                box-shadow: none !important;
                padding: 0 !important;
                margin: 0 !important;
                max-width: 100% !important;
            }
            
            .excel-container {
                padding: 0 !important;
                page-break-inside: avoid;
            }
            
            .dcr-grid-table {
                font-size: 7pt !important;
                width: 100% !important;
                border-collapse: collapse !important;
                table-layout: auto !important;
                page-break-inside: auto;
            }
            
            .dcr-grid-table th,
            .dcr-grid-table td {
                padding: 2px 3px !important;
                font-size: 7pt !important;
                border: 0.5pt solid #000 !important;
                min-width: auto !important;
                white-space: nowrap !important;
                overflow: visible !important;
            }
            
            .dcr-grid-table thead {
                display: table-header-group !important;
            }
            
            .dcr-grid-table tfoot {
                display: table-footer-group !important;
            }
            
            .dcr-grid-table tr {
                page-break-inside: avoid;
            }
            
            .excel-daily-scroll,
            .excel-month-scroll {
                overflow: visible !important;
                page-break-inside: avoid;
            }
            
            .excel-daily-table,
            .excel-month-table {
                font-size: 8pt !important;
                width: 100% !important;
                page-break-inside: avoid;
            }
            
            .excel-daily-table th,
            .excel-daily-table td,
            .excel-month-table th,
            .excel-month-table td {
                padding: 3px 4px !important;
                font-size: 8pt !important;
                border: 0.5pt solid #000 !important;
            }
            
            .excel-top-summary-row,
            .excel-facility-title-row {
                page-break-after: avoid;
            }
            
            .section {
                page-break-inside: avoid;
                margin-bottom: 5mm;
            }
            
            /* Ensure colors print */
            .header-b12,
            .header-sema,
            .header-trz,
            .header-card {
                background-color: #4472c4 !important;
                color: white !important;
                -webkit-print-color-adjust: exact !important;
            }
            
            .excel-orange-cell,
            .excel-daily-sema {
                background-color: #f4b084 !important;
                -webkit-print-color-adjust: exact !important;
            }
            
            .excel-blue-cell,
            .excel-daily-pills {
                background-color: #8faadc !important;
                -webkit-print-color-adjust: exact !important;
            }
            
            .excel-pink-cell,
            .excel-daily-trz {
                background-color: #d9d2e9 !important;
                -webkit-print-color-adjust: exact !important;
            }
            
            .excel-yellow-cell,
            .excel-daily-test {
                background-color: #fff2cc !important;
                -webkit-print-color-adjust: exact !important;
            }
            
            .excel-green-cell {
                background-color: #c6e0b4 !important;
                -webkit-print-color-adjust: exact !important;
            }
        }
        
        @media (max-width: 768px) {
            .stats-grid { grid-template-columns: 1fr; }
            .controls-grid { grid-template-columns: 1fr; }
            .button-group { flex-direction: column; }
            .btn { width: 100%; }
        }
        
        .excel-daily-test {
            background: #c5e0b4 !important;
            color: #000000;
        }
        
        .excel-month-scroll {
            overflow-x: auto;
            margin-top: 20px;
            border: 1px solid #95b3d7;
            padding: 8px;
            background: #ffffff;
        }
        
        .excel-month-table {
            border-collapse: collapse;
            width: 1400px;
            min-width: 1400px;
            font-size: 11px;
            font-family: 'Segoe UI', Arial, sans-serif;
        }
        
        .excel-month-table th,
        .excel-month-table td {
            border: 1px solid #95b3d7;
            padding: 4px 6px;
            text-align: right;
            white-space: nowrap;
            font-variant-numeric: tabular-nums;
        }
        
        .excel-month-table th {
            background: #f2f2a0;
            color: #000000;
            font-size: 10px;
            font-weight: 700;
            text-transform: uppercase;
        }
        
        .excel-month-table td:first-child,
        .excel-month-table th:first-child {
            text-align: left;
        }
        
        .excel-month-table td:nth-child(2),
        .excel-month-table th:nth-child(2) {
            text-align: center;
        }
        
        .excel-month-running-row td {
            background: #ffe599;
            font-weight: 700;
        }
        
        .excel-month-total-col {
            background: #b7dee8;
            font-weight: 700;
        }
        
        .excel-month-table tbody tr:nth-child(odd):not(.excel-month-running-row) td {
            background: #fff2cc;
        }
        
        .excel-month-table tbody tr:nth-child(even):not(.excel-month-running-row) td {
            background: #fef6d9;
        }
        
        .excel-month-table td {
            color: #000000;
        }
        
        .excel-month-table td.amount-zero {
            color: #444444;
        }
        
        .excel-month-table td.total-cell {
            font-weight: 700;
        }
        
        .excel-month-table td.running-total-cell {
            font-weight: 600;
            color: #c00000;
        }
        
        .excel-daily-total-row td {
            color: #c00000;
            font-weight: 700;
        }
        
        /* Tab Styles */
        .dcr-tabs {
            display: flex;
            border-bottom: 2px solid #95b3d7;
            margin-bottom: 20px;
            background: #ffffff;
        }
        
        .dcr-tab {
            padding: 12px 24px;
            background: #f2f2f2;
            border: 1px solid #95b3d7;
            border-bottom: none;
            cursor: pointer;
            font-weight: 600;
            font-size: 14px;
            color: #333;
            margin-right: 4px;
            border-top-left-radius: 4px;
            border-top-right-radius: 4px;
            transition: all 0.2s;
        }
        
        .dcr-tab:hover {
            background: #e0e0e0;
        }
        
        .dcr-tab.active {
            background: #ffffff;
            color: #000;
            border-bottom: 2px solid #ffffff;
            margin-bottom: -2px;
            position: relative;
            z-index: 1;
        }
        
        .dcr-tab-content {
            display: none;
        }
        
        .dcr-tab-content.active {
            display: block;
        }
    </style>
</head>
<body>
    <div class="dcr-container">
        <!-- Header -->
        <div class="dcr-header">
            <h1 class="dcr-title">DCR - Daily Collection Report</h1>
            <p class="dcr-subtitle">Financial & Operations Summary</p>
        </div>
        
        <!-- Controls -->
        <div class="dcr-controls">
            <form method="POST" action="">
                <input type="hidden" name="csrf_token_form" value="<?php echo attr(CsrfUtils::collectCsrfToken()); ?>" />
                
                <div class="controls-grid">
                    <div class="control-group" id="form_date_group" style="<?php echo $form_report_type === 'monthly' ? 'display:none;' : ''; ?>">
                        <label for="form_date">From Date:</label>
                        <input type="date" id="form_date" name="form_date" value="<?php echo $form_date; ?>">
                    </div>
                    
                    <div class="control-group" id="form_to_date_group" style="<?php echo $form_report_type === 'monthly' ? 'display:none;' : ''; ?>">
                        <label for="form_to_date">To Date:</label>
                        <input type="date" id="form_to_date" name="form_to_date" value="<?php echo $form_to_date; ?>">
                    </div>
                    
                    <div class="control-group" id="form_month_group" style="<?php echo $form_report_type === 'monthly' ? '' : 'display:none;'; ?>">
                         <label for="form_month">Month:</label>
                         <input type="month" id="form_month" name="form_month" value="<?php echo attr($form_month ?: date('Y-m')); ?>">
                     </div>
                    
                    <div class="control-group">
                        <label for="form_facility">Facility:</label>
                        <?php dropdown_facility($form_facility, 'form_facility', true); ?>
                    </div>
                    
                    <div class="control-group">
                        <label for="form_medicine">Medicine Filter:</label>
                        <select id="form_medicine" name="form_medicine" class="form-control">
                            <option value="">-- All Medicines --</option>
                            <?php foreach ($available_medicines as $medicine): ?>
                                <option value="<?php echo attr($medicine['drug_id']); ?>" 
                                        <?php echo $form_medicine == $medicine['drug_id'] ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($medicine['name']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    
                    <div class="control-group">
                        <label for="form_payment_method">Payment Method:</label>
                        <select id="form_payment_method" name="form_payment_method" class="form-control">
                            <option value="">-- All Payment Methods --</option>
                            <option value="credit_card" <?php echo $form_payment_method === 'credit_card' ? 'selected' : ''; ?>>Credit Card</option>
                            <option value="cash" <?php echo $form_payment_method === 'cash' ? 'selected' : ''; ?>>Cash</option>
                            <option value="credit" <?php echo $form_payment_method === 'credit' ? 'selected' : ''; ?>>Credit</option>
                            <option value="check" <?php echo $form_payment_method === 'check' ? 'selected' : ''; ?>>Check</option>
                        </select>
                    </div>
                    
                    <div class="control-group">
                        <label for="form_report_type">Report Type:</label>
                        <select id="form_report_type" name="form_report_type">
                            <option value="daily" <?php echo $form_report_type === 'daily' ? 'selected' : ''; ?>>Daily Breakdown</option>
                            <option value="monthly" <?php echo $form_report_type === 'monthly' ? 'selected' : ''; ?>>Monthly Breakdown</option>
                         </select>
                    </div>
                </div>
                
                <div class="button-group">
                    <button type="submit" class="btn btn-primary">Generate Report</button>
                    <button type="submit" name="form_export" value="csv" class="btn btn-success">Export to CSV</button>
                    <button type="button" onclick="window.print()" class="btn btn-info">Print Report</button>
                </div>
            </form>
        </div>
        
        <!-- Status Banner -->
        <div style="background: #f8f9fa; border-top: 1px solid #e0e0e0; border-bottom: 1px solid #e0e0e0; padding: 12px 30px; margin: 0;">
            <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 15px; font-size: 13px;">
                <div style="color: #666;">
                    Generated: <?php echo date('M d, Y \a\t H:i:s', strtotime($report_generated_at)); ?>
                </div>
                <div style="display: flex; gap: 20px; color: #333;">
                    <span><strong><?php echo count($report_data['transactions']); ?></strong> transactions</span>
                    <span><strong><?php echo count($report_data['unique_patients']); ?></strong> patients</span>
                    <span><strong><?php echo count($report_data['medicines']); ?></strong> medicines</span>
                </div>
            </div>
            <div style="margin-top: 4px; font-size: 12px; color: #666;">
                <strong>Date Range:</strong> <?php echo $date_formatted; ?> to <?php echo $to_date_formatted; ?>
                <?php if ($form_facility): ?>
                    | <strong>Facility:</strong> <?php 
                        try {
                            $stmt = sqlStatement("SELECT name FROM facility WHERE id = ?", [$form_facility]);
                            if ($stmt) {
                                $fac_name = sqlFetchArray($stmt);
                                if ($fac_name && isset($fac_name['name'])) {
                                    echo htmlspecialchars($fac_name['name']);
                                } else {
                                    echo 'Unknown';
                                }
                            } else {
                                echo 'Unknown';
                            }
                        } catch (Exception $e) {
                            echo 'Unknown';
                        }
                    ?>
                <?php else: ?>
                    | <strong>Facility:</strong> All Facilities
                <?php endif; ?>
                <?php if ($form_medicine): ?>
                    | <strong>Medicine:</strong> <?php 
                        try {
                            $stmt = sqlStatement("SELECT name FROM drugs WHERE drug_id = ?", [$form_medicine]);
                            if ($stmt) {
                                $med_name = sqlFetchArray($stmt);
                                if ($med_name && isset($med_name['name'])) {
                                    echo htmlspecialchars($med_name['name']);
                                } else {
                                    echo 'Unknown';
                                }
                            } else {
                                echo 'Unknown';
                            }
                        } catch (Exception $e) {
                            echo 'Unknown';
                        }
                    ?>
                <?php else: ?>
                    | <strong>Medicine:</strong> All Medicines
                <?php endif; ?>
                <?php if ($form_payment_method): ?>
                    | <strong>Payment:</strong> <?php echo htmlspecialchars(ucwords(str_replace('_', ' ', $form_payment_method))); ?>
                <?php endif; ?>
            </div>
        </div>
        
        <!-- Content -->
        <div class="dcr-content">
            <!-- Revenue Stats (Hidden for Excel view) -->
            <div class="stats-grid" style="display: none;">
                <div class="stat-card revenue">
                    <div class="stat-label">Total Revenue</div>
                    <div class="stat-value">$<?php echo number_format($report_data['total_revenue'], 2); ?></div>
                </div>
                
                <div class="stat-card revenue">
                    <div class="stat-label">Net Revenue</div>
                    <div class="stat-value">$<?php echo number_format($report_data['net_revenue'], 2); ?></div>
                    <div style="font-size: 11px; margin-top: 6px; color: #666;">
                        After Refunds
                    </div>
                </div>
                
                <div class="stat-card patients">
                    <div class="stat-label">Total Patients</div>
                    <div class="stat-value"><?php echo count($report_data['unique_patients']); ?></div>
                    <div style="font-size: 11px; margin-top: 6px; color: #666;">
                        New: <?php echo $report_data['new_patients']; ?> | 
                        Returning: <?php echo $report_data['returning_patients']; ?>
                    </div>
                </div>
                
                <div class="stat-card transactions">
                    <div class="stat-label">Transactions</div>
                    <div class="stat-value"><?php echo count($report_data['transactions']); ?></div>
                </div>
                
                <div class="stat-card dispense">
                    <div class="stat-label">Units Dispensed</div>
                    <div class="stat-value"><?php echo $report_data['marketplace_quantity']; ?></div>
                </div>
                
                <div class="stat-card administer">
                    <div class="stat-label">Units Administered</div>
                    <div class="stat-value"><?php echo $report_data['administered_quantity']; ?></div>
                </div>
            </div>
            
            <!-- Payment Method Breakdown (Hidden for Excel view) -->
            <?php if (!empty($report_data['payment_methods']) && !$form_payment_method): ?>
            <div class="section" style="display: none;">
                <div class="section-header">
                    <h2 class="section-title-flex">Payment Method Breakdown</h2>
                    <button class="download-btn" onclick="downloadPaymentMethodsCSV()">Download CSV</button>
                </div>
                <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 15px;">
                    <?php foreach ($report_data['payment_methods'] as $method_key => $method_data): ?>
                    <div style="background: #fff; padding: 15px; border: 1px solid #e0e0e0; border-radius: 4px;">
                        <div style="font-size: 12px; color: #666; margin-bottom: 8px; text-transform: uppercase; font-weight: 500;">
                            <?php echo htmlspecialchars(ucwords(str_replace('_', ' ', $method_key))); ?>
                        </div>
                        <div style="font-size: 24px; font-weight: 600; color: #007bff;">
                            $<?php echo number_format($method_data['total_revenue'], 2); ?>
                        </div>
                        <div style="font-size: 11px; margin-top: 6px; color: #666;">
                            <?php echo $method_data['transaction_count']; ?> transactions
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endif; ?>
            
            <!-- Additional Activities (Hidden for Excel view) -->
            <?php if (($report_data['transaction_counts']['medicine_switch'] ?? 0) > 0 || 
                      ($report_data['transaction_counts']['refund'] ?? 0) > 0 || 
                      ($report_data['transaction_counts']['credit_transfer'] ?? 0) > 0 ||
                      $report_data['refunds_total'] > 0 ||
                      $report_data['credits_transferred'] > 0): ?>
            <div class="section" style="display: none;">
                <h2 class="section-title">Additional Activities</h2>
                <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 15px;">
                    <?php if (($report_data['transaction_counts']['medicine_switch'] ?? 0) > 0): ?>
                    <div style="background: #fff; padding: 15px; border: 1px solid #e0e0e0; border-radius: 4px;">
                        <div style="font-size: 12px; color: #666; margin-bottom: 8px; text-transform: uppercase; font-weight: 500;">Medicine Switches</div>
                        <div style="font-size: 24px; font-weight: 600; color: #6c757d;"><?php echo $report_data['transaction_counts']['medicine_switch']; ?></div>
                    </div>
                    <?php endif; ?>
                    
                    <?php if (($report_data['transaction_counts']['refund'] ?? 0) > 0 || $report_data['refunds_total'] > 0): ?>
                    <div style="background: #fff; padding: 15px; border: 1px solid #e0e0e0; border-radius: 4px;">
                        <div style="font-size: 12px; color: #666; margin-bottom: 8px; text-transform: uppercase; font-weight: 500;">Refunds Processed</div>
                        <div style="font-size: 24px; font-weight: 600; color: #dc3545;"><?php echo $report_data['transaction_counts']['refund'] ?? 0; ?></div>
                        <div style="font-size: 11px; margin-top: 6px; color: #666;">
                            Total: $<?php echo number_format($report_data['refunds_total'], 2); ?>
                        </div>
                    </div>
                    <?php endif; ?>
                    
                    <?php if (($report_data['transaction_counts']['credit_transfer'] ?? 0) > 0 || $report_data['credits_transferred'] > 0): ?>
                    <div style="background: #fff; padding: 15px; border: 1px solid #e0e0e0; border-radius: 4px;">
                        <div style="font-size: 12px; color: #666; margin-bottom: 8px; text-transform: uppercase; font-weight: 500;">Credit Transfers</div>
                        <div style="font-size: 24px; font-weight: 600; color: #6610f2;"><?php echo $report_data['transaction_counts']['credit_transfer'] ?? 0; ?></div>
                        <div style="font-size: 11px; margin-top: 6px; color: #666;">
                            Total: $<?php echo number_format($report_data['credits_transferred'], 2); ?>
                        </div>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
            <?php endif; ?>
            
            <!-- Medicine Breakdown (Hidden for Excel view) -->
            <div class="section" style="display: none;">
                <div class="section-header">
                    <h2 class="section-title-flex">Medicine Sales Report</h2>
                    <button class="download-btn" onclick="downloadMedicinesCSV()">Download CSV</button>
                </div>
                <table class="data-table">
                    <thead>
                        <tr class="excel-top-summary-row">
                            <th colspan="5"></th>
                            <th colspan="6" class="excel-top-summary-cell">
                                Total REV
                                <span class="excel-top-summary-value">$<?php echo number_format($report_data['total_revenue'], 2); ?></span>
                            </th>
                            <th colspan="5" class="excel-top-summary-cell">
                                Shot Cards
                                <span class="excel-top-summary-value"><?php echo number_format((float)($glpCombined['cards_sold'] ?? 0), 0); ?></span>
                            </th>
                            <th colspan="5" class="excel-top-summary-cell">
                                SG Cards
                                <span class="excel-top-summary-value">$<?php echo number_format((float)($sema['injection_amount'] ?? 0), 2); ?></span>
                            </th>
                            <th colspan="5"></th>
                        </tr>
                        <tr class="excel-facility-title-row">
                            <th colspan="9" class="excel-facility-title-cell"><?php echo htmlspecialchars($facility_display_name); ?></th>
                            <th colspan="17" class="excel-title-cell">PATIENT DCR</th>
                        </tr>
                        <tr>
                            <th>Medicine Name</th>
                            <th>Category</th>
                            <th>Total Sold</th>
                            <th>Dispensed</th>
                            <th>Administered</th>
                            <th>Revenue</th>
                            <th>Patients</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($report_data['medicines'] as $medicine): ?>
                        <tr>
                            <td><strong><?php echo htmlspecialchars($medicine['name']); ?></strong></td>
                            <td><span class="badge badge-purchase"><?php echo htmlspecialchars($medicine['category']); ?></span></td>
                            <td><?php echo $medicine['total_quantity']; ?></td>
                            <td><?php echo $medicine['total_dispensed']; ?></td>
                            <td><?php echo $medicine['total_administered']; ?></td>
                            <td class="amount-positive">$<?php echo number_format($medicine['total_revenue'], 2); ?></td>
                            <td><?php echo count($medicine['patients']); ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            
            <!-- Excel-Style Patient Summary -->
            <div class="excel-container">
                <?php
                    // Determine facility display name
                    $facility_display_name = 'ALL FACILITIES';
                    if ($form_facility) {
                        try {
                            $stmt = sqlStatement("SELECT name FROM facility WHERE id = ?", [$form_facility]);
                            if ($stmt) {
                                $fac_name = sqlFetchArray($stmt);
                                if ($fac_name && isset($fac_name['name'])) {
                                    $facility_display_name = strtoupper($fac_name['name']);
                                }
                            }
                        } catch (Exception $e) {
                            // Ignore lookup errors; default label already set
                        }
                    }
                    
                    // Breakdown summaries for Sema, TRZ, Pills, etc.
                    $bd = $report_data['breakdown'] ?? initializeBreakdownStructure();
                    $sema = $bd['sema'];
                    $tirz = $bd['tirz'];
                    $pills = $bd['pills'];
                    $other = $bd['other'] ?? [
                        'new_patients' => 0,
                        'follow_patients' => 0,
                        'total_patients' => 0,
                        'new_revenue' => 0,
                        'follow_revenue' => 0,
                        'total_revenue' => 0,
                    ];
                    
                    $glpCombined = [
                        'new_patients' => ($sema['new_patients'] ?? 0) + ($tirz['new_patients'] ?? 0),
                        'new_revenue' => ($sema['new_revenue'] ?? 0.0) + ($tirz['new_revenue'] ?? 0.0),
                        'follow_patients' => ($sema['follow_patients'] ?? 0) + ($tirz['follow_patients'] ?? 0),
                        'follow_revenue' => ($sema['follow_revenue'] ?? 0.0) + ($tirz['follow_revenue'] ?? 0.0),
                        'total_patients' => ($sema['total_patients'] ?? 0) + ($tirz['total_patients'] ?? 0),
                        'total_revenue' => ($sema['total_revenue'] ?? 0.0) + ($tirz['total_revenue'] ?? 0.0),
                        'cards_sold' => $bd['sema_trz_cards_sold'] ?? 0
                    ];
                    
                    $overallTotals = [
                        'new_patients' => ($sema['new_patients'] ?? 0) + ($tirz['new_patients'] ?? 0) + ($pills['new_patients'] ?? 0) + ($other['new_patients'] ?? 0),
                        'new_revenue' => ($sema['new_revenue'] ?? 0.0) + ($tirz['new_revenue'] ?? 0.0) + ($pills['new_revenue'] ?? 0.0) + ($other['new_revenue'] ?? 0.0),
                        'follow_patients' => ($sema['follow_patients'] ?? 0) + ($tirz['follow_patients'] ?? 0) + ($pills['follow_patients'] ?? 0) + ($other['follow_patients'] ?? 0),
                        'follow_revenue' => ($sema['follow_revenue'] ?? 0.0) + ($tirz['follow_revenue'] ?? 0.0) + ($pills['follow_revenue'] ?? 0.0) + ($other['follow_revenue'] ?? 0.0),
                        'total_patients' => $bd['total_patients'] ?? (($sema['total_patients'] ?? 0) + ($tirz['total_patients'] ?? 0) + ($pills['total_patients'] ?? 0) + ($other['total_patients'] ?? 0)),
                        'total_revenue' => $bd['total_revenue'] ?? (($sema['total_revenue'] ?? 0.0) + ($tirz['total_revenue'] ?? 0.0) + ($pills['total_revenue'] ?? 0.0) + ($other['total_revenue'] ?? 0.0))
                    ];
                ?>
                
                <!-- Tab Navigation -->
                <div class="dcr-tabs">
                    <div class="dcr-tab active" onclick="switchDCRTab('patient-dcr', this)">Patient DCR</div>
                    <div class="dcr-tab" onclick="switchDCRTab('gross-count', this)">Gross Patient Count</div>
                    <div class="dcr-tab" onclick="switchDCRTab('deposit', this)">Deposit</div>
                    <div class="dcr-tab" onclick="switchDCRTab('revenue-breakdown', this)">Revenue Breakdown</div>
                    <div class="dcr-tab" onclick="switchDCRTab('shot-tracker', this)">Shot Tracker</div>
                </div>
                
                <!-- Tab 1: Patient DCR -->
                <div id="tab-patient-dcr" class="dcr-tab-content active">
                <?php
                    $gridTotals = [
                        'ov' => 0,
                        'bw' => 0,
                        'lipo_admin' => 0,
                        'lipo_home' => 0,
                        'lipo_amount' => 0,
                        'lipo_purchased' => 0,
                        'sema_admin' => 0,
                        'sema_home' => 0,
                        'sema_amount' => 0,
                        'sema_purchased' => 0,
                        'tirz_admin' => 0,
                        'tirz_home' => 0,
                        'tirz_amount' => 0,
                        'tirz_purchased' => 0,
                        'afterpay' => 0,
                        'supp_amount' => 0,
                        'supp_count' => 0,
                        'drink_amount' => 0,
                        'drink_count' => 0,
                        'subtotal' => 0,
                        'tax' => 0,
                        'discount' => 0,
                        'refund' => 0,
                        'credit' => 0,
                        'total' => 0,
                    ];
                ?>
                <div class="excel-daily-scroll">
                <table class="dcr-grid-table">
                    <thead>
                        <tr class="excel-top-summary-row">
                            <th colspan="5"></th>
                            <th colspan="6" class="excel-top-summary-cell">
                                Total REV
                                <span class="excel-top-summary-value">$<?php echo number_format($report_data['total_revenue'], 2); ?></span>
                            </th>
                            <th colspan="5" class="excel-top-summary-cell">
                                Shot Cards
                                <span class="excel-top-summary-value"><?php echo number_format((float)($glpCombined['cards_sold'] ?? 0), 0); ?></span>
                            </th>
                            <th colspan="5" class="excel-top-summary-cell">
                                SG Cards
                                <span class="excel-top-summary-value">$<?php echo number_format((float)($sema['injection_amount'] ?? 0), 2); ?></span>
                            </th>
                            <th colspan="5"></th>
                        </tr>
                        <tr class="excel-facility-title-row">
                            <th colspan="9" class="excel-facility-title-cell"><?php echo htmlspecialchars($facility_display_name); ?></th>
                            <th colspan="17" class="excel-title-cell">PATIENT DCR</th>
                        </tr>
                        <tr>
                            <th rowspan="2">Sign In #</th>
                            <th rowspan="2">Patient Name</th>
                            <th rowspan="2">Action</th>
                            <th rowspan="2">OV</th>
                            <th rowspan="2">BW</th>
                            <th colspan="4" class="header-b12">B12 Lipo Injection</th>
                            <th colspan="5" class="header-sema">Semaglutide</th>
                            <th colspan="5" class="header-trz">Tirzepatide</th>
                            <th rowspan="2">AfterPay Fee</th>
                            <th colspan="2">Supplements</th>
                            <th colspan="2">Protein Shakes</th>
                            <th rowspan="2">Subtotal</th>
                            <th rowspan="2">Tax</th>
                            <th rowspan="2">Discounts</th>
                            <th rowspan="2">Refunds</th>
                            <th rowspan="2">Credits</th>
                            <th rowspan="2">Total</th>
                        </tr>
                        <tr>
                            <th class="header-card">Card Punch #</th>
                            <th class="header-card">TH</th>
                            <th class="header-b12">B12 Lipo Injection</th>
                            <th class="header-b12">#</th>
                            <th class="header-sema">Card Punch #</th>
                            <th class="header-sema">TH</th>
                            <th class="header-sema">Sema Injection</th>
                            <th class="header-sema">#</th>
                            <th class="header-sema">DOSE (mg)</th>
                            <th class="header-trz">Card Punch #</th>
                            <th class="header-trz">TH</th>
                            <th class="header-trz">TRZ Injection</th>
                            <th class="header-trz">#</th>
                            <th class="header-trz">DOSE (mg)</th>
                            <th>Amount</th>
                            <th>#</th>
                            <th>Amount</th>
                            <th>#</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($report_data['patient_rows'])): ?>
                            <tr>
                                <td colspan="26" style="text-align:center; color:#6c757d; font-style: italic;">
                                    No patient data available for the selected filters.
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($report_data['patient_rows'] as $patient): ?>
                                <?php
                                    $details = $patient['details'] ?? initializePatientDetails();
                                    $actionCode = $details['visit_type'] ?? '-';
                                    $statusClass = ($actionCode === 'N')
    ? 'status-new'
    : (($actionCode === 'F') ? 'status-follow' : 'status-none');
                                    $semaDose = !empty($details['sema_doses']) ? implode(', ', $details['sema_doses']) : '';
                                    $tirzDose = !empty($details['tirz_doses']) ? implode(', ', $details['tirz_doses']) : '';
                                    
                                    $gridTotals['ov'] += floatval($details['ov_amount'] ?? 0);
                                    $gridTotals['bw'] += floatval($details['bw_amount'] ?? 0);
                                    $gridTotals['lipo_admin'] += floatval($details['lipo_admin_count'] ?? 0);
                                    $gridTotals['lipo_home'] += floatval($details['lipo_takehome_count'] ?? 0);
                                    $gridTotals['lipo_amount'] += floatval($details['lipo_amount'] ?? 0);
                                    $gridTotals['lipo_purchased'] += floatval($details['lipo_purchased_count'] ?? 0);
                                    $gridTotals['sema_admin'] += floatval($details['sema_admin_count'] ?? 0);
                                    $gridTotals['sema_home'] += floatval($details['sema_takehome_count'] ?? 0);
                                    $gridTotals['sema_amount'] += floatval($details['sema_amount'] ?? 0);
                                    $gridTotals['sema_purchased'] += floatval($details['sema_purchased_count'] ?? 0);
                                    $gridTotals['tirz_admin'] += floatval($details['tirz_admin_count'] ?? 0);
                                    $gridTotals['tirz_home'] += floatval($details['tirz_takehome_count'] ?? 0);
                                    $gridTotals['tirz_amount'] += floatval($details['tirz_amount'] ?? 0);
                                    $gridTotals['tirz_purchased'] += floatval($details['tirz_purchased_count'] ?? 0);
                                    $gridTotals['afterpay'] += floatval($details['afterpay_fee'] ?? 0);
                                    $gridTotals['supp_amount'] += floatval($details['supplement_amount'] ?? 0);
                                    $gridTotals['supp_count'] += floatval($details['supplement_count'] ?? 0);
                                    $gridTotals['drink_amount'] += floatval($details['drink_amount'] ?? 0);
                                    $gridTotals['drink_count'] += floatval($details['drink_count'] ?? 0);
                                    $gridTotals['subtotal'] += floatval($details['subtotal'] ?? 0);
                                    $gridTotals['tax'] += floatval($details['tax_amount'] ?? 0);
                                    $gridTotals['discount'] += floatval($details['discount_amount'] ?? 0);
                                    $gridTotals['refund'] += floatval($details['refund_amount'] ?? 0);
                                    $gridTotals['credit'] += floatval($details['credit_amount'] ?? 0);
                                    $gridTotals['total'] += floatval($details['total_amount'] ?? 0);
                                ?>
                                <tr>
                                    <td><?php echo $patient['order_number']; ?></td>
                                    <td><?php echo formatPatientNameExcel($patient['name']); ?></td>
                                    <td><span class="status-indicator <?php echo $statusClass; ?>"><?php echo htmlspecialchars($actionCode); ?></span></td>
                                    <td class="amount-cell"><?php echo formatCurrencyCell($details['ov_amount'] ?? 0); ?></td>
                                    <td class="amount-cell"><?php echo formatCurrencyCell($details['bw_amount'] ?? 0); ?></td>
                                    <td class="col-card-punch number-cell"><?php echo formatNumberCell($details['lipo_admin_count'] ?? 0); ?></td>
                                    <td class="col-th number-cell"><?php echo formatNumberCell($details['lipo_takehome_count'] ?? 0); ?></td>
                                    <td class="col-injection amount-cell"><?php echo formatCurrencyCell($details['lipo_amount'] ?? 0); ?></td>
                                    <td class="col-count number-cell"><?php echo formatNumberCell($details['lipo_purchased_count'] ?? 0); ?></td>
                                    <td class="col-card-punch number-cell"><?php echo formatNumberCell($details['sema_admin_count'] ?? 0); ?></td>
                                    <td class="col-th number-cell"><?php echo formatNumberCell($details['sema_takehome_count'] ?? 0); ?></td>
                                    <td class="col-injection amount-cell"><?php echo formatCurrencyCell($details['sema_amount'] ?? 0); ?></td>
                                    <td class="col-count number-cell"><?php echo formatNumberCell($details['sema_purchased_count'] ?? 0); ?></td>
                                    <td class="number-cell"><?php echo htmlspecialchars($semaDose); ?></td>
                                    <td class="col-card-punch number-cell"><?php echo formatNumberCell($details['tirz_admin_count'] ?? 0); ?></td>
                                    <td class="col-th number-cell"><?php echo formatNumberCell($details['tirz_takehome_count'] ?? 0); ?></td>
                                    <td class="col-injection amount-cell"><?php echo formatCurrencyCell($details['tirz_amount'] ?? 0); ?></td>
                                    <td class="col-count number-cell"><?php echo formatNumberCell($details['tirz_purchased_count'] ?? 0); ?></td>
                                    <td class="number-cell"><?php echo htmlspecialchars($tirzDose); ?></td>
                                    <td class="amount-cell"><?php echo formatCurrencyCell($details['afterpay_fee'] ?? 0); ?></td>
                                    <td class="col-injection amount-cell"><?php echo formatCurrencyCell($details['supplement_amount'] ?? 0); ?></td>
                                    <td class="col-count number-cell"><?php echo formatNumberCell($details['supplement_count'] ?? 0); ?></td>
                                    <td class="col-injection amount-cell"><?php echo formatCurrencyCell($details['drink_amount'] ?? 0); ?></td>
                                    <td class="col-count number-cell"><?php echo formatNumberCell($details['drink_count'] ?? 0); ?></td>
                                    <td class="amount-cell"><?php echo formatCurrencyCell($details['subtotal'] ?? 0); ?></td>
                                    <td class="amount-cell"><?php echo formatCurrencyCell($details['tax_amount'] ?? 0); ?></td>
                                    <td class="amount-cell"><?php echo formatCurrencyCell($details['discount_amount'] ?? 0); ?></td>
                                    <td class="amount-cell"><?php echo formatCurrencyCell($details['refund_amount'] ?? 0); ?></td>
                                    <td class="amount-cell"><?php echo formatCurrencyCell($details['credit_amount'] ?? 0); ?></td>
                                    <td class="amount-cell"><?php echo formatCurrencyCell($details['total_amount'] ?? $patient['total_spent']); ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                    <?php if (!empty($report_data['patient_rows'])): ?>
                    <tfoot>
                        <tr>
                            <td colspan="3" style="text-align:left; font-weight:700;">Totals</td>
                            <td class="amount-cell"><?php echo formatCurrencyCell($gridTotals['ov']); ?></td>
                            <td class="amount-cell"><?php echo formatCurrencyCell($gridTotals['bw']); ?></td>
                            <td class="col-card-punch number-cell"><?php echo formatNumberCell($gridTotals['lipo_admin']); ?></td>
                            <td class="col-th number-cell"><?php echo formatNumberCell($gridTotals['lipo_home']); ?></td>
                            <td class="col-injection amount-cell"><?php echo formatCurrencyCell($gridTotals['lipo_amount']); ?></td>
                            <td class="col-count number-cell"><?php echo formatNumberCell($gridTotals['lipo_purchased']); ?></td>
                            <td class="col-card-punch number-cell"><?php echo formatNumberCell($gridTotals['sema_admin']); ?></td>
                            <td class="col-th number-cell"><?php echo formatNumberCell($gridTotals['sema_home']); ?></td>
                            <td class="col-injection amount-cell"><?php echo formatCurrencyCell($gridTotals['sema_amount']); ?></td>
                            <td class="col-count number-cell"><?php echo formatNumberCell($gridTotals['sema_purchased']); ?></td>
                            <td></td>
                            <td class="col-card-punch number-cell"><?php echo formatNumberCell($gridTotals['tirz_admin']); ?></td>
                            <td class="col-th number-cell"><?php echo formatNumberCell($gridTotals['tirz_home']); ?></td>
                            <td class="col-injection amount-cell"><?php echo formatCurrencyCell($gridTotals['tirz_amount']); ?></td>
                            <td class="col-count number-cell"><?php echo formatNumberCell($gridTotals['tirz_purchased']); ?></td>
                            <td></td>
                            <td class="amount-cell"><?php echo formatCurrencyCell($gridTotals['afterpay']); ?></td>
                            <td class="col-injection amount-cell"><?php echo formatCurrencyCell($gridTotals['supp_amount']); ?></td>
                            <td class="col-count number-cell"><?php echo formatNumberCell($gridTotals['supp_count']); ?></td>
                            <td class="col-injection amount-cell"><?php echo formatCurrencyCell($gridTotals['drink_amount']); ?></td>
                            <td class="col-count number-cell"><?php echo formatNumberCell($gridTotals['drink_count']); ?></td>
                            <td class="amount-cell"><?php echo formatCurrencyCell($gridTotals['subtotal']); ?></td>
                            <td class="amount-cell"><?php echo formatCurrencyCell($gridTotals['tax']); ?></td>
                            <td class="amount-cell"><?php echo formatCurrencyCell($gridTotals['discount']); ?></td>
                            <td class="amount-cell"><?php echo formatCurrencyCell($gridTotals['refund']); ?></td>
                            <td class="amount-cell"><?php echo formatCurrencyCell($gridTotals['credit']); ?></td>
                            <td class="amount-cell"><?php echo formatCurrencyCell($gridTotals['total']); ?></td>
                        </tr>
                    </tfoot>
                    <?php endif; ?>
                </table>
            </div>
                </div>
                <!-- End of Tab 1: Patient DCR -->
                
                <!-- Tab 2: Gross Patient Count -->
                <div id="tab-gross-count" class="dcr-tab-content">
                <?php $dailyBreakdown = $report_data['daily_breakdown'] ?? ['rows' => [], 'totals' => [], 'averages' => [], 'day_count' => 0]; ?>
                <?php if ($form_report_type === 'daily' && !empty($dailyBreakdown['rows'])): ?>
                <div class="excel-daily-scroll">
                    <table class="excel-daily-table">
                        <thead>
                            <tr>
                                <th rowspan="2" class="excel-daily-date">Day of week &amp; date</th>
                                <th colspan="2" class="excel-daily-sema">Semaglutide</th>
                                <th colspan="2" class="excel-daily-sema">Semaglutide</th>
                                <th colspan="2" class="excel-daily-sema">SG Total</th>
                                <th colspan="2" class="excel-daily-trz">Tirzepatide</th>
                                <th colspan="2" class="excel-daily-trz">Tirzepatide</th>
                                <th colspan="2" class="excel-daily-trz">TRZ Total</th>
                                <th colspan="2" class="excel-daily-pills">Pills</th>
                                <th colspan="2" class="excel-daily-pills">Pills</th>
                                <th colspan="2" class="excel-daily-pills">Pills Total</th>
                                <th colspan="2" class="excel-daily-test">Testosterone</th>
                                <th colspan="2" class="excel-daily-test">Testosterone</th>
                                <th colspan="2" class="excel-daily-test">Testosterone Total</th>
                            </tr>
                            <tr>
                                <th class="excel-daily-sema">New Pts</th>
                                <th class="excel-daily-sema">Revenue</th>
                                <th class="excel-daily-sema">FU Pts</th>
                                <th class="excel-daily-sema">Revenue</th>
                                <th class="excel-daily-sema">Pts</th>
                                <th class="excel-daily-sema">Revenue</th>
                                <th class="excel-daily-trz">New Pts</th>
                                <th class="excel-daily-trz">Revenue</th>
                                <th class="excel-daily-trz">FU Pts</th>
                                <th class="excel-daily-trz">Revenue</th>
                                <th class="excel-daily-trz">Pts</th>
                                <th class="excel-daily-trz">Revenue</th>
                                <th class="excel-daily-pills">New Pts</th>
                                <th class="excel-daily-pills">Revenue</th>
                                <th class="excel-daily-pills">FU Pts</th>
                                <th class="excel-daily-pills">Revenue</th>
                                <th class="excel-daily-pills">Pts</th>
                                <th class="excel-daily-pills">Revenue</th>
                                <th class="excel-daily-test">New Pts</th>
                                <th class="excel-daily-test">Revenue</th>
                                <th class="excel-daily-test">FU Pts</th>
                                <th class="excel-daily-test">Revenue</th>
                                <th class="excel-daily-test">Pts</th>
                                <th class="excel-daily-test">Revenue</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($dailyBreakdown['rows'] as $dayRow): ?>
                            <tr>
                                <td class="excel-daily-date"><?php echo htmlspecialchars($dayRow['display_date']); ?></td>
                                <td><?php echo formatNumberExcelValue($dayRow['sema_new_pts']); ?></td>
                                <td><?php echo formatCurrencyExcelValue($dayRow['sema_new_rev']); ?></td>
                                <td><?php echo formatNumberExcelValue($dayRow['sema_fu_pts']); ?></td>
                                <td><?php echo formatCurrencyExcelValue($dayRow['sema_fu_rev']); ?></td>
                                <td><?php echo formatNumberExcelValue($dayRow['sg_total_pts']); ?></td>
                                <td><?php echo formatCurrencyExcelValue($dayRow['sg_total_rev']); ?></td>
                                <td><?php echo formatNumberExcelValue($dayRow['tirz_new_pts']); ?></td>
                                <td><?php echo formatCurrencyExcelValue($dayRow['tirz_new_rev']); ?></td>
                                <td><?php echo formatNumberExcelValue($dayRow['tirz_fu_pts']); ?></td>
                                <td><?php echo formatCurrencyExcelValue($dayRow['tirz_fu_rev']); ?></td>
                                <td><?php echo formatNumberExcelValue($dayRow['trz_total_pts']); ?></td>
                                <td><?php echo formatCurrencyExcelValue($dayRow['trz_total_rev']); ?></td>
                                <td><?php echo formatNumberExcelValue($dayRow['pills_new_pts']); ?></td>
                                <td><?php echo formatCurrencyExcelValue($dayRow['pills_new_rev']); ?></td>
                                <td><?php echo formatNumberExcelValue($dayRow['pills_fu_pts']); ?></td>
                                <td><?php echo formatCurrencyExcelValue($dayRow['pills_fu_rev']); ?></td>
                                <td><?php echo formatNumberExcelValue($dayRow['pills_total_pts']); ?></td>
                                <td><?php echo formatCurrencyExcelValue($dayRow['pills_total_rev']); ?></td>
                                <td><?php echo formatNumberExcelValue($dayRow['test_new_pts']); ?></td>
                                <td><?php echo formatCurrencyExcelValue($dayRow['test_new_rev']); ?></td>
                                <td><?php echo formatNumberExcelValue($dayRow['test_fu_pts']); ?></td>
                                <td><?php echo formatCurrencyExcelValue($dayRow['test_fu_rev']); ?></td>
                                <td><?php echo formatNumberExcelValue($dayRow['test_total_pts']); ?></td>
                                <td><?php echo formatCurrencyExcelValue($dayRow['test_total_rev']); ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                        <tfoot>
                            <tr class="excel-daily-total-row">
                                <td>Total</td>
                                <td><?php echo formatNumberExcelValue($dailyBreakdown['totals']['sema_new_pts'] ?? 0); ?></td>
                                <td><?php echo formatCurrencyExcelValue($dailyBreakdown['totals']['sema_new_rev'] ?? 0); ?></td>
                                <td><?php echo formatNumberExcelValue($dailyBreakdown['totals']['sema_fu_pts'] ?? 0); ?></td>
                                <td><?php echo formatCurrencyExcelValue($dailyBreakdown['totals']['sema_fu_rev'] ?? 0); ?></td>
                                <td><?php echo formatNumberExcelValue($dailyBreakdown['totals']['sg_total_pts'] ?? 0); ?></td>
                                <td><?php echo formatCurrencyExcelValue($dailyBreakdown['totals']['sg_total_rev'] ?? 0); ?></td>
                                <td><?php echo formatNumberExcelValue($dailyBreakdown['totals']['tirz_new_pts'] ?? 0); ?></td>
                                <td><?php echo formatCurrencyExcelValue($dailyBreakdown['totals']['tirz_new_rev'] ?? 0); ?></td>
                                <td><?php echo formatNumberExcelValue($dailyBreakdown['totals']['tirz_fu_pts'] ?? 0); ?></td>
                                <td><?php echo formatCurrencyExcelValue($dailyBreakdown['totals']['tirz_fu_rev'] ?? 0); ?></td>
                                <td><?php echo formatNumberExcelValue($dailyBreakdown['totals']['trz_total_pts'] ?? 0); ?></td>
                                <td><?php echo formatCurrencyExcelValue($dailyBreakdown['totals']['trz_total_rev'] ?? 0); ?></td>
                                <td><?php echo formatNumberExcelValue($dailyBreakdown['totals']['pills_new_pts'] ?? 0); ?></td>
                                <td><?php echo formatCurrencyExcelValue($dailyBreakdown['totals']['pills_new_rev'] ?? 0); ?></td>
                                <td><?php echo formatNumberExcelValue($dailyBreakdown['totals']['pills_fu_pts'] ?? 0); ?></td>
                                <td><?php echo formatCurrencyExcelValue($dailyBreakdown['totals']['pills_fu_rev'] ?? 0); ?></td>
                                <td><?php echo formatNumberExcelValue($dailyBreakdown['totals']['pills_total_pts'] ?? 0); ?></td>
                                <td><?php echo formatCurrencyExcelValue($dailyBreakdown['totals']['pills_total_rev'] ?? 0); ?></td>
                                <td><?php echo formatNumberExcelValue($dailyBreakdown['totals']['test_new_pts'] ?? 0); ?></td>
                                <td><?php echo formatCurrencyExcelValue($dailyBreakdown['totals']['test_new_rev'] ?? 0); ?></td>
                                <td><?php echo formatNumberExcelValue($dailyBreakdown['totals']['test_fu_pts'] ?? 0); ?></td>
                                <td><?php echo formatCurrencyExcelValue($dailyBreakdown['totals']['test_fu_rev'] ?? 0); ?></td>
                                <td><?php echo formatNumberExcelValue($dailyBreakdown['totals']['test_total_pts'] ?? 0); ?></td>
                                <td><?php echo formatCurrencyExcelValue($dailyBreakdown['totals']['test_total_rev'] ?? 0); ?></td>
                            </tr>
                            <tr class="excel-daily-average-row">
                                <td>Average</td>
                                <td><?php echo formatNumberExcelValue($dailyBreakdown['averages']['sema_new_pts'] ?? 0, 1); ?></td>
                                <td><?php echo formatCurrencyExcelValue($dailyBreakdown['averages']['sema_new_rev'] ?? 0); ?></td>
                                <td><?php echo formatNumberExcelValue($dailyBreakdown['averages']['sema_fu_pts'] ?? 0, 1); ?></td>
                                <td><?php echo formatCurrencyExcelValue($dailyBreakdown['averages']['sema_fu_rev'] ?? 0); ?></td>
                                <td><?php echo formatNumberExcelValue($dailyBreakdown['averages']['sg_total_pts'] ?? 0, 1); ?></td>
                                <td><?php echo formatCurrencyExcelValue($dailyBreakdown['averages']['sg_total_rev'] ?? 0); ?></td>
                                <td><?php echo formatNumberExcelValue($dailyBreakdown['averages']['tirz_new_pts'] ?? 0, 1); ?></td>
                                <td><?php echo formatCurrencyExcelValue($dailyBreakdown['averages']['tirz_new_rev'] ?? 0); ?></td>
                                <td><?php echo formatNumberExcelValue($dailyBreakdown['averages']['tirz_fu_pts'] ?? 0, 1); ?></td>
                                <td><?php echo formatCurrencyExcelValue($dailyBreakdown['averages']['tirz_fu_rev'] ?? 0); ?></td>
                                <td><?php echo formatNumberExcelValue($dailyBreakdown['averages']['trz_total_pts'] ?? 0, 1); ?></td>
                                <td><?php echo formatCurrencyExcelValue($dailyBreakdown['averages']['trz_total_rev'] ?? 0); ?></td>
                                <td><?php echo formatNumberExcelValue($dailyBreakdown['averages']['pills_new_pts'] ?? 0, 1); ?></td>
                                <td><?php echo formatCurrencyExcelValue($dailyBreakdown['averages']['pills_new_rev'] ?? 0); ?></td>
                                <td><?php echo formatNumberExcelValue($dailyBreakdown['averages']['pills_fu_pts'] ?? 0, 1); ?></td>
                                <td><?php echo formatCurrencyExcelValue($dailyBreakdown['averages']['pills_fu_rev'] ?? 0); ?></td>
                                <td><?php echo formatNumberExcelValue($dailyBreakdown['averages']['pills_total_pts'] ?? 0, 1); ?></td>
                                <td><?php echo formatCurrencyExcelValue($dailyBreakdown['averages']['pills_total_rev'] ?? 0); ?></td>
                                <td><?php echo formatNumberExcelValue($dailyBreakdown['averages']['test_new_pts'] ?? 0, 1); ?></td>
                                <td><?php echo formatCurrencyExcelValue($dailyBreakdown['averages']['test_new_rev'] ?? 0); ?></td>
                                <td><?php echo formatNumberExcelValue($dailyBreakdown['averages']['test_fu_pts'] ?? 0, 1); ?></td>
                                <td><?php echo formatCurrencyExcelValue($dailyBreakdown['averages']['test_fu_rev'] ?? 0); ?></td>
                                <td><?php echo formatNumberExcelValue($dailyBreakdown['averages']['test_total_pts'] ?? 0, 1); ?></td>
                                <td><?php echo formatCurrencyExcelValue($dailyBreakdown['averages']['test_total_rev'] ?? 0); ?></td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
                <?php endif; ?>
                </div>
                <!-- End of Tab 2: Gross Patient Count -->
                
                <!-- Tab 3: Deposit -->
                <div id="tab-deposit" class="dcr-tab-content">
                <?php
                    // Build deposit data from transactions
                    $depositData = [];
                    $depositTotals = [
                        'cash' => 0,
                        'checks' => 0,
                        'credit' => 0,
                        'actual_bank_deposit' => 0,
                        'total_deposit' => 0,
                        'subtotal_credit_checks' => 0,
                        'total_revenue' => 0
                    ];
                    
                    // Get transactions for the date range
                    // Check if facility_id column exists in pos_transactions
                    $checkFacilityColumn = "SHOW COLUMNS FROM pos_transactions LIKE 'facility_id'";
                    $facilityColumnExists = sqlStatement($checkFacilityColumn);
                    $hasFacilityColumn = false;
                    if ($facilityColumnExists) {
                        $colRow = sqlFetchArray($facilityColumnExists);
                        if ($colRow) {
                            $hasFacilityColumn = true;
                        }
                    }
                    
                    $depositQuery = "SELECT 
                        DATE(pt.created_date) as business_date,
                        pt.payment_method,
                        pt.amount";
                    
                    if ($hasFacilityColumn) {
                        $depositQuery .= ",
                        f.name as facility_name,
                        f.id as facility_id
                        FROM pos_transactions pt
                        LEFT JOIN facility f ON pt.facility_id = f.id";
                    } else {
                        $depositQuery .= ",
                        ? as facility_name,
                        ? as facility_id
                        FROM pos_transactions pt";
                    }
                    
                    $depositQuery .= " WHERE DATE(pt.created_date) BETWEEN ? AND ?
                    AND pt.transaction_type IN ('purchase', 'purchase_and_dispens', 'external_payment')
                    AND pt.amount > 0";
                    
                    $depositParams = [];
                    if (!$hasFacilityColumn) {
                        // If no facility_id column, use form facility or default
                        $defaultFacilityName = 'ALL FACILITIES';
                        if ($form_facility) {
                            $facStmt = sqlStatement("SELECT name FROM facility WHERE id = ?", [$form_facility]);
                            if ($facStmt) {
                                $facRow = sqlFetchArray($facStmt);
                                if ($facRow && isset($facRow['name'])) {
                                    $defaultFacilityName = $facRow['name'];
                                }
                            }
                        }
                        $depositParams[] = $defaultFacilityName;
                        $depositParams[] = $form_facility ?: 0;
                    }
                    
                    $depositParams[] = $form_date;
                    $depositParams[] = $form_to_date;
                    
                    if ($hasFacilityColumn && $form_facility) {
                        $depositQuery .= " AND pt.facility_id = ?";
                        $depositParams[] = $form_facility;
                    }
                    
                    $depositQuery .= " ORDER BY pt.created_date ASC";
                    
                    $depositResult = sqlStatement($depositQuery, $depositParams);
                    
                    while ($row = sqlFetchArray($depositResult)) {
                        $date = $row['business_date'];
                        $paymentMethod = strtolower($row['payment_method'] ?? '');
                        $amount = floatval($row['amount']);
                        $facilityName = $row['facility_name'] ?? 'ALL FACILITIES';
                        
                        if (!isset($depositData[$date])) {
                            $depositData[$date] = [
                                'date' => $date,
                                'facility_name' => $facilityName,
                                'cash' => 0,
                                'checks' => 0,
                                'credit' => 0,
                                'actual_bank_deposit' => 0,
                                'total_deposit' => 0,
                                'subtotal_credit_checks' => 0,
                                'total_revenue' => 0
                            ];
                        }
                        
                        // Categorize payment methods
                        if ($paymentMethod === 'cash') {
                            $depositData[$date]['cash'] += $amount;
                            $depositTotals['cash'] += $amount;
                        } elseif ($paymentMethod === 'check') {
                            $depositData[$date]['checks'] += $amount;
                            $depositTotals['checks'] += $amount;
                        } elseif (in_array($paymentMethod, ['credit_card', 'credit', 'affirm', 'klarna', 'afterpay'])) {
                            $depositData[$date]['credit'] += $amount;
                            $depositTotals['credit'] += $amount;
                        }
                        
                        // Calculate totals
                        $depositData[$date]['actual_bank_deposit'] = $depositData[$date]['cash'] + $depositData[$date]['checks'];
                        $depositData[$date]['total_deposit'] = $depositData[$date]['actual_bank_deposit'];
                        $depositData[$date]['subtotal_credit_checks'] = $depositData[$date]['credit'] + $depositData[$date]['checks'];
                        $depositData[$date]['total_revenue'] = $depositData[$date]['cash'] + $depositData[$date]['checks'] + $depositData[$date]['credit'];
                    }
                    
                    // Calculate grand totals
                    $depositTotals['actual_bank_deposit'] = $depositTotals['cash'] + $depositTotals['checks'];
                    $depositTotals['total_deposit'] = $depositTotals['actual_bank_deposit'];
                    $depositTotals['subtotal_credit_checks'] = $depositTotals['credit'] + $depositTotals['checks'];
                    $depositTotals['total_revenue'] = $depositTotals['cash'] + $depositTotals['checks'] + $depositTotals['credit'];
                    
                    // Sort by date
                    ksort($depositData);
                ?>
                <div class="excel-daily-scroll">
                    <table class="dcr-grid-table" style="width: 100%;">
                        <thead>
                            <tr>
                                <th>CLINIC</th>
                                <th>DATE OF BUSINESS</th>
                                <th>CASH</th>
                                <th>CHECKS</th>
                                <th>Actual Bank Deposit</th>
                                <th>TOTAL DEPOSIT</th>
                                <th>CREDIT</th>
                                <th>SUBTOTAL OF CREDIT/CHECKS</th>
                                <th>TOTAL REVENUE</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($depositData)): ?>
                                <tr>
                                    <td colspan="9" style="text-align:center; color:#6c757d; font-style: italic;">
                                        No deposit data available for the selected filters.
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($depositData as $dateKey => $dayData): ?>
                                    <?php
                                        $dateObj = DateTime::createFromFormat('Y-m-d', $dayData['date']);
                                        if ($dateObj) {
                                            $dayOfWeek = $dateObj->format('D');
                                            $month = $dateObj->format('n');
                                            $day = $dateObj->format('j');
                                            $displayDate = $dayOfWeek . ' ' . $month . '-' . $day;
                                        } else {
                                            $displayDate = $dayData['date'];
                                        }
                                    ?>
                                    <tr>
                                        <td><?php echo htmlspecialchars($dayData['facility_name']); ?></td>
                                        <td><?php echo htmlspecialchars($displayDate); ?></td>
                                        <td class="amount-cell"><?php echo formatCurrencyCell($dayData['cash']); ?></td>
                                        <td class="amount-cell"><?php echo formatCurrencyCell($dayData['checks']); ?></td>
                                        <td class="amount-cell"><?php echo formatCurrencyCell($dayData['actual_bank_deposit']); ?></td>
                                        <td class="amount-cell"><?php echo formatCurrencyCell($dayData['total_deposit']); ?></td>
                                        <td class="amount-cell"><?php echo formatCurrencyCell($dayData['credit']); ?></td>
                                        <td class="amount-cell"><?php echo formatCurrencyCell($dayData['subtotal_credit_checks']); ?></td>
                                        <td class="amount-cell"><?php echo formatCurrencyCell($dayData['total_revenue']); ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                        <?php if (!empty($depositData)): ?>
                        <tfoot>
                            <tr style="font-weight: 700;">
                                <td colspan="2" style="text-align:left;">Totals</td>
                                <td class="amount-cell"><?php echo formatCurrencyCell($depositTotals['cash']); ?></td>
                                <td class="amount-cell"><?php echo formatCurrencyCell($depositTotals['checks']); ?></td>
                                <td class="amount-cell"><?php echo formatCurrencyCell($depositTotals['actual_bank_deposit']); ?></td>
                                <td class="amount-cell"><?php echo formatCurrencyCell($depositTotals['total_deposit']); ?></td>
                                <td class="amount-cell"><?php echo formatCurrencyCell($depositTotals['credit']); ?></td>
                                <td class="amount-cell"><?php echo formatCurrencyCell($depositTotals['subtotal_credit_checks']); ?></td>
                                <td class="amount-cell"><?php echo formatCurrencyCell($depositTotals['total_revenue']); ?></td>
                            </tr>
                        </tfoot>
                        <?php endif; ?>
                    </table>
                </div>
                </div>
                <!-- End of Tab 3: Deposit -->
                
                <!-- Tab 4: Revenue Breakdown -->
                <div id="tab-revenue-breakdown" class="dcr-tab-content">
                <?php 
                    // Use monthly revenue grid for all report types (it works for any date range)
                    $revenueGrid = $report_data['monthly_revenue_grid'] ?? ['rows' => [], 'totals' => []];
                    
                    // Define categories (without payment methods)
                    $revenueCategories = [
                        'office_visit' => 'Office Visit',
                        'lab' => 'LAB',
                        'lipo' => 'LIPO Inj',
                        'sema' => 'Semaglutide',
                        'tirz' => 'Tirzepatide',
                        'testosterone' => 'Testosterone',
                        'afterpay' => 'AfterPay',
                        'supplements' => 'Supplements',
                        'protein' => 'Protein Drinks',
                        'taxes' => 'Taxes',
                        'total' => 'Total',
                    ];
                    
                    $revenueTotals = $revenueGrid['totals'] ?? [];
                    
                    // Format month/year for header
                    $revenueHeaderDate = $month_year;
                    if ($form_report_type === 'daily') {
                        $startDateObj = DateTime::createFromFormat('Y-m-d', $form_date);
                        $endDateObj = DateTime::createFromFormat('Y-m-d', $form_to_date);
                        if ($startDateObj && $endDateObj) {
                            if ($startDateObj->format('Y-m') === $endDateObj->format('Y-m')) {
                                $revenueHeaderDate = $startDateObj->format('F Y');
                            } else {
                                $revenueHeaderDate = $startDateObj->format('M Y') . ' - ' . $endDateObj->format('M Y');
                            }
                        }
                    }
                ?>
                <?php if (!empty($revenueGrid['rows'])): ?>
                <div class="excel-month-scroll">
                    <table class="excel-month-table">
                        <thead>
                            <tr>
                                <th colspan="2" style="background:#c6e0b4; text-align:left; font-weight:700; font-size:12px;"><?php echo htmlspecialchars($facility_display_name); ?></th>
                                <th colspan="<?php echo count($revenueCategories); ?>" style="background:#ffe699; text-align:center; font-weight:700; font-size:12px;"><?php echo htmlspecialchars(strtoupper($revenueHeaderDate)); ?></th>
                            </tr>
                            <tr>
                                <th></th>
                                <th></th>
                                <?php foreach ($revenueCategories as $key => $label): ?>
                                    <th><?php echo htmlspecialchars($label); ?></th>
                                <?php endforeach; ?>
                            </tr>
                        </thead>
                        <tbody>
                            <tr class="excel-month-running-row">
                                <td></td>
                                <td style="font-weight:700;">TOTAL</td>
                                <?php foreach ($revenueCategories as $key => $label): ?>
                                    <?php $val = floatval($revenueTotals[$key] ?? 0); ?>
                                    <td class="total-cell <?php echo $val == 0.0 ? 'amount-zero' : ''; ?>"><?php echo formatCurrencyExcelValue($val); ?></td>
                                <?php endforeach; ?>
                            </tr>
                            <?php foreach ($revenueGrid['rows'] as $row): ?>
                            <tr>
                                <td><?php echo htmlspecialchars($row['date_label'] . ' (' . $row['label'] . ')'); ?></td>
                                <td></td>
                                <?php foreach ($revenueCategories as $key => $label): ?>
                                    <?php $val = floatval($row[$key] ?? 0); ?>
                                    <td class="<?php echo $val == 0.0 ? 'amount-zero' : ''; ?>"><?php echo formatCurrencyExcelValue($val); ?></td>
                                <?php endforeach; ?>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php else: ?>
                    <div style="text-align:center; color:#6c757d; font-style: italic; padding: 40px;">
                        No revenue breakdown data available for the selected filters.
                    </div>
                <?php endif; ?>
                </div>
                <!-- End of Tab 4: Revenue Breakdown -->
                
                <!-- Tab 5: Shot Tracker -->
                <div id="tab-shot-tracker" class="dcr-tab-content">
                <?php 
                    $shotTracker = $report_data['shot_tracker'] ?? ['rows' => [], 'totals' => []];
                    $shotTotals = $shotTracker['totals'] ?? [];
                    
                    // Format month/year for header
                    $shotHeaderDate = $month_year;
                    if ($form_report_type === 'daily') {
                        $startDateObj = DateTime::createFromFormat('Y-m-d', $form_date);
                        $endDateObj = DateTime::createFromFormat('Y-m-d', $form_to_date);
                        if ($startDateObj && $endDateObj) {
                            if ($startDateObj->format('Y-m') === $endDateObj->format('Y-m')) {
                                $shotHeaderDate = $startDateObj->format('F Y');
                            } else {
                                $shotHeaderDate = $startDateObj->format('M Y') . ' - ' . $endDateObj->format('M Y');
                            }
                        }
                    }
                ?>
                <?php if (!empty($shotTracker['rows'])): ?>
                <div class="excel-month-scroll">
                    <table class="excel-month-table" style="border-collapse: collapse;">
                        <thead>
                            <tr>
                                <th colspan="1" style="background:#c6e0b4; text-align:left; font-weight:700; font-size:12px; border: 2px solid #000; padding: 8px;"><?php echo htmlspecialchars($facility_display_name); ?></th>
                                <th colspan="6" style="background:#ffe699; text-align:center; font-weight:700; font-size:12px; border: 2px solid #000; padding: 8px;"><?php echo htmlspecialchars(strtoupper($shotHeaderDate)); ?></th>
                            </tr>
                            <tr>
                                <th style="border: 1px solid #000; padding: 6px; background: #f0f0f0;">Date</th>
                                <th style="border: 1px solid #000; padding: 6px; background: #d3d3d3;"># of LIPO Cards</th>
                                <th style="border: 1px solid #000; padding: 6px; background: #d3d3d3;">Total from cards (LIPO)</th>
                                <th style="border: 1px solid #000; padding: 6px; background: #ffcc99; border-left: 3px solid #000;"># of SG & TRZ Cards</th>
                                <th style="border: 1px solid #000; padding: 6px; background: #ffcc99;">Total from cards (SG & TRZ)</th>
                                <th style="border: 1px solid #000; padding: 6px; background: #c6e0b4; border-left: 3px solid #000;"># of TES Cards</th>
                                <th style="border: 1px solid #000; padding: 6px; background: #c6e0b4;">Total from cards (TES)</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($shotTracker['rows'] as $row): ?>
                            <tr>
                                <td style="border: 1px solid #000; padding: 6px;"><?php echo htmlspecialchars($row['date_label']); ?></td>
                                <td style="border: 1px solid #000; padding: 6px; text-align: center;"><?php echo htmlspecialchars($row['lipo_cards']); ?></td>
                                <td style="border: 1px solid #000; padding: 6px; text-align: right;"><?php echo htmlspecialchars($row['lipo_total']); ?></td>
                                <td style="border: 1px solid #000; padding: 6px; text-align: center; border-left: 3px solid #000;"><?php echo htmlspecialchars($row['sg_trz_cards']); ?></td>
                                <td style="border: 1px solid #000; padding: 6px; text-align: right;"><?php echo htmlspecialchars($row['sg_trz_total']); ?></td>
                                <td style="border: 1px solid #000; padding: 6px; text-align: center; border-left: 3px solid #000;"><?php echo htmlspecialchars($row['tes_cards']); ?></td>
                                <td style="border: 1px solid #000; padding: 6px; text-align: right;"><?php echo htmlspecialchars($row['tes_total']); ?></td>
                            </tr>
                            <?php endforeach; ?>
                            <!-- Totals Row -->
                            <tr style="font-weight: 700; background: #f0f0f0;">
                                <td style="border: 1px solid #000; padding: 6px;">Totals</td>
                                <td style="border: 1px solid #000; padding: 6px; text-align: center;"><?php echo htmlspecialchars($shotTotals['lipo_cards']); ?></td>
                                <td style="border: 1px solid #000; padding: 6px; text-align: right;"><?php echo htmlspecialchars($shotTotals['lipo_total']); ?></td>
                                <td style="border: 1px solid #000; padding: 6px; text-align: center; border-left: 3px solid #000;"><?php echo htmlspecialchars($shotTotals['sg_trz_cards']); ?></td>
                                <td style="border: 1px solid #000; padding: 6px; text-align: right;"><?php echo htmlspecialchars($shotTotals['sg_trz_total']); ?></td>
                                <td style="border: 1px solid #000; padding: 6px; text-align: center; border-left: 3px solid #000;"><?php echo htmlspecialchars($shotTotals['tes_cards']); ?></td>
                                <td style="border: 1px solid #000; padding: 6px; text-align: right;"><?php echo htmlspecialchars($shotTotals['tes_total']); ?></td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <?php else: ?>
                    <div style="text-align:center; color:#6c757d; font-style: italic; padding: 40px;">
                        No shot tracker data available for the selected filters.
                    </div>
                <?php endif; ?>
                </div>
                <!-- End of Tab 5: Shot Tracker -->
            </div>
            <!-- End of excel-container -->
            
            <?php if ($form_report_type === 'daily'): ?>
            <!-- Detailed Transactions (Hidden for Excel-style view) -->
            <div class="section" style="display: none;">
                <div class="section-header">
                    <h2 class="section-title-flex">Detailed Transaction History</h2>
                    <button class="download-btn" onclick="downloadTransactionsCSV()">Download CSV</button>
                </div>
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Date/Time</th>
                            <th>Receipt #</th>
                            <th>Patient</th>
                            <th>Type</th>
                            <th>Payment Method</th>
                            <th>Amount</th>
                            <th>By</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($report_data['transactions'] as $trans): ?>
                        <tr>
                            <td><?php echo date('m/d/Y H:i', strtotime($trans['created_date'])); ?></td>
                            <td><code><?php echo htmlspecialchars($trans['receipt_number']); ?></code></td>
                            <td><?php echo htmlspecialchars($trans['patient_name']); ?></td>
                            <td>
                                <span class="badge badge-<?php echo in_array($trans['transaction_type'], ['purchase', 'purchase_and_dispens']) ? 'purchase' : 'dispense'; ?>">
                                    <?php echo ucwords(str_replace('_', ' ', $trans['transaction_type'])); ?>
                                </span>
                            </td>
                            <td><?php echo htmlspecialchars($trans['payment_method']); ?></td>
                            <td class="<?php echo $trans['amount'] >= 0 ? 'amount-positive' : 'amount-negative'; ?>">
                                $<?php echo number_format(abs($trans['amount']), 2); ?>
                            </td>
                            <td><?php echo htmlspecialchars($trans['created_by']); ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>
    </div>
    
    <script>
        // Tab switching function
        function switchDCRTab(tabName, element) {
            // Hide all tab contents using jQuery
            $('.dcr-tab-content').hide().removeClass('active');
            
            // Remove active class from all tab buttons
            $('.dcr-tab').removeClass('active');
            
            // Show selected tab content
            var $selectedContent = $('#tab-' + tabName);
            if ($selectedContent.length) {
                $selectedContent.addClass('active').show();
            }
            
            // Add active class to clicked tab button
            if (element) {
                $(element).addClass('active');
            }
            
            // Prevent default if element is a link
            if (element && element.preventDefault) {
                element.preventDefault();
            }
            return false;
        }
        
        // Initialize tab display on page load
        $(document).ready(function() {
            // First, hide all tabs
            $('.dcr-tab-content').hide();
            
            // Then show only the tab that has the active class (preserve HTML state)
            var $activeTab = $('.dcr-tab-content.active');
            if ($activeTab.length > 0) {
                $activeTab.show();
            } else {
                // Fallback: if no active tab, activate and show Patient DCR tab
                $('#tab-patient-dcr').addClass('active').show();
                $('.dcr-tab').first().addClass('active');
            }
            
            // Ensure inactive tabs are hidden
            $('.dcr-tab-content').not('.active').hide();
        });
        
        // Initialize DataTables for better sorting/filtering
        $(document).ready(function() {
            // Only initialize DataTables on visible tables with proper structure
            $('.data-table').each(function() {
                var $table = $(this);
                // Check if table is visible and has rows
                if ($table.is(':visible') && $table.find('tbody tr').length > 0) {
                    try {
                        $table.DataTable({
                            pageLength: 25,
                            order: [[0, 'desc']],
                            responsive: true,
                            dom: 'Bfrtip',
                            buttons: []
                        });
                    } catch (e) {
                        console.warn('DataTables initialization failed for table:', e);
                    }
                }
            });
            
            function toggleReportInputs() {
                var reportType = $('#form_report_type').val();
                if (reportType === 'monthly') {
                    $('#form_month_group').show();
                    $('#form_date_group, #form_to_date_group').hide();
                } else {
                    $('#form_month_group').hide();
                    $('#form_date_group, #form_to_date_group').show();
                }
            }
            toggleReportInputs();
            $('#form_report_type').on('change', toggleReportInputs);
        });
         
         // CSV Download Functions
         function arrayToCSV(data) {
             return data.map(row => 
                 row.map(cell => {
                     // Handle quotes and commas in cell values
                     const cellStr = String(cell ?? '');
                     if (cellStr.includes(',') || cellStr.includes('"') || cellStr.includes('\n')) {
                         return '"' + cellStr.replace(/"/g, '""') + '"';
                     }
                     return cellStr;
                 }).join(',')
             ).join('\n');
         }
         
         function downloadCSV(filename, csvContent) {
             const blob = new Blob([csvContent], { type: 'text/csv;charset=utf-8;' });
             const link = document.createElement('a');
             const url = URL.createObjectURL(blob);
             link.setAttribute('href', url);
             link.setAttribute('download', filename);
             link.style.visibility = 'hidden';
             document.body.appendChild(link);
             link.click();
             document.body.removeChild(link);
         }
         
         function downloadPaymentMethodsCSV() {
             const data = [
                 ['Payment Method Breakdown - <?php echo $date_formatted . " to " . $to_date_formatted; ?>'],
                 [],
                 ['Payment Method', 'Total Revenue', 'Transaction Count']
             ];
             
             <?php foreach ($report_data['payment_methods'] as $method_key => $method_data): ?>
             data.push([
                 '<?php echo addslashes(ucwords(str_replace('_', ' ', $method_key))); ?>',
                 '$<?php echo number_format($method_data['total_revenue'], 2); ?>',
                 '<?php echo $method_data['transaction_count']; ?>'
             ]);
             <?php endforeach; ?>
             
             data.push([]);
             data.push(['Generated', '<?php echo date('M d, Y \a\t H:i:s', strtotime($report_generated_at)); ?>']);
             
             const csv = arrayToCSV(data);
             downloadCSV('payment_methods_<?php echo $form_date; ?>.csv', csv);
         }
         
         function downloadMedicinesCSV() {
             const data = [
                 ['Medicine Sales Report - <?php echo $date_formatted . " to " . $to_date_formatted; ?>'],
                 [],
                 ['Medicine Name', 'Category', 'Total Sold', 'Dispensed', 'Administered', 'Revenue', 'Patients']
             ];
             
             <?php foreach ($report_data['medicines'] as $medicine): ?>
             data.push([
                 '<?php echo addslashes($medicine['name']); ?>',
                 '<?php echo addslashes($medicine['category']); ?>',
                 '<?php echo $medicine['total_quantity']; ?>',
                 '<?php echo $medicine['total_dispensed']; ?>',
                 '<?php echo $medicine['total_administered']; ?>',
                 '$<?php echo number_format($medicine['total_revenue'], 2); ?>',
                 '<?php echo count($medicine['patients']); ?>'
             ]);
             <?php endforeach; ?>
             
             data.push([]);
             data.push(['Generated', '<?php echo date('M d, Y \a\t H:i:s', strtotime($report_generated_at)); ?>']);
             
             const csv = arrayToCSV(data);
             downloadCSV('medicine_sales_<?php echo $form_date; ?>.csv', csv);
         }
         
         function downloadPatientsCSV() {
             const data = [
                 ['Patient Financial Summary - <?php echo $date_formatted . " to " . $to_date_formatted; ?>'],
                 [],
                 ['Sign In #', 'Patient Name', 'Action', 'OV', 'BW', 'Lipo In-Office #', 'Lipo Take Home #', 'Lipo Amount', 'Lipo Purchased', 'Sema In-Office #', 'Sema Take Home #', 'Sema Amount', 'Sema Purchased', 'Sema Dose (mg)', 'TRZ In-Office #', 'TRZ Take Home #', 'TRZ Amount', 'TRZ Purchased', 'TRZ Dose (mg)', 'AfterPay Fee', 'Supplement Amount', 'Supplement Count', 'Protein Amount', 'Protein Count', 'Tax', 'Total']
             ];
             
             <?php foreach ($report_data['patient_rows'] as $patient): ?>
             <?php
                 $details = $patient['details'] ?? initializePatientDetails();
                 $actionCode = $details['visit_type'] ?? '-';
                 $semaDose = !empty($details['sema_doses']) ? implode(', ', $details['sema_doses']) : '';
                 $tirzDose = !empty($details['tirz_doses']) ? implode(', ', $details['tirz_doses']) : '';
             ?>
             data.push([
                 '<?php echo $patient['order_number']; ?>',
                 '<?php echo addslashes(formatPatientNameExcel($patient['name'])); ?>',
                 '<?php echo $actionCode; ?>',
                 '<?php echo number_format(floatval($details['ov_amount'] ?? 0), 2); ?>',
                 '<?php echo number_format(floatval($details['bw_amount'] ?? 0), 2); ?>',
                 '<?php echo floatval($details['lipo_admin_count'] ?? 0); ?>',
                 '<?php echo floatval($details['lipo_takehome_count'] ?? 0); ?>',
                 '<?php echo number_format(floatval($details['lipo_amount'] ?? 0), 2); ?>',
                 '<?php echo floatval($details['lipo_purchased_count'] ?? 0); ?>',
                 '<?php echo floatval($details['sema_admin_count'] ?? 0); ?>',
                 '<?php echo floatval($details['sema_takehome_count'] ?? 0); ?>',
                 '<?php echo number_format(floatval($details['sema_amount'] ?? 0), 2); ?>',
                 '<?php echo floatval($details['sema_purchased_count'] ?? 0); ?>',
                 '<?php echo addslashes($semaDose); ?>',
                 '<?php echo floatval($details['tirz_admin_count'] ?? 0); ?>',
                 '<?php echo floatval($details['tirz_takehome_count'] ?? 0); ?>',
                 '<?php echo number_format(floatval($details['tirz_amount'] ?? 0), 2); ?>',
                 '<?php echo floatval($details['tirz_purchased_count'] ?? 0); ?>',
                 '<?php echo addslashes($tirzDose); ?>',
                 '<?php echo number_format(floatval($details['afterpay_fee'] ?? 0), 2); ?>',
                 '<?php echo number_format(floatval($details['supplement_amount'] ?? 0), 2); ?>',
                 '<?php echo floatval($details['supplement_count'] ?? 0); ?>',
                 '<?php echo number_format(floatval($details['drink_amount'] ?? 0), 2); ?>',
                 '<?php echo floatval($details['drink_count'] ?? 0); ?>',
                 '<?php echo number_format(floatval($details['tax_amount'] ?? 0), 2); ?>',
                 '<?php echo number_format(floatval($details['total_amount'] ?? $patient['total_spent']), 2); ?>'
             ]);
             <?php endforeach; ?>
             
             data.push([]);
             data.push(['Total Patients', '<?php echo count($report_data['patient_rows']); ?>']);
             data.push(['New Patients', '<?php echo $report_data['new_patients']; ?>']);
             data.push(['Returning Patients', '<?php echo $report_data['returning_patients']; ?>']);
             data.push(['Generated', '<?php echo date('M d, Y \a\t H:i:s', strtotime($report_generated_at)); ?>']);
             
             const csv = arrayToCSV(data);
             downloadCSV('patient_summary_<?php echo $form_date; ?>.csv', csv);
         }
         
         function downloadTransactionsCSV() {
             const data = [
                 ['Transaction History - <?php echo $date_formatted . " to " . $to_date_formatted; ?>'],
                 [],
                 ['Date/Time', 'Receipt #', 'Patient', 'Type', 'Payment Method', 'Amount', 'By']
             ];
             
             <?php foreach ($report_data['transactions'] as $trans): ?>
             data.push([
                 '<?php echo date('m/d/Y H:i', strtotime($trans['created_date'])); ?>',
                 '<?php echo addslashes($trans['receipt_number']); ?>',
                 '<?php echo addslashes($trans['patient_name']); ?>',
                 '<?php echo addslashes(ucwords(str_replace('_', ' ', $trans['transaction_type']))); ?>',
                 '<?php echo addslashes($trans['payment_method']); ?>',
                 '$<?php echo number_format(abs($trans['amount']), 2); ?>',
                 '<?php echo addslashes($trans['created_by']); ?>'
             ]);
             <?php endforeach; ?>
             
             data.push([]);
             data.push(['Total Transactions', '<?php echo count($report_data['transactions']); ?>']);
             data.push(['Total Revenue', '$<?php echo number_format($report_data['total_revenue'], 2); ?>']);
             data.push(['Generated', '<?php echo date('M d, Y \a\t H:i:s', strtotime($report_generated_at)); ?>']);
             
             const csv = arrayToCSV(data);
             downloadCSV('transactions_<?php echo $form_date; ?>.csv', csv);
         }
     </script>
 </body>
</html>

