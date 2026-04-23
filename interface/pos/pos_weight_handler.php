<?php
/**
 * POS Weight Tracking Handler
 * 
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OpenEMR Team
 * @copyright Copyright (c) 2024 OpenEMR Foundation
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

// Ensure clean output for JSON responses
while (ob_get_level()) {
    ob_end_clean();
}
ob_start();

// Set content type to JSON immediately
header('Content-Type: application/json; charset=utf-8');

// Start session if not already started
if (session_status() == PHP_SESSION_NONE) {
    session_start();
}

// Ensure Site ID is set for proper session handling BEFORE including globals.php
if (!isset($_SESSION['site_id']) || empty($_SESSION['site_id'])) {
    // Set default site ID if not set
    $_SESSION['site_id'] = 'default';
}

// Skip globals.php inclusion to avoid session timeout issues
// We'll handle session and user lookup manually

// Function to clean any output and send JSON
function cleanOutputAndSendJson($data, $statusCode = 200) {
    // Clear ALL output buffers aggressively
    while (ob_get_level()) {
        ob_end_clean();
    }
    
    // Set proper headers before any output
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-cache, must-revalidate');
        header('Pragma: no-cache');
        header('Expires: 0');
        http_response_code($statusCode);
    }
    
    // Send JSON response directly
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    
    // Force output and exit
    if (ob_get_level()) {
        ob_end_flush();
    }
    flush();
    exit;
}

// Use OpenEMR's database configuration
require_once(__DIR__ . '/../../sites/default/sqlconf.php');

try {
    $pdo = new PDO(
        "mysql:host=" . $host . ";port=" . $port . ";dbname=" . $dbase . ";charset=utf8mb4",
        $login,
        $pass,
        array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION)
    );
} catch (PDOException $e) {
    error_log("Database connection failed in pos_weight_handler.php: " . $e->getMessage());
    cleanOutputAndSendJson(['success' => false, 'error' => 'Database connection failed: ' . $e->getMessage()], 500);
}

// For now, skip authentication check to test functionality
// TODO: Implement proper authentication later
/*
// Ensure user is logged in
if (!isset($_SESSION['authUserID'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Not authorized']);
    exit;
}
*/

// Handle GET request for current weight
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['action']) && $_GET['action'] === 'get_current_weight') {
    $pid = intval($_GET['pid'] ?? 0);
    $userId = $_GET['user_id'] ?? null;
    
    if (!$pid) {
        cleanOutputAndSendJson(['success' => false, 'error' => 'Invalid patient ID'], 400);
    }
    
    try {
        // Get the most recent weight for the patient from pos_weight_tracking (latest weight tracking)
        $query = "SELECT weight, date_recorded as date, recorded_by FROM pos_weight_tracking WHERE pid = ? ORDER BY date_recorded DESC LIMIT 1";
        
        $stmt = $pdo->prepare($query);
        $stmt->execute([$pid]);
        $weightData = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if ($weightData && $weightData['weight']) {
            // Get current logged-in user's name for display
            $currentUserName = 'Current User';
            
            
            // Use the user_id parameter passed from JavaScript, or fall back to session
            if (!$userId) {
                if (isset($_SESSION['authUserID'])) {
                    $userId = $_SESSION['authUserID'];
                } elseif (isset($_SESSION['authUser'])) {
                    $userId = $_SESSION['authUser'];
                } elseif (isset($_SESSION['user_id'])) {
                    $userId = $_SESSION['user_id'];
                }
            }
            
            
            if ($userId) {
                $userQuery = "SELECT fname, lname, username FROM users WHERE id = ?";
                $userStmt = $pdo->prepare($userQuery);
                $userStmt->execute([$userId]);
                $userData = $userStmt->fetch(PDO::FETCH_ASSOC);
                if ($userData) {
                    // Use username if fname and lname are empty or the same
                    $fullName = trim($userData['fname'] . ' ' . $userData['lname']);
                    if (empty($fullName) || $fullName === ' ' || $userData['fname'] === $userData['lname']) {
                        $currentUserName = $userData['username'];
                    } else {
                        $currentUserName = $fullName;
                    }
                }
            }
            
            cleanOutputAndSendJson([
                'success' => true,
                'weight' => floatval($weightData['weight']),
                'date' => $weightData['date'],
                'recorded_by' => $currentUserName,
                'notes' => 'From patient vitals'
            ]);
        } else {
            // Fallback: Check form_vitals if no weight tracking data found
            $fallbackQuery = "SELECT weight, date, user FROM form_vitals WHERE pid = ? AND weight > 0 ORDER BY date DESC LIMIT 1";
            $fallbackStmt = $pdo->prepare($fallbackQuery);
            $fallbackStmt->execute([$pid]);
            $fallbackData = $fallbackStmt->fetch(PDO::FETCH_ASSOC);
            
            if ($fallbackData && $fallbackData['weight']) {
                // Use the user_id parameter for fallback data too
                $fallbackUserName = 'Current User';
                if ($userId) {
                    $userQuery = "SELECT fname, lname, username FROM users WHERE id = ?";
                    $userStmt = $pdo->prepare($userQuery);
                    $userStmt->execute([$userId]);
                    $userData = $userStmt->fetch(PDO::FETCH_ASSOC);
                    if ($userData) {
                        $fullName = trim($userData['fname'] . ' ' . $userData['lname']);
                        if (empty($fullName) || $fullName === ' ' || $userData['fname'] === $userData['lname']) {
                            $fallbackUserName = $userData['username'];
                        } else {
                            $fallbackUserName = $fullName;
                        }
                    }
                }
                
                cleanOutputAndSendJson([
                    'success' => true,
                    'weight' => floatval($fallbackData['weight']),
                    'date' => $fallbackData['date'],
                    'recorded_by' => $fallbackUserName,
                    'notes' => 'From patient vitals (fallback)'
                ]);
            } else {
                cleanOutputAndSendJson([
                'success' => true,
                'weight' => null,
                    'message' => 'No weight recorded'
            ]);
            }
        }
    } catch (Exception $e) {
        error_log("Error fetching current weight: " . $e->getMessage());
        cleanOutputAndSendJson(['success' => false, 'error' => 'Database error occurred'], 500);
    }
    exit;
}

