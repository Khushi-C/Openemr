<?php

/**
 * new_patient_save.php
 *
 * @package   OpenEMR
 * @link      http://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2018 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once("../globals.php");
require_once("$srcdir/options.inc.php");

use OpenEMR\Common\Csrf\CsrfUtils;

if (!CsrfUtils::verifyCsrfToken($_POST["csrf_token_form"])) {
    CsrfUtils::csrfNotVerified();
}

// Validation for non-unique external patient identifier.
$alertmsg = '';
if (!empty($_POST["form_pubpid"])) {
    $form_pubpid = trim($_POST["form_pubpid"]);
    $result = sqlQuery("SELECT count(*) AS count FROM patient_data WHERE " .
    "pubpid = ?", array($form_pubpid));
    if ($result['count']) {
        // Error, not unique.
        $alertmsg = xl('Warning: Patient ID is not unique!');
        require_once("new.php");
        exit();
    }
}

require_once("$srcdir/pid.inc");
require_once("$srcdir/patient.inc");

if (!empty($_POST['form_create'])) {
    
    // Debug: Log received data
    error_log("New patient save - POST data: " . print_r($_POST, true));
    
    // Prepare data arrays for patient creation using layout system
    $newdata = array();
    $newdata['patient_data'] = array();
    $newdata['employer_data'] = array();

    // Get all layout fields for DEM form
    $fres = sqlStatement("SELECT * FROM layout_options " .
      "WHERE form_id = 'DEM' AND (uor > 0 OR field_id = 'pubpid') AND field_id != '' " .
      "ORDER BY group_id, seq");
    
    while ($frow = sqlFetchArray($fres)) {
        $data_type = $frow['data_type'];
        $field_id  = $frow['field_id'];
        $colname   = $field_id;
        $tblname   = 'patient_data';
        
        if (strpos($field_id, 'em_') === 0) {
            $colname = substr($field_id, 3);
            $tblname = 'employer_data';
        }

        // Get value only if field exists in $_POST (prevents deleting of field with disabled attribute)
        if (isset($_POST["form_$field_id"]) || $field_id == "pubpid") {
            $value = get_layout_form_value($frow);
            $newdata[$tblname][$colname] = $value;
        }
    }



    // Debug: Log the data being sent to updatePatientData
    error_log("New patient save - Data being sent to updatePatientData: " . print_r($newdata['patient_data'], true));
    
    // Use the global helper to use the PatientService to create a new patient
    // The result contains the pid, so use that to set the global session pid
    $pid = updatePatientData(null, $newdata['patient_data'], true);
    
    error_log("New patient save - updatePatientData result: " . $pid);
    
    if ($pid === false || empty($pid)) {
        error_log("New patient save - Patient creation failed");
        die("Internal error: Patient creation failed. Please check the error logs for details.");
    }
    
    setpid($pid);
    
    // Automatically assign facility based on user's current facility
    // Update this after patient creation to avoid layout validation issues
    $assigned_facility_id = null;
    
    try {
        if (isset($_SESSION['facility_id']) && !empty($_SESSION['facility_id'])) {
            $assigned_facility_id = $_SESSION['facility_id'];
            error_log("New patient save - Assigning facility_id: " . $assigned_facility_id . " from user session to patient: " . $pid);
        } else {
            // Fallback to user's default facility if session facility not set
            $user_facility_result = sqlQuery("SELECT facility_id FROM users WHERE id = ?", array($_SESSION['authUserID']));
            
            // Handle recordset object properly
            if ($user_facility_result) {
                $user_facility_data = null;
                if (is_object($user_facility_result) && method_exists($user_facility_result, 'FetchRow')) {
                    $user_facility_data = $user_facility_result->FetchRow();
                } elseif (is_array($user_facility_result)) {
                    $user_facility_data = $user_facility_result;
                }
                
                if ($user_facility_data && !empty($user_facility_data['facility_id'])) {
                    $assigned_facility_id = $user_facility_data['facility_id'];
                    error_log("New patient save - Assigning facility_id: " . $assigned_facility_id . " from user default to patient: " . $pid);
                }
            }
        }
        
        // Update patient with facility_id
        if ($assigned_facility_id) {
            sqlStatement("UPDATE patient_data SET facility_id = ? WHERE pid = ?", array($assigned_facility_id, $pid));
            error_log("New patient save - Successfully assigned facility_id to patient " . $pid);
        }
    } catch (Exception $e) {
        error_log("New patient save - Error assigning facility: " . $e->getMessage());
        // Don't fail patient creation if facility assignment fails
    }
    
    // Update employer data if not omitted
    if (!$GLOBALS['omit_employers']) {
        updateEmployerData($pid, $newdata['employer_data'], true);
    }

    // Create additional data structures
    newHistoryData($pid);
    newInsuranceData($pid, "primary");
    newInsuranceData($pid, "secondary");
    newInsuranceData($pid, "tertiary");
    
} else {
    // Form was not submitted properly
    error_log("New patient save - form_create field missing or empty. POST data: " . print_r($_POST, true));
}
?>
<html>
<body>
<script>
<?php
if ($alertmsg) {
    echo "alert(" . js_escape($alertmsg) . ");\n";
}

  echo "window.location='$rootdir/patient_file/summary/demographics.php?" .
    "set_pid=" . attr_url($pid) . "&is_new=1';\n";
?>
</script>

</body>
</html>
