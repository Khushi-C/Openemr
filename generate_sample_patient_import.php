<?php

declare(strict_types=1);

require_once __DIR__ . '/sites/default/sqlconf.php';
require_once __DIR__ . '/vendor/autoload.php';

use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

$outputFile = __DIR__ . '/Files/sample_patient_import.xlsx';

$fields = [];
$requiredFields = [];

$mysqli = @new mysqli($sqlconf['host'], $sqlconf['login'], $sqlconf['pass'], $sqlconf['dbase'], (int) $sqlconf['port']);
if ($mysqli->connect_errno) {
    fwrite(STDERR, "Database connection failed: " . $mysqli->connect_error . "\n");
    exit(1);
}

$mysqli->set_charset($sqlconf['db_encoding'] ?? 'utf8mb4');

$query = "SELECT group_id, seq, title, field_id, uor
    FROM layout_options
    WHERE form_id = 'DEM'
      AND uor > 0
      AND field_id != ''
      AND field_id NOT LIKE 'em\\_%'
    ORDER BY group_id, seq";

$result = $mysqli->query($query);
if (!$result) {
    fwrite(STDERR, "Query failed: " . $mysqli->error . "\n");
    exit(1);
}

while ($row = $result->fetch_assoc()) {
    $fields[] = $row;
    if ((int) ($row['uor'] ?? 0) === 2) {
        $requiredFields[] = $row['field_id'];
    }
}

$result->free();
$mysqli->close();

if (empty($fields)) {
    fwrite(STDERR, "No active DEM layout fields were found.\n");
    exit(1);
}

$sampleRows = [
    [
        'pubpid' => 'P10001',
        'title' => 'Mr',
        'fname' => 'John',
        'mname' => 'A',
        'lname' => 'Doe',
        'DOB' => '1985-04-15',
        'sex' => 'Male',
        'ss' => '111-22-3333',
        'drivers_license' => 'D1234567',
        'street' => '123 Main St',
        'street_line_2' => 'Apt 4B',
        'city' => 'Chicago',
        'state' => 'IL',
        'postal_code' => '60610',
        'country_code' => 'US',
        'phone_home' => '312-555-0101',
        'phone_biz' => '312-555-0199',
        'phone_contact' => '312-555-0110',
        'email' => 'john.doe@example.com',
        'status' => 'Single',
        'language' => 'English',
        'ethnicity' => 'Not Hispanic or Latino',
        'race' => 'White',
        'regdate' => date('Y-m-d'),
        'guardiansname' => '',
        'guardianrelationship' => '',
        'guardianphone' => '',
        'guardianaddress' => '',
    ],
    [
        'pubpid' => 'P10002',
        'title' => 'Ms',
        'fname' => 'Jane',
        'mname' => 'B',
        'lname' => 'Smith',
        'DOB' => '1992-09-28',
        'sex' => 'Female',
        'ss' => '222-33-4444',
        'drivers_license' => 'S7654321',
        'street' => '456 Oak Ave',
        'street_line_2' => '',
        'city' => 'Houston',
        'state' => 'TX',
        'postal_code' => '77002',
        'country_code' => 'US',
        'phone_home' => '713-555-0123',
        'phone_biz' => '',
        'phone_contact' => '713-555-0456',
        'email' => 'jane.smith@example.com',
        'status' => 'Married',
        'language' => 'English',
        'ethnicity' => 'Hispanic or Latino',
        'race' => 'Other',
        'regdate' => date('Y-m-d'),
        'guardiansname' => '',
        'guardianrelationship' => '',
        'guardianphone' => '',
        'guardianaddress' => '',
    ],
];

$spreadsheet = new Spreadsheet();

$sheet = $spreadsheet->getActiveSheet();
$sheet->setTitle('Patients');

$column = 1;
foreach ($fields as $field) {
    $fieldId = (string) $field['field_id'];
    $sheet->setCellValueExplicitByColumnAndRow($column, 1, $fieldId, DataType::TYPE_STRING);
    $sheet->setCellValueByColumnAndRow($column, 2, (string) ($field['title'] ?? ''));
    $column++;
}

$lastColumn = max(1, count($fields));

$sheet->getStyle('1:2')->getFont()->setBold(true);
$sheet->getStyle('1:1')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('D9EAF7');
$sheet->getStyle('2:2')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('F4F6F8');
$sheet->freezePane('A3');

$rowNumber = 3;
foreach ($sampleRows as $sampleRow) {
    $column = 1;
    foreach ($fields as $field) {
        $fieldId = (string) $field['field_id'];
        $value = $sampleRow[$fieldId] ?? '';
        $sheet->setCellValueExplicitByColumnAndRow($column, $rowNumber, (string) $value, DataType::TYPE_STRING);
        $column++;
    }
    $rowNumber++;
}

foreach (range(1, $lastColumn) as $index) {
    $sheet->getColumnDimensionByColumn($index)->setAutoSize(true);
}

$instructions = $spreadsheet->createSheet();
$instructions->setTitle('Instructions');
$instructions->setCellValue('A1', 'How to use this sample');
$instructions->setCellValue('A2', 'Row 1 contains the OpenEMR field ids.');
$instructions->setCellValue('A3', 'Row 2 contains the display labels from the active DEM layout.');
$instructions->setCellValue('A4', 'Rows 3 and 4 are sample patients. Replace them with your real patient records.');
$instructions->setCellValue('A5', 'Use YYYY-MM-DD for date values such as DOB and regdate.');
$instructions->setCellValue('A6', 'Keep required fields populated before import.');
$instructions->setCellValue('A8', 'Required field ids');
$instructions->setCellValue('A9', implode(', ', $requiredFields));
$instructions->setCellValue('A11', 'Generated');
$instructions->setCellValue('B11', date('Y-m-d H:i:s'));
$instructions->getStyle('A1')->getFont()->setBold(true)->setSize(14);
$instructions->getStyle('A8')->getFont()->setBold(true);
$instructions->getColumnDimension('A')->setWidth(28);
$instructions->getColumnDimension('B')->setWidth(40);
$instructions->getStyle('A1:B11')->getAlignment()->setVertical(Alignment::VERTICAL_TOP);
$instructions->getStyle('A1:B11')->getAlignment()->setWrapText(true);

$writer = new Xlsx($spreadsheet);
$writer->save($outputFile);

echo "Created: {$outputFile}\n";