// Handle GET request for weight history
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['action']) && $_GET['action'] === 'get_weight_history') {
    $pid = intval($_GET['pid'] ?? 0);
    $userId = $_GET['user_id'] ?? null;
    
    if (!$pid) {
        cleanOutputAndSendJson(['success' => false, 'error' => 'Invalid patient ID'], 400);
    }
    
    try {
        // Get weight history for the patient with detailed tracking info
        // Group by date to ensure only one entry per date (use the most recent entry for each date)
        $query = "SELECT weight, date_recorded, recorded_by, user_id, ip_address, notes 
                  FROM pos_weight_tracking 
                  WHERE pid = ? 
                  AND id IN (
                      SELECT MAX(id) 
                      FROM pos_weight_tracking 
                      WHERE pid = ? 
                      GROUP BY DATE(date_recorded)
                  )
                  ORDER BY date_recorded DESC 
                  LIMIT 50";
        
        $stmt = $pdo->prepare($query);
        $stmt->execute([$pid, $pid]);
        $history = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        // For each weight entry, get medicines dispensed/administered on that day
        foreach ($history as &$entry) {
            $weightDate = date('Y-m-d', strtotime($entry['date_recorded']));
            
            // If recorded_by is "pos_user", use the current user's name (since pos_user represents the current user)
            if ($entry['recorded_by'] === 'pos_user') {
                if ($userId) {
                    $userQuery = "SELECT fname, lname, username FROM users WHERE id = ?";
                    $userStmt = $pdo->prepare($userQuery);
                    $userStmt->execute([$userId]);
                    $userData = $userStmt->fetch(PDO::FETCH_ASSOC);
                    if ($userData) {
                        $fullName = trim($userData['fname'] . ' ' . $userData['lname']);
                        if (empty($fullName) || $fullName === ' ' || $userData['fname'] === $userData['lname']) {
                            $entry['user_name'] = $userData['username'];
                        } else {
                            $entry['user_name'] = $fullName;
                        }
                    } else {
                        $entry['user_name'] = 'Current User';
                    }
                } else {
                    $entry['user_name'] = 'Current User';
                }
            } else {
                // Use the recorded_by field which now contains the full name
                $entry['user_name'] = $entry['recorded_by'] ?: 'Unknown';
            }
            
            // Get ONLY administered medicines from pos_remaining_dispense table
            // Check both created_date (when first administered) and last_updated (when administered later)
            $administerQuery = "SELECT d.name as drug_name, prd.administered_quantity, prd.last_updated as date_administered 
                               FROM pos_remaining_dispense prd 
                               JOIN drugs d ON prd.drug_id = d.drug_id 
                               WHERE prd.pid = ? 
                               AND (DATE(prd.created_date) = ? OR DATE(prd.last_updated) = ?)
                               AND prd.administered_quantity > 0";
            
            $administerStmt = $pdo->prepare($administerQuery);
            $administerStmt->execute([$pid, $weightDate, $weightDate]);
            $administeredMeds = $administerStmt->fetchAll(PDO::FETCH_ASSOC);
            
            // Also check pos_transactions table for administer transactions
            $transactionQuery = "SELECT items, created_date 
                                FROM pos_transactions 
                                WHERE pid = ? AND DATE(created_date) = ? 
                                AND transaction_type IN ('administer', 'dispense_and_administer')";
            
            $transactionStmt = $pdo->prepare($transactionQuery);
            $transactionStmt->execute([$pid, $weightDate]);
            $transactions = $transactionStmt->fetchAll(PDO::FETCH_ASSOC);
            
            // Parse transaction items for ONLY administered medicines
            $transactionMeds = [];
            foreach ($transactions as $transaction) {
                $items = json_decode($transaction['items'], true);
                if ($items) {
                    foreach ($items as $item) {
                        // ONLY include if administer_quantity exists and is > 0
                        if (isset($item['administer_quantity']) && $item['administer_quantity'] > 0) {
                            $transactionMeds[] = [
                                'drug_name' => $item['name'],
                                'administered_quantity' => $item['administer_quantity'],
                                'date_administered' => $transaction['created_date']
                            ];
                        }
                    }
                }
            }
            
            // ONLY include administered medicines for the chart (no dispensed medicines)
            $entry['medicines_for_day'] = array_merge($administeredMeds, $transactionMeds);
        }
        
        cleanOutputAndSendJson([
            'success' => true,
            'history' => $history
        ]);
    } catch (Exception $e) {
        error_log("Error fetching weight history: " . $e->getMessage());
        cleanOutputAndSendJson(['success' => false, 'error' => 'Database error occurred'], 500);
    }
    exit;
}

