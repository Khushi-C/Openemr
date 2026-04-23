<?php
/**
 * POS Receipt Printer
 * 
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OpenEMR Team
 * @copyright Copyright (c) 2024 OpenEMR Foundation
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once(__DIR__ . "/../globals.php");
require_once("$srcdir/patient.inc");

use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Core\Header;

// Ensure user is logged in
if (!isset($_SESSION['authUserID'])) {
    die(xlt('Not authorized'));
}

$receipt_number = $_GET['receipt_number'] ?? '';
$pid = $_GET['pid'] ?? 0;

if (!$receipt_number || !$pid) {
    die(xlt('Invalid receipt information'));
}

// Get receipt data from pos_transactions table
$receipt_result = sqlFetchArray(sqlStatement("SELECT * FROM pos_transactions WHERE receipt_number = ? AND pid = ?", array($receipt_number, $pid)));
if (!$receipt_result) {
    die(xlt('Receipt not found'));
}

$payments = [];
$payment_rows = sqlStatement(
    "SELECT transaction_type, payment_method, amount
     FROM pos_transactions
     WHERE pid = ? AND receipt_number = ?
     ORDER BY created_date ASC",
    [$pid, $receipt_number]
);

while ($row = sqlFetchArray($payment_rows)) {
    $method = $row['payment_method'] ?? $row['transaction_type'] ?? 'unknown';

    $payments[] = [
        'method' => strtolower($method),
        'amount' => (float)($row['amount'] ?? 0),
    ];
}
$total_paid_db = 0;
foreach ($payments as $p) {
    $total_paid_db += (float)($p['amount'] ?? 0);
}
// Create receipt data from transaction data
$receipt_data = [
    'receipt_number' => $receipt_result['receipt_number'],
    'transaction_id' => $receipt_result['id'],
    'patient_id' => $receipt_result['pid'],
    'amount' => $receipt_result['amount'],
    'payment_method' => $receipt_result['transaction_type'],
    'items' => json_decode($receipt_result['items'], true),
    'date' => $receipt_result['created_date'],
    'status' => 'completed',
    'individual_payments' => $payments,
    'total_paid_db' => $total_paid_db
];

$patient_data = getPatientData($pid, 'fname,mname,lname,pubpid,DOB,phone_home,phone_cell,email');
if (!$patient_data) {
    die(xlt('Patient data not found'));
}

// Get current user's facility information
$facility_query = "SELECT f.name, f.street, f.city, f.state, f.postal_code, f.country_code 
                   FROM facility f 
                   JOIN users u ON f.id = u.facility_id 
                   WHERE u.username = ?";
$facility_result = sqlFetchArray(sqlStatement($facility_query, array($_SESSION['authUser'])));
$facility_name = $facility_result['name'] ?? 'Achieve Medical Weight Loss';
$facility_address = '';
if ($facility_result) {
    $address_parts = array();
    if (!empty($facility_result['street'])) {
        $address_parts[] = $facility_result['street'];
    }
    if (!empty($facility_result['city']) || !empty($facility_result['state']) || !empty($facility_result['postal_code'])) {
        $city_state_zip = array();
        if (!empty($facility_result['city'])) {
            $city_state_zip[] = $facility_result['city'];
        }
        if (!empty($facility_result['state'])) {
            $city_state_zip[] = $facility_result['state'];
        }
        if (!empty($facility_result['postal_code'])) {
            $city_state_zip[] = $facility_result['postal_code'];
        }
        $address_parts[] = implode(', ', $city_state_zip);
    }
    $facility_address = implode('<br>', $address_parts);
}

Header::setupHeader(['opener']);
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo xlt('Receipt'); ?> - <?php echo $receipt_number; ?></title>
    <style>
        @media print {
            body { margin: 0; }
            .no-print { display: none !important; }
        }
        
        body {
            font-family: 'Courier New', monospace;
            font-size: 12px;
            line-height: 1.2;
            margin: 20px;
            background: white !important;
        }
        
        .receipt {
            max-width: 300px;
            margin: 0 auto;
            border: 1px solid #ccc;
            padding: 10px;
            background: white !important;
        }
        
        .header {
            text-align: center;
            border-bottom: 1px solid #000;
            padding-bottom: 10px;
            margin-bottom: 10px;
        }
        
        .facility-name {
            font-size: 16px;
            font-weight: bold;
            margin-bottom: 5px;
        }
        
        .facility-address {
            font-size: 10px;
            margin-bottom: 5px;
            color: #666;
        }
        
        .receipt-number {
            font-size: 14px;
            margin-bottom: 5px;
        }
        
        .date-time {
            font-size: 12px;
        }
        
        .patient-info {
            margin-bottom: 10px;
            padding-bottom: 10px;
            border-bottom: 1px dashed #ccc;
        }
        
        .items {
            margin-bottom: 10px;
        }
        
        .item {
            display: flex;
            justify-content: space-between;
            margin-bottom: 3px;
        }
        
        .item-name {
            flex: 1;
        }
        
        .item-price {
            text-align: right;
            min-width: 60px;
        }
        
        .total-section {
            border-top: 1px solid #000;
            padding-top: 10px;
            margin-top: 10px;
        }
        
        .total-line {
            display: flex;
            justify-content: space-between;
            margin-bottom: 3px;
        }
        
        .total-line.final {
            font-weight: bold;
            font-size: 14px;
        }
        
        .payment-section {
            margin-top: 10px;
            padding-top: 10px;
            border-top: 1px dashed #ccc;
        }
        
        .payment-entry {
            margin-bottom: 10px;
        }
        
        .payment-line {
            display: flex;
            justify-content: space-between;
            margin-bottom: 3px;
        }
        
        .payment-line.final {
            font-weight: bold;
            border-top: 1px solid #000;
            padding-top: 3px;
            margin-top: 3px;
        }
        
        .payment-status {
            border-top: 1px dashed #ccc;
            padding-top: 10px;
            font-size: 11px;
        }
        
        .footer {
            text-align: center;
            margin-top: 20px;
            font-size: 10px;
        }
        
        .print-button {
            position: fixed;
            top: 20px;
            right: 20px;
            padding: 10px 20px;
            background: #007bff;
            color: white;
            border: none;
            border-radius: 5px;
            cursor: pointer;
            font-size: 14px;
        }
        
        .print-button:hover {
            background: #0056b3;
        }
    </style>
</head>
<body>
    <button class="print-button no-print" onclick="window.print()">
        <i class="fas fa-print"></i> Print Receipt
    </button>
    
    <div class="receipt">
        <div class="header">
            <div class="facility-name"><?php echo text($facility_name); ?></div>
            <?php if (!empty($facility_address)): ?>
            <div class="facility-address"><?php echo $facility_address; ?></div>
            <?php endif; ?>
            <div class="receipt-number"><?php echo xlt('Receipt'); ?>: <?php echo $receipt_number; ?></div>
            <div class="date-time"><?php echo date('m/d/Y H:i:s', strtotime($receipt_data['date'] ?? 'now')); ?></div>
        </div>
        
        <div class="patient-info">
            <div><strong><?php echo xlt('Patient'); ?>:</strong> <?php echo $receipt_data['patient_name'] ?? ($patient_data['fname'] . ' ' . $patient_data['lname']); ?></div>
            <div><strong><?php echo xlt('ID'); ?>:</strong> <?php echo $patient_data['pubpid']; ?></div>
            <?php if ($patient_data['phone_cell'] || $patient_data['phone_home']): ?>
            <div><strong><?php echo xlt('Phone'); ?>:</strong> <?php echo $patient_data['phone_cell'] ?: $patient_data['phone_home']; ?></div>
            <?php endif; ?>
        </div>
        
        <div class="items">
            <div style="text-align: center; margin-bottom: 5px; font-weight: bold;"><?php echo xlt('Items Purchased'); ?></div>
            <?php if (isset($receipt_data['items']) && is_array($receipt_data['items'])): ?>
                <?php 
                $subtotal = 0;
                $tax_total = 0;
                $taxable_products = [];
                $credit_amount = (float)($receipt_data['credit_amount'] ?? 0);
                $invoice_total = 0;
                foreach ($receipt_data['items'] as $item): 
                    $item_total = ($item['price'] ?? 0) * ($item['quantity'] ?? 1);
                    $subtotal += $item_total;

                    $item_name = (string)($item['name'] ?? $item['display_name'] ?? '');
                    $item_name_lc = strtolower($item_name);
                    $is_taxable_item = (
                        strpos($item_name_lc, 'metatrim') !== false ||
                        strpos($item_name_lc, 'meta trim') !== false ||
                        strpos($item_name_lc, 'baricare') !== false ||
                        strpos($item_name_lc, 'bari care') !== false
                    );
                    if ($is_taxable_item && $item_total > 0) {
                        $taxable_products[] = $item_name;
                    }
                    
                    // Calculate tax for this item if tax breakdown is available
                    $item_tax = 0;
                    if (isset($receipt_data['tax_breakdown']) && is_array($receipt_data['tax_breakdown'])) {
                        foreach ($receipt_data['tax_breakdown'] as $tax) {
                            $tax_rate = $tax['rate'] ?? 0;
                            $item_tax += $item_total * ($tax_rate / 100);
                        }
                    }
                    $tax_total += $item_tax;
                ?>

                <div class="item">
                    <div class="item-name">
                        <?php echo $item['name'] ?? $item['display_name'] ?? 'Unknown Item'; ?>
                        <span style="font-size: 10px; color: #666;">(Qty: <?php echo $item['quantity'] ?? 1; ?>)</span>
                        <?php if (isset($item['dispense_quantity']) && $item['dispense_quantity'] != ($item['quantity'] ?? 1)): ?>
                            <span style="font-size: 10px; color: #28a745;">(Dispense: <?php echo $item['dispense_quantity']; ?>)</span>
                        <?php endif; ?>
                    </div>
                    <div class="item-price">
                        $<?php echo number_format($item['price'] ?? 0, 2); ?>
                        <?php if ($item_tax > 0): ?>
                            <br><span style="font-size: 10px; color: #666;">+ Tax: $<?php echo number_format($item_tax, 2); ?></span>
                        <?php endif; ?>
                    </div>
                </div>
                <?php endforeach; ?>
                <?php
                // Fallback: if tax_breakdown is missing but payments imply extra amount, treat as tax/fee
                if (
                    (!isset($receipt_data['tax_breakdown']) || !is_array($receipt_data['tax_breakdown']) || count($receipt_data['tax_breakdown']) === 0)
                    && isset($receipt_data['total_paid_db'])
                ) {
                    $paid_sum = (float)($receipt_data['total_paid_db'] ?? 0);

                    // Only if paid is greater than subtotal (and credit is not the reason)
                    $implied_tax = max(0, $paid_sum - $subtotal - $credit_amount);

                    if ($implied_tax > 0 && $tax_total == 0) {
                        $tax_total = $implied_tax;
                    }
                }

                $taxable_products = array_values(array_unique(array_filter($taxable_products)));
                $invoice_total = max(0, ($subtotal + $tax_total) - $credit_amount);
                ?>
            <?php else: ?>
                <div class="item">
                    <div class="item-name"><?php echo xlt('No items found'); ?></div>
                    <div class="item-price">$0.00</div>
                </div>
            <?php endif; ?>
        </div>
        
        <div class="total-section">
            <div class="total-line">
                <span><?php echo xlt('Subtotal'); ?>:</span>
                <span>$<?php echo number_format($subtotal, 2); ?></span>
            </div>
            <?php if (isset($receipt_data['tax_breakdown']) && is_array($receipt_data['tax_breakdown'])): ?>
                <?php foreach ($receipt_data['tax_breakdown'] as $tax): ?>
                <div class="total-line">
                    <span><?php echo $tax['name'] ?? xlt('Tax'); ?>:</span>
                    <span>$<?php echo number_format($tax['amount'] ?? 0, 2); ?></span>
                </div>
                <?php endforeach; ?>
            <?php else: ?>
            <div class="total-line">
                <span><?php echo xlt('Tax'); ?>:</span>
                <span>$<?php echo number_format($tax_total, 2); ?></span>
            </div>
            <?php endif; ?>
            <?php if (!empty($taxable_products) && $tax_total > 0): ?>
            <div class="total-line">
                <span><?php echo xlt('Tax Products'); ?>:</span>
                <span style="text-align: right;"><?php echo text(implode(', ', $taxable_products)); ?></span>
            </div>
            <?php endif; ?>
            <?php if (isset($receipt_data['credit_amount']) && $receipt_data['credit_amount'] > 0): ?>
            <div class="total-line" style="color: #28a745;">
                <span><?php echo xlt('Credit Applied'); ?>:</span>
                <span>-$<?php echo number_format($receipt_data['credit_amount'], 2); ?></span>
            </div>
            <?php endif; ?>
            <div class="total-line final">
                <span><?php echo xlt('Total'); ?>:</span>
                <span>$<?php echo number_format($invoice_total, 2); ?></span>
            </div>
        </div>
        
        <div class="payment-section">
            <div style="text-align: center; margin-bottom: 5px; font-weight: bold;"><?php echo xlt('Payment Details'); ?></div>
            
            <?php
                // Payment status logic
                $status = $receipt_data['payment_status'] ?? null;
                $error = $receipt_data['payment_error'] ?? null;
                if (!$status) {
                    if (!empty($receipt_data['transaction_id'])) {
                        $status = 'Success';
                    } else if (!empty($error)) {
                        $status = 'Error';
                    } else {
                        $status = 'Unknown';
                    }
                }
                
                $total_sales = $invoice_total;
                $total_paid = 0;
            ?>
            
            <div class="payment-entry">
                <?php if (isset($receipt_data['credit_amount']) && $receipt_data['credit_amount'] > 0): ?>
                <div class="payment-line" style="color: #28a745;">
                    <span><?php echo xlt('Credit Applied'); ?>:</span>
                    <span>-$<?php echo number_format($receipt_data['credit_amount'], 2); ?></span>
                </div>
                <?php $total_paid += $receipt_data['credit_amount']; ?>
                <?php endif; ?>
                
                <?php if (isset($receipt_data['individual_payments']) && is_array($receipt_data['individual_payments']) && count($receipt_data['individual_payments']) > 0): ?>
                    <?php foreach ($receipt_data['individual_payments'] as $index => $payment): ?>
                    <div class="payment-line">
                        <span><?php echo ucwords(str_replace('_', ' ', $payment['method'])); ?> <?php echo xlt('Payment'); ?>:</span>
                        <span>$<?php echo number_format($payment['amount'], 2); ?></span>
                    </div>
                    <?php $total_paid += $payment['amount']; ?>
                    <?php endforeach; ?>
                <?php else: ?>
                    <?php 
                    // Fallback for single payment receipts
                    $payment_method = ucwords(str_replace('_', ' ', strtolower($receipt_data['payment_method'] ?? 'Unknown')));
                    $amount_paid = $receipt_data['amount'] ?? 0;
                    $change = $receipt_data['change'] ?? 0;
                    ?>
                    <div class="payment-line">
                        <span><?php echo $payment_method; ?> <?php echo xlt('Payment'); ?>:</span>
                        <span>$<?php echo number_format($amount_paid, 2); ?></span>
                    </div>
                    <?php $total_paid = $amount_paid - $change; ?>
                    
                    <?php if ($change > 0): ?>
                    <div class="payment-line">
                        <span><?php echo xlt('Change Given'); ?>:</span>
                        <span>-$<?php echo number_format($change, 2); ?></span>
                    </div>
                    <?php endif; ?>
                <?php endif; ?>
                
                <div class="payment-line final">
                    <span><?php echo xlt('Total Paid'); ?>:</span>
                    <span>$<?php echo number_format($total_paid, 2); ?></span>
                </div>
                
                <div class="payment-line final">
                    <span><?php echo xlt('Balance'); ?>:</span>
                    <span>$<?php echo number_format($total_sales - $total_paid, 2); ?></span>
                </div>
            </div>
            
            <div class="payment-status">
                <div><strong><?php echo xlt('Payment Status'); ?>:</strong> <?php echo xlt($status); ?></div>
                <?php if (isset($receipt_data['transaction_id']) && $receipt_data['transaction_id']): ?>
                <div><strong><?php echo xlt('Transaction ID'); ?>:</strong> <?php echo $receipt_data['transaction_id']; ?></div>
                <?php endif; ?>
                <?php if (!empty($error)): ?>
                <div style="color: red;"><strong><?php echo xlt('Error'); ?>:</strong> <?php echo text($error); ?></div>
                <?php endif; ?>
                <div><strong><?php echo xlt('Cashier'); ?>:</strong> <?php echo $receipt_data['user'] ?? $_SESSION['authUser'] ?? 'Unknown'; ?></div>
            </div>
        </div>
        
        <div class="footer">
            <div><?php echo xlt('Thank you for your purchase!'); ?></div>
            <div><?php echo xlt('Please keep this receipt for your records.'); ?></div>
            <div style="margin-top: 10px;">
                <?php echo xlt('For questions, please contact us.'); ?>
            </div>
        </div>
    </div>
    
    <script>
        // Auto-print when page loads
        window.onload = function() {
            setTimeout(function() {
                window.print();
            }, 500);
        };
    </script>
</body>
</html> 