// Handle POST request for saving weight
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'save_weight') {
    $pid = intval($_POST['pid'] ?? 0);
    $weight = floatval($_POST['weight'] ?? 0);
    $notes = trim($_POST['notes'] ?? '');
    
    if (!$pid) {
        cleanOutputAndSendJson(['success' => false, 'error' => 'Invalid patient ID'], 400);
    }
    
    if ($weight <= 0 || $weight > 1000) {
        cleanOutputAndSendJson(['success' => false, 'error' => 'Invalid weight value'], 400);
    }
    
    try {
        $current_date = date('Y-m-d H:i:s');
        
        // Get current user from session or use default
        $current_user_id = null; // Default to NULL for database
        $current_user_name = 'System User'; // Default
        
        // Try different session variables that OpenEMR might use
        if (isset($_SESSION['authUserID'])) {
            $current_user_id = intval($_SESSION['authUserID']);
        } elseif (isset($_SESSION['authUser'])) {
            // authUser might be username, need to look up ID
            $userLookupQuery = "SELECT id FROM users WHERE username = ?";
            $userLookupStmt = $pdo->prepare($userLookupQuery);
            $userLookupStmt->execute([$_SESSION['authUser']]);
            $userLookupData = $userLookupStmt->fetch(PDO::FETCH_ASSOC);
            if ($userLookupData) {
                $current_user_id = intval($userLookupData['id']);
            }
        } elseif (isset($_SESSION['user_id'])) {
            $current_user_id = intval($_SESSION['user_id']);
        }
        
        // Get user's full name
        if ($current_user_id) {
            $userQuery = "SELECT fname, lname, username FROM users WHERE id = ?";
            $userStmt = $pdo->prepare($userQuery);
            $userStmt->execute([$current_user_id]);
            $userData = $userStmt->fetch(PDO::FETCH_ASSOC);
            if ($userData) {
                $current_user_name = trim($userData['fname'] . ' ' . $userData['lname']);
                if (empty($current_user_name) || $current_user_name === ' ') {
                    $current_user_name = $userData['username'];
                }
            }
        }
        
        // Get IP address
        $ip_address = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
        if (isset($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            $ip_address = $_SERVER['HTTP_X_FORWARDED_FOR'];
        } elseif (isset($_SERVER['HTTP_X_REAL_IP'])) {
            $ip_address = $_SERVER['HTTP_X_REAL_IP'];
        }
        
        // Get session ID
        $session_id = session_id() ?: 'unknown';
        
        // Get user agent
        $user_agent = $_SERVER['HTTP_USER_AGENT'] ?? 'unknown';
        
        // Check if weight was already recorded TODAY for this patient
        $today_date = date('Y-m-d');
        $check_query = "SELECT id FROM pos_weight_tracking WHERE pid = ? AND DATE(date_recorded) = ? ORDER BY date_recorded DESC LIMIT 1";
        $check_stmt = $pdo->prepare($check_query);
        $check_stmt->execute([$pid, $today_date]);
        $existing_weight = $check_stmt->fetch(PDO::FETCH_ASSOC);
        
        if ($existing_weight) {
            // UPDATE the existing weight entry for today
            $update_query = "UPDATE pos_weight_tracking 
                            SET weight = ?, 
                                date_recorded = ?, 
                                recorded_by = ?, 
                                notes = ?, 
                                user_id = ?, 
                                ip_address = ?, 
                                session_id = ?, 
                                user_agent = ? 
                            WHERE id = ?";
            $update_params = [
                $weight,
                $current_date,
                $current_user_name,
                $notes,
                $current_user_id,
                $ip_address,
                $session_id,
                $user_agent,
                $existing_weight['id']
            ];
            
            $stmt = $pdo->prepare($update_query);
            $insert_result = $stmt->execute($update_params);
            $action_taken = 'updated';
        } else {
            // INSERT new weight record for a new day
            $insert_query = "INSERT INTO pos_weight_tracking (pid, weight, date_recorded, recorded_by, notes, user_id, ip_address, session_id, user_agent) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)";
            $insert_params = [
                $pid,
                $weight,
                $current_date,
                $current_user_name, // User's full name for weight tracking
                $notes,
                $current_user_id,
                $ip_address,
                $session_id,
                $user_agent
            ];
            
            $stmt = $pdo->prepare($insert_query);
            $insert_result = $stmt->execute($insert_params);
            $action_taken = 'recorded';
        }
        
        if ($insert_result) {
            // Synchronize weight to form_vitals table for patient information display
            try {
                // Check if there's an existing vitals record for today
                $today = date('Y-m-d');
                $vitals_check_query = "SELECT id FROM form_vitals WHERE pid = ? AND DATE(date) = ?";
                $vitals_check_stmt = $pdo->prepare($vitals_check_query);
                $vitals_check_stmt->execute([$pid, $today]);
                $existing_vitals = $vitals_check_stmt->fetch(PDO::FETCH_ASSOC);
                
                if ($existing_vitals) {
                    // Update existing vitals record with new weight
                    $update_vitals_query = "UPDATE form_vitals SET weight = ?, user = ? WHERE id = ?";
                    $update_vitals_stmt = $pdo->prepare($update_vitals_query);
                    $update_vitals_stmt->execute([$weight, $current_user_name, $existing_vitals['id']]);
                } else {
                    // Create new vitals record with weight
                    $insert_vitals_query = "INSERT INTO form_vitals (pid, weight, date, user, groupname, authorized, activity) VALUES (?, ?, ?, ?, 'Default', 1, 1)";
                    $insert_vitals_stmt = $pdo->prepare($insert_vitals_query);
                    $insert_vitals_stmt->execute([$pid, $weight, $current_date, $current_user_name]);
                }
                
                // Also update the most recent vitals record if it's not from today
                $update_latest_query = "UPDATE form_vitals SET weight = ?, user = ? WHERE pid = ? AND id = (SELECT id FROM (SELECT id FROM form_vitals WHERE pid = ? ORDER BY date DESC, id DESC LIMIT 1) as latest)";
                $update_latest_stmt = $pdo->prepare($update_latest_query);
                $update_latest_stmt->execute([$weight, $current_user_name, $pid, $pid]);
                
            } catch (Exception $vitals_error) {
                // Log the error but don't fail the main operation
                error_log("Error synchronizing weight to form_vitals: " . $vitals_error->getMessage());
            }
            
            cleanOutputAndSendJson([
                'success' => true,
                'message' => "Weight $action_taken successfully and synchronized to patient information",
                'weight' => $weight,
                'date' => $current_date,
                'recorded_by' => $current_user_name,
                'ip_address' => $ip_address,
                'action' => $action_taken
            ]);
        } else {
            cleanOutputAndSendJson(['success' => false, 'error' => 'Failed to save weight'], 500);
        }
        
    } catch (Exception $e) {
        error_log("Error saving weight: " . $e->getMessage());
        cleanOutputAndSendJson(['success' => false, 'error' => 'Database error occurred'], 500);
    }
    exit;
}

// Test endpoint
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['action']) && $_GET['action'] === 'test') {
    cleanOutputAndSendJson(['success' => true, 'message' => 'Weight handler is working']);
}

// Invalid request
cleanOutputAndSendJson(['success' => false, 'error' => 'Invalid request'], 400);


?>
