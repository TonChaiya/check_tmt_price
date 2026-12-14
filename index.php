<?php

declare(strict_types=1);

$allowedClients = array_merge(['127.0.0.1', '::1'], array_map('trim', explode(',', getenv('TMT_TRUSTED_IPS') ?: '')));
if (!in_array($_SERVER['REMOTE_ADDR'] ?? '', array_filter($allowedClients), true)) {
    http_response_code(403);
    exit('Access denied');
}
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self'; frame-ancestors 'none'; base-uri 'none'; form-action 'self'");

session_start([
    'use_strict_mode' => 1,
    'cookie_httponly' => 1,
    'cookie_samesite' => 'Lax',
    'cookie_secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
]);

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

require_once __DIR__ . '/src/Config.php';
require_once __DIR__ . '/src/Database.php';
require_once __DIR__ . '/src/ExcelReader.php';
require_once __DIR__ . '/src/DrugMatcher.php';
require_once __DIR__ . '/src/DataScope.php';
require_once __DIR__ . '/src/Compatibility.php';

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(16));
}

function h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

function tableCode(string $value, bool $compact = false): string
{
    if (!$compact || mb_strlen($value, 'UTF-8') <= 5) {
        return '<code>' . h($value) . '</code>';
    }
    return '<button type="button" class="cell-detail dc24-detail" data-cell-detail="' . h($value)
        . '" aria-haspopup="dialog" aria-label="' . h('DC24 ' . $value) . '"><code>'
        . h(mb_substr($value, 0, 5, 'UTF-8')) . '...</code></button>';
}

function tableDrugText(string $value, string $secondary = '', bool $muted = false): string
{
    if ($value === '' && $secondary === '') {
        return '';
    }
    return '<button type="button" class="cell-detail drug-detail' . ($muted ? ' drug-detail-muted' : '')
        . '" aria-haspopup="dialog"><span>' . h($value) . '</span>'
        . ($secondary !== '' ? '<span>' . h($secondary) . '</span>' : '') . '</button>';
}

function normalizeFilterValue(string $value): string
{
    $value = trim($value);
    if ($value === '') {
        return '(blank)';
    }

    $value = ltrim($value, '0');
    return $value === '' ? '0' : $value;
}

function notice(string $type, string $message): void
{
    $_SESSION['notice'] = ['type' => $type, 'message' => $message];
}

function updateRowToken(string $drugCode): string
{
    return hash_hmac('sha256', ($_SESSION['comparison_id'] ?? '') . ':' . $drugCode, (string) $_SESSION['csrf_token']);
}

function updatePriceComparisonKey(array $row): string
{
    $priceComparison = $row['comparisons']['price'] ?? [];
    $excelPrice = trim((string) ($priceComparison['excel'] ?? ''));
    $jhcisPrice = trim((string) ($priceComparison['database'] ?? ''));

    if ($excelPrice === '' || $jhcisPrice === '' || !is_numeric($excelPrice) || !is_numeric($jhcisPrice)) {
        return 'not_comparable';
    }

    $diff = (float) $excelPrice - (float) $jhcisPrice;
    if (abs($diff) < 0.0001) {
        return 'equal';
    }

    return $diff > 0 ? 'excel_greater' : 'jhcis_greater';
}

function selectedUpdateCodesFromPost(bool $strict = false): array
{
    $updateCodes = $_POST['update_codes'] ?? [];
    $updateTokens = $_POST['update_tokens'] ?? [];
    $safeUpdateCodes = [];

    if (!is_array($updateCodes) || !is_array($updateTokens)) {
        return [];
    }

    foreach ($updateCodes as $code) {
        if (!is_string($code)) {
            if ($strict) {
                throw new RuntimeException('รหัสรายการที่เลือกไม่ถูกต้อง');
            }
            continue;
        }
        $code = (string) $code;
        $token = $updateTokens[$code] ?? '';
        if (is_string($token) && hash_equals(updateRowToken($code), $token)) {
            $safeUpdateCodes[] = $code;
        } elseif ($strict) {
            throw new RuntimeException('รายการที่เลือกหมดอายุหรือไม่ถูกต้อง กรุณาตรวจสอบใหม่');
        }
    }

    return array_values(array_unique($safeUpdateCodes));
}

function exportUpdateRowsExcel(array $comparison, array $drugCodes): void
{
    $requestedCodes = array_fill_keys($drugCodes, true);
    $exportRows = [];
    $seenCodes = [];

    foreach (($comparison['results'] ?? []) as $row) {
        $drugCode = (string) ($row['drugcode'] ?? '');
        if ($drugCode === '' || !isset($requestedCodes[$drugCode]) || isset($seenCodes[$drugCode])) {
            continue;
        }

        $exportRows[] = $row;
        $seenCodes[$drugCode] = true;
    }

    if ($exportRows === []) {
        throw new RuntimeException('กรุณาเลือกรายการที่ต้องการ export ก่อน');
    }

    $filename = 'tmt_update_export_' . date('Ymd_His') . '.xls';
    header('Content-Type: application/vnd.ms-excel; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Cache-Control: max-age=0');

    echo "\xEF\xBB\xBF";
    echo '<!doctype html><html><head><meta charset="UTF-8">';
    echo '<style>table{border-collapse:collapse}th,td{border:1px solid #888;padding:4px;mso-number-format:"\@";}th{background:#e8eef2;font-weight:bold}</style>';
    echo '</head><body><table>';
    echo '<thead><tr>';

    $headers = [
        'drugcode',
        'ชื่อยา JHCIS',
        'ชื่อการค้า Drug Catalogue',
        'ชื่อสามัญ Drug Catalogue',
        'สถานะยา',
        'ประเภทยา',
        'แถว Excel',
    ];

    foreach (DrugMatcher::CHECKS as $check) {
        $headers[] = (string) $check['excel_label'];
        $headers[] = (string) $check['db_label'];
        $headers[] = 'ผลตรวจ ' . (string) $check['label'];
    }

    foreach ($headers as $header) {
        echo '<th>' . h($header) . '</th>';
    }
    echo '</tr></thead><tbody>';

    foreach ($exportRows as $row) {
        echo '<tr>';
        $cells = [
            (string) ($row['drugcode'] ?? ''),
            (string) ($row['drugname'] ?? ''),
            (string) ($row['trade_name'] ?? ''),
            (string) ($row['generic_name'] ?? ''),
            (string) ($row['drugflag_label'] ?? ''),
            (string) ($row['drugtype_label'] ?? ''),
            (string) ($row['excel_row'] ?? ''),
        ];

        foreach (DrugMatcher::CHECKS as $checkKey => $check) {
            $comparisonRow = $row['comparisons'][$checkKey] ?? [];
            $cells[] = (string) ($comparisonRow['excel'] ?? '');
            $cells[] = (string) ($comparisonRow['database'] ?? '');
            $cells[] = (string) ($comparisonRow['status_label'] ?? '');
        }

        foreach ($cells as $cell) {
            echo '<td>' . h($cell) . '</td>';
        }
        echo '</tr>';
    }

    echo '</tbody></table></body></html>';
    exit;
}

function refreshComparisonFromUploadedFile(PDO $pdo, array $scope): bool
{
    $path = (string) ($_SESSION['uploaded_path'] ?? '');
    if ($path === '' || !is_file($path)) {
        return false;
    }

    $_SESSION['comparison'] = DrugMatcher::compare(
        $pdo,
        $path,
        array_keys(DrugMatcher::CHECKS),
        $scope
    );
    $_SESSION['comparison_id'] = bin2hex(random_bytes(16));

    return true;
}

function ensureCsrf(): void
{
    $token = (string) ($_POST['csrf_token'] ?? '');
    if (!hash_equals((string) $_SESSION['csrf_token'], $token)) {
        throw new RuntimeException('Security token ไม่ถูกต้อง กรุณาลองใหม่');
    }
}

function uploadedExcelPath(array $file): string
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        throw new RuntimeException('อัปโหลดไฟล์ไม่สำเร็จ กรุณาตรวจสอบขนาดไฟล์และลองใหม่');
    }
    if ((int) ($file['size'] ?? 0) < 1 || (int) $file['size'] > 10 * 1024 * 1024) {
        throw new RuntimeException('ไฟล์ Excel ต้องมีขนาดไม่เกิน 10 MB และมีข้อมูล');
    }

    $extension = strtolower(pathinfo((string) $file['name'], PATHINFO_EXTENSION));
    if (!in_array($extension, ['xls', 'xlsx'], true)) {
        throw new RuntimeException('รองรับเฉพาะไฟล์ .xls และ .xlsx');
    }

    $uploadDir = getenv('TMT_UPLOAD_DIR') ?: dirname(rtrim(($_SERVER['DOCUMENT_ROOT'] ?? '') ?: __DIR__, '/\\'))
        . '/.tmt-uploads-' . substr(hash('sha256', __DIR__), 0, 12);
    if (!is_dir($uploadDir)) {
        mkdir($uploadDir, 0775, true);
    }

    $target = $uploadDir . '/' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.' . $extension;
    if (!move_uploaded_file((string) $file['tmp_name'], $target)) {
        throw new RuntimeException('ไม่สามารถบันทึกไฟล์อัปโหลดได้');
    }

    return $target;
}

function clearComparison(): void
{
    unset($_SESSION['comparison'], $_SESSION['comparison_target'], $_SESSION['comparison_id'],
        $_SESSION['uploaded_file'], $_SESSION['uploaded_path'], $_SESSION['update_report'],
        $_SESSION['scope_identity'], $_SESSION['scope_hash']);
}

function scopeHash(array $scope): string
{
    return hash('sha256', serialize($scope));
}

function verifiedScope(PDO $pdo, array $config): array
{
    $identity = DataScope::requireFacility(DataScope::facility($pdo, $config));
    $scope = DataScope::load($identity);
    if (($_SESSION['scope_identity'] ?? '') !== $identity || ($_SESSION['scope_hash'] ?? '') !== scopeHash($scope)) {
        clearComparison();
        throw new RuntimeException('หน่วยบริการหรือขอบเขตเปลี่ยน กรุณานำเข้าไฟล์และตรวจสอบใหม่');
    }
    return $scope;
}

$config = Config::load();
$comparisonTarget = hash('sha256', serialize($config));
if (isset($_SESSION['comparison']) && ($_SESSION['comparison_target'] ?? '') !== $comparisonTarget) {
    clearComparison();
    notice('error', 'การตั้งค่าฐานข้อมูลเปลี่ยน กรุณานำเข้าไฟล์และตรวจสอบใหม่');
}

try {
    if (isset($_SESSION['comparison']) && (!isset($_SESSION['scope_identity'])
        || ($_SESSION['scope_hash'] ?? '') !== scopeHash(DataScope::load($_SESSION['scope_identity'])))) {
        clearComparison();
        notice('error', 'ขอบเขตเปลี่ยน กรุณานำเข้าไฟล์และตรวจสอบใหม่');
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        ensureCsrf();
        $action = (string) ($_POST['action'] ?? '');

        if ($action === 'save_config') {
            Config::save($_POST);
            if (hash('sha256', serialize(Config::load())) !== $comparisonTarget) {
                clearComparison();
            }
            notice('success', 'บันทึกการตั้งค่าฐานข้อมูลแล้ว');
            header('Location: ./');
            exit;
        }

        if ($action === 'test_connection') {
            $pdo = Database::connect($config);
            $tested = DataScope::facility($pdo, $config);
            $compat = Compatibility::inspect($pdo);
            notice($tested['matches'] && !$compat['issues'] ? 'success' : 'error', $tested['matches']
                ? ($compat['issues'] ? 'เชื่อมต่อสำเร็จ · อ่านอย่างเดียว: ' . implode(' · ', $compat['issues'])
                    : 'เชื่อมต่อฐานข้อมูลและยืนยันหน่วยบริการสำเร็จ')
                : 'เชื่อมต่อฐานข้อมูลสำเร็จ แต่ PCUCODE ไม่ตรงหรือยังไม่ได้ตั้งค่า');
            header('Location: ./');
            exit;
        }

        if ($action === 'save_scope') {
            $pdo = Database::connect($config);
            $identity = DataScope::requireFacility(DataScope::facility($pdo, $config));
            $previous = DataScope::load($identity);
            if (!hash_equals($identity, (string) ($_POST['scope_identity'] ?? ''))
                || !hash_equals(scopeHash($previous), (string) ($_POST['scope_revision'] ?? ''))) {
                throw new RuntimeException('หน่วยบริการหรือการตั้งค่าเปลี่ยน กรุณาเปิดหน้าตั้งค่าใหม่');
            }
            $input = json_decode((string) ($_POST['scope_json'] ?? ''), true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($input)) {
                throw new RuntimeException('ขอบเขตที่ส่งมาไม่ถูกต้อง');
            }
            $scope = DataScope::fromInput($input, DataScope::catalog($pdo), $previous);
            DataScope::save($identity, $scope);
            if ($scope !== $previous) {
                clearComparison();
            }
            notice('success', 'บันทึกขอบเขต JHCIS แล้ว');
            header('Location: ?page=settings');
            exit;
        }

        if ($action === 'upload') {
            clearComparison();
            $pdo = Database::connect($config);
            $identity = DataScope::requireFacility(DataScope::facility($pdo, $config));
            $scope = DataScope::load($identity);
            $path = uploadedExcelPath($_FILES['drug_catalog'] ?? []);
            $comparison = DrugMatcher::compare($pdo, $path, array_keys(DrugMatcher::CHECKS), $scope);
            $_SESSION['comparison'] = $comparison;
            $_SESSION['scope_identity'] = $identity;
            $_SESSION['scope_hash'] = scopeHash($scope);
            $_SESSION['comparison_target'] = $comparisonTarget;
            $_SESSION['comparison_id'] = bin2hex(random_bytes(16));
            $_SESSION['uploaded_file'] = (string) ($_FILES['drug_catalog']['name'] ?? basename($path));
            $_SESSION['uploaded_path'] = $path;
            unset($_SESSION['update_report']);
            notice('success', 'นำเข้าและตรวจสอบรายการเรียบร้อย');
            header('Location: ./');
            exit;
        }

        if ($action === 'update_cdrug') {
            if ((string) ($_POST['confirm_text'] ?? '') !== 'UPDATE') {
                throw new RuntimeException('กรุณาพิมพ์ UPDATE เพื่อยืนยันก่อนอัปเดตฐานข้อมูล');
            }

            if (empty($_SESSION['comparison']) || !is_array($_SESSION['comparison'])) {
                throw new RuntimeException('ไม่พบผลตรวจ กรุณาอัปโหลดและตรวจสอบไฟล์ก่อน');
            }

            $updateFields = $_POST['update_fields'] ?? [];
            if (!is_array($updateFields) || $updateFields === [] || array_filter($updateFields,
                static fn ($field): bool => !is_string($field) || !isset(DrugMatcher::CHECKS[$field]))) {
                throw new RuntimeException('กรุณาเลือกเฉพาะฟิลด์อัปเดตที่รองรับ');
            }
            $safeUpdateCodes = selectedUpdateCodesFromPost(true);
            $pdo = Database::connect($config);
            try {
                $compat = Compatibility::inspect($pdo);
                if ($compat['issues'] !== []) {
                    throw new RuntimeException('ระงับการอัปเดต: ' . implode(' · ', $compat['issues']));
                }
                $scope = verifiedScope($pdo, $config);
                unset($_SESSION['comparison_id']);
                $report = DrugMatcher::updateSelected($pdo, $_SESSION['comparison'], $safeUpdateCodes,
                    is_array($updateFields) ? $updateFields : [], $scope, $compat['engines']['cdrug']);
            } catch (Throwable $exception) {
                clearComparison();
                throw $exception;
            }
            $_SESSION['update_report'] = $report;
            if ($report['error']) {
                clearComparison();
                $_SESSION['update_report'] = $report;
                notice('error', 'หยุดการอัปเดต กรุณานำเข้าไฟล์ใหม่และตรวจค่าปัจจุบันก่อนดำเนินการต่อ');
                header('Location: ?page=update');
                exit;
            }
            try {
                $refreshed = refreshComparisonFromUploadedFile($pdo, $scope);
                if (!$refreshed) {
                    clearComparison();
                }
                $refreshMessage = $refreshed
                    ? ' และรีเฟรชผลตรวจล่าสุดแล้ว'
                    : ' แต่ไม่พบไฟล์ต้นฉบับสำหรับรีเฟรชผลตรวจ กรุณาตรวจสอบไฟล์อีกครั้ง';
            } catch (Throwable $refreshException) {
                clearComparison();
                $refreshMessage = ' แต่อ่านผลตรวจล่าสุดไม่สำเร็จ กรุณาตรวจสอบไฟล์อีกครั้ง';
            }
            notice('success', "อัปเดตสำเร็จ {$report['updated_rows']} รายการ / {$report['updated_fields']} ช่องข้อมูล{$refreshMessage}");
            header('Location: ?page=update');
            exit;
        }

        if ($action === 'export_update_excel') {
            if (empty($_SESSION['comparison']) || !is_array($_SESSION['comparison'])) {
                throw new RuntimeException('ไม่พบผลตรวจ กรุณาอัปโหลดและตรวจสอบไฟล์ก่อน');
            }

            $pdo = Database::connect($config);
            try {
                verifiedScope($pdo, $config);
                DrugMatcher::assertCurrent($pdo, $_SESSION['comparison']);
            } catch (Throwable $exception) {
                clearComparison();
                throw $exception;
            }
            exportUpdateRowsExcel($_SESSION['comparison'], selectedUpdateCodesFromPost());
        }

        if ($action === 'clear') {
            clearComparison();
            notice('success', 'ล้างผลลัพธ์บนหน้าจอแล้ว');
            header('Location: ./');
            exit;
        }
    }
} catch (Throwable $exception) {
    notice('error', $exception instanceof PDOException ? 'เกิดข้อผิดพลาดในการติดต่อ JHCIS กรุณาตรวจการเชื่อมต่อ' : $exception->getMessage());
    $failedAction = (string) ($_POST['action'] ?? '');
    $redirect = match ($failedAction) {
        'update_cdrug', 'export_update_excel' => '?page=update',
        'save_scope' => '?page=settings',
        default => './',
    };
    header('Location: ' . $redirect);
    exit;
}

$facility = null;
try {
    $connection = Database::connect($config);
    $facility = DataScope::facility($connection, $config);
} catch (Throwable $error) {
    $connection = null;
}
if (isset($_SESSION['comparison']) && (empty($facility['matches'])
    || $facility['identity'] !== ($_SESSION['scope_identity'] ?? ''))) {
    clearComparison();
    notice('error', 'ยืนยันหน่วยบริการไม่ได้หรือหน่วยบริการเปลี่ยน กรุณาตรวจสอบใหม่');
}
$notice = $_SESSION['notice'] ?? null;
unset($_SESSION['notice']);

$comparison = $_SESSION['comparison'] ?? null;
$summary = $comparison['summary'] ?? [
    'excel_count' => 0,
    'matched_code_count' => 0,
    'excel_missing_jhcis_count' => 0,
    'jhcis_missing_excel_count' => 0,
    'selected_checks' => ['tmt'],
    'overall' => ['same' => 0, 'different' => 0, 'missing_excel' => 0, 'missing_db' => 0],
    'checks' => ['tmt' => ['same' => 0, 'different' => 0, 'missing_excel' => 0, 'missing_db' => 0]],
];
$results = $comparison['results'] ?? [];
$resultCodeCounts = [];
foreach ($results as $row) {
    $drugCode = (string) ($row['drugcode'] ?? '');
    if ($drugCode === '') {
        continue;
    }

    $resultCodeCounts[$drugCode] = ($resultCodeCounts[$drugCode] ?? 0) + 1;
}

$updateRows = [];
$updateSeenCodes = [];
foreach ($results as $row) {
    $drugCode = (string) ($row['drugcode'] ?? '');
    if ($drugCode === '' || isset($updateSeenCodes[$drugCode])) {
        continue;
    }

    $row['duplicate_catalog_count'] = $resultCodeCounts[$drugCode] ?? 1;
    $updateRows[] = $row;
    $updateSeenCodes[$drugCode] = true;
}

$duplicateUpdateCodeCount = count(array_filter(
    $resultCodeCounts,
    static fn (int $count): bool => $count > 1
));
$updatePriceComparisonLabels = [
    'excel_greater' => 'Excel มากกว่า JHCIS',
    'jhcis_greater' => 'JHCIS มากกว่า Excel',
    'equal' => 'ราคาเท่ากัน',
    'not_comparable' => 'เทียบราคาไม่ได้',
];
$updatePriceComparisonCounts = array_fill_keys(array_keys($updatePriceComparisonLabels), 0);
foreach ($updateRows as $row) {
    $priceComparisonKey = updatePriceComparisonKey($row);
    $updatePriceComparisonCounts[$priceComparisonKey] = ($updatePriceComparisonCounts[$priceComparisonKey] ?? 0) + 1;
}
$excelMissingJHCIS = $comparison['excel_missing_jhcis'] ?? [];
$jhcisMissingExcel = $comparison['jhcis_missing_excel'] ?? [];
$updateReport = $_SESSION['update_report'] ?? null;
$uploadedFile = (string) ($_SESSION['uploaded_file'] ?? '');
$selectedChecks = array_keys(DrugMatcher::CHECKS);
$tableColumnCount = 6 + (count($selectedChecks) * 2);
$overallSummary = $summary['overall'] ?? ['same' => 0, 'different' => 0, 'missing_excel' => 0, 'missing_db' => 0];
$checkSummaries = $summary['checks'] ?? [];
$drugTypeCounts = [];
$drugFlagCounts = [];

foreach ($results as $row) {
    $type = normalizeFilterValue((string) ($row['drugtype'] ?? ''));
    $flag = normalizeFilterValue((string) ($row['drugflag'] ?? ''));
    $drugTypeCounts[$type] = ($drugTypeCounts[$type] ?? 0) + 1;
    $drugFlagCounts[$flag] = ($drugFlagCounts[$flag] ?? 0) + 1;
}

$jhcisMissingTypeCounts = [];
foreach ($jhcisMissingExcel as $row) {
    $type = normalizeFilterValue((string) ($row['drugtype'] ?? ''));
    $jhcisMissingTypeCounts[$type] = ($jhcisMissingTypeCounts[$type] ?? 0) + 1;
}
ksort($jhcisMissingTypeCounts, SORT_NATURAL);

if ($drugTypeCounts === []) {
    foreach (['1', '2', '3', '4', '5', '6', '7', '10', '11', '91'] as $type) {
        $drugTypeCounts[$type] = 0;
    }
}

ksort($drugTypeCounts, SORT_NATURAL);
ksort($drugFlagCounts, SORT_NATURAL);

$drugFlagLabels = DrugMatcher::DRUG_FLAGS;
if (isset($drugFlagCounts['(blank)'])) {
    $drugFlagLabels['(blank)'] = 'ไม่ระบุสถานะ';
}

$statusFilters = [
    'same' => ['label' => 'ตรงกันทั้งหมด', 'count' => (int) ($overallSummary['same'] ?? 0)],
    'different' => ['label' => 'มีรายการไม่ตรง', 'count' => (int) ($overallSummary['different'] ?? 0)],
    'missing_excel' => ['label' => 'ไฟล์ Drug Catalog ไม่มีข้อมูล', 'count' => (int) ($overallSummary['missing_excel'] ?? 0)],
    'missing_db' => ['label' => 'ฐานข้อมูล JHCIS ไม่มีข้อมูล', 'count' => (int) ($overallSummary['missing_db'] ?? 0)],
];
$activePage = (string) ($_GET['page'] ?? 'results');
$activePage = in_array($activePage, ['coverage', 'update', 'settings'], true) ? $activePage : 'results';
$assetVersion = (string) max(
    (int) @filemtime(__DIR__ . '/assets/app.css'),
    (int) @filemtime(__DIR__ . '/assets/app.js')
);
?>
<!doctype html>
<html lang="th">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>TMT Drug Catalog Checker</title>
    <link rel="stylesheet" href="assets/app.css?v=<?= h($assetVersion) ?>">
</head>
<body class="page-<?= h($activePage) ?>">
    <svg class="interface-symbols" aria-hidden="true" xmlns="http://www.w3.org/2000/svg">
        <symbol id="icon-home" viewBox="0 0 24 24"><path d="m3 11 9-8 9 8M5 10v10h5v-6h4v6h5V10"/></symbol>
        <symbol id="icon-search" viewBox="0 0 24 24"><circle cx="10.5" cy="10.5" r="6.5"/><path d="m16 16 5 5"/></symbol>
        <symbol id="icon-layers" viewBox="0 0 24 24"><path d="m12 3 9 5-9 5-9-5 9-5ZM3 12l9 5 9-5M3 16l9 5 9-5"/></symbol>
        <symbol id="icon-repeat" viewBox="0 0 24 24"><path d="M20 7V3m0 4h-4M4 17v4m0-4h4M20 7A9 9 0 0 0 5 8m-1 9a9 9 0 0 0 15-1"/></symbol>
        <symbol id="icon-settings" viewBox="0 0 24 24"><path d="m9 3 6 0 1 3 3 1 2 4-2 3v3l-4 3-3-1-3 1-4-3v-3l-2-3 2-4 3-1z"/><circle cx="12" cy="12" r="3"/></symbol>
        <symbol id="icon-upload" viewBox="0 0 24 24"><path d="M12 16V3m-5 5 5-5 5 5M4 13v6a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-6"/></symbol>
        <symbol id="icon-file" viewBox="0 0 24 24"><path d="M6 3h8l4 4v14H6zm8 0v5h4M9 12l6 6m0-6-6 6"/></symbol>
        <symbol id="icon-db" viewBox="0 0 24 24"><ellipse cx="12" cy="5" rx="8" ry="3"/><path d="M4 5v14c0 4 16 4 16 0V5M4 12c0 4 16 4 16 0"/></symbol>
        <symbol id="icon-bars" viewBox="0 0 24 24"><path d="M3 20h18M5 20V12h3v8m3 0V8h3v12m3 0V4h3v16"/></symbol>
        <symbol id="icon-warn" viewBox="0 0 24 24"><path d="m12 3 10 17H2Zm0 6v5m0 3v.1"/></symbol>
        <symbol id="icon-check" viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="m8 12 3 3 5-6"/></symbol>
        <symbol id="icon-cross" viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="m9 9 6 6m0-6-6 6"/></symbol>
        <symbol id="icon-filter" viewBox="0 0 24 24"><path d="M3 4h18l-7 8v6l-4 2v-8Z"/></symbol>
        <symbol id="icon-list" viewBox="0 0 24 24"><path d="M8 6h13M8 12h13M8 18h13M3 6h1m-1 6h1m-1 6h1"/></symbol>
        <symbol id="icon-link" viewBox="0 0 24 24"><path d="m10 14 4-4M8 15l-2 2a3 3 0 0 1-4-4l5-5a3 3 0 0 1 4 0m2 8a3 3 0 0 0 4 0l5-5a3 3 0 0 0-4-4l-2 2"/></symbol>
    </svg>
    <div class="app-shell">
        <header class="topbar">
            <a class="brand" href="./">
                <span class="brand-mark" aria-hidden="true"></span>
                <span><span class="system-name">JHCIS · DRUG CATALOG</span>
                <span class="brand-title">TMT Drug Catalog Checker</span></span>
            </a>
            <nav class="topbar-actions" aria-label="เมนูหลัก">
                <?php foreach (['home' => ['./', 'หน้าหลัก', 'home'], 'results' => ['./', 'ผลตรวจ', 'search'],
                    'coverage' => ['?page=coverage', 'ความครอบคลุม', 'layers'], 'update' => ['?page=update', 'อัปเดต JHCIS', 'repeat'],
                    'settings' => ['?page=settings', 'ตั้งค่า', 'settings']] as $page => [$url, $label, $icon]): ?>
                    <a class="nav-button <?= $activePage === $page ? 'is-active' : '' ?>" href="<?= h($url) ?>"<?= $activePage === $page ? ' aria-current="page"' : '' ?>><svg class="ui-icon" aria-hidden="true"><use href="#icon-<?= h($icon) ?>"/></svg><?= h($label) ?></a>
                <?php endforeach; ?>
                <form method="post">
                    <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
                    <input type="hidden" name="action" value="clear">
                    <button class="icon-button" type="submit" title="ล้างผลลัพธ์" aria-label="ล้างผลลัพธ์">
                        <span aria-hidden="true">↻</span>
                    </button>
                </form>
            </nav>
        </header>
        <p class="scope-summary connection-status">
            <?php if ($facility): ?>
                <b>JHCIS <?= h($facility['code']) ?></b><strong><?= h($facility['name']) ?></strong>
                <span class="<?= $facility['matches'] ? 'verified-status' : 'unverified-status' ?>"><svg class="ui-icon" aria-hidden="true"><use href="#icon-<?= $facility['matches'] ? 'check' : 'warn' ?>"/></svg><?= $facility['matches'] ? 'PCUCODE ตรงกัน' : 'PCUCODE ไม่ตรงหรือยังไม่ได้ตั้งค่า' ?></span>
            <?php else: ?>
                ยืนยันหน่วยบริการ JHCIS ไม่ได้
            <?php endif; ?>
            <span><svg class="ui-icon" aria-hidden="true"><use href="#icon-db"/></svg><?= h($config['host']) ?>:<?= (int) $config['port'] ?> · <?= h($config['database']) ?></span>
            <button class="ghost-button small-button" type="button" data-open-settings><svg class="ui-icon" aria-hidden="true"><use href="#icon-link"/></svg>ตั้งค่าการเชื่อมต่อ</button>
        </p>

        <?php if ($notice): ?>
            <div class="notice notice-<?= h((string) $notice['type']) ?>" role="<?= $notice['type'] === 'error' ? 'alert' : 'status' ?>"><?= h((string) $notice['message']) ?></div>
        <?php endif; ?>

        <main class="layout">
            <?php if ($activePage === 'settings'): ?>
                <?php require __DIR__ . '/src/scope-settings.php'; ?>
            <?php else: ?>
            <section class="control-panel" aria-label="นำเข้าไฟล์">
                <div class="panel-block">
                    <form class="upload-box" id="importForm" method="post" enctype="multipart/form-data">
                        <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
                        <input type="hidden" name="action" value="upload">
                        <div class="import-file">
                        <div class="section-heading">
                            <svg class="ui-icon" aria-hidden="true"><use href="#icon-upload"/></svg>
                            <div><h1>นำเข้าไฟล์ Drug Catalog</h1>
                            <p>เลือกไฟล์ Drug Catalog ที่ผ่านการตรวจแล้ว</p></div>
                        </div>
                        <label class="file-drop">
                            <span class="file-icon" aria-hidden="true"><svg class="ui-icon"><use href="#icon-file"/></svg></span>
                            <span>
                                <strong>คลิกเพื่อเลือกไฟล์ Drug Catalog</strong>
                                <small>รองรับ .xls และ .xlsx · <span id="fileName"><?= $uploadedFile !== '' ? h($uploadedFile) : 'ยังไม่ได้เลือกไฟล์' ?></span></small>
                            </span>
                            <input id="drugCatalog" name="drug_catalog" type="file" accept=".xls,.xlsx" required>
                        </label>
                        </div>
                        <div class="compare-options">
                            <strong><svg class="ui-icon" aria-hidden="true"><use href="#icon-db"/></svg>ตรวจ TMT, DC24 และราคายาพร้อมกัน</strong>
                            <button class="primary-button" type="submit"><svg class="ui-icon" aria-hidden="true"><use href="#icon-search"/></svg>ตรวจสอบข้อมูล <span aria-hidden="true">→</span></button>
                        </div>
                    </form>
                </div>
            </section>

            <section class="workspace" aria-label="ผลการตรวจสอบ">
                <div class="summary-card">
                <div class="summary-heading"><h2><svg class="ui-icon" aria-hidden="true"><use href="#icon-bars"/></svg>สรุปข้อมูลไฟล์นำเข้า</h2>
                <?php if (isset($summary['db_total'])): ?>
                    <p class="scope-summary">JHCIS ทั้งหมด <?= number_format($summary['db_total']) ?> · ในขอบเขต <?= number_format($summary['db_scoped']) ?> · นอกขอบเขต <?= number_format($summary['db_excluded']) ?> · แถว Excel ที่พบใน JHCIS แต่นอกขอบเขต <?= number_format(count($comparison['excluded_excel'])) ?></p>
                <?php else: ?>
                    <p class="scope-summary">ขอบเขตเริ่มต้น 01, 04, 05, 06, 10 เฉพาะรายการมีใช้ · <a href="?page=settings">ดูการตั้งค่าของหน่วยบริการ</a></p>
                <?php endif; ?>
                </div>
                <div class="summary-grid">
                    <article class="metric">
                        <svg class="ui-icon" aria-hidden="true"><use href="#icon-file"/></svg>
                        <span>รายการในไฟล์</span>
                        <strong><?= number_format((int) $summary['excel_count']) ?></strong>
                    </article>
                    <article class="metric">
                        <svg class="ui-icon" aria-hidden="true"><use href="#icon-db"/></svg>
                        <span>พบใน cdrug</span>
                        <strong><?= number_format((int) $summary['matched_code_count']) ?></strong>
                    </article>
                    <article class="metric metric-warn">
                        <svg class="ui-icon" aria-hidden="true"><use href="#icon-warn"/></svg>
                        <span>Excel มี แต่ JHCIS ไม่มี</span>
                        <strong><?= number_format((int) $summary['excel_missing_jhcis_count']) ?></strong>
                    </article>
                    <article class="metric metric-muted">
                        <svg class="ui-icon" aria-hidden="true"><use href="#icon-warn"/></svg>
                        <span>JHCIS มี แต่ Excel ไม่มี</span>
                        <strong><?= number_format((int) $summary['jhcis_missing_excel_count']) ?></strong>
                    </article>
                    <article class="metric metric-good">
                        <svg class="ui-icon" aria-hidden="true"><use href="#icon-check"/></svg>
                        <span>ตรงกันทั้งหมด</span>
                        <strong><?= number_format((int) ($overallSummary['same'] ?? 0)) ?></strong>
                    </article>
                    <article class="metric metric-warn">
                        <svg class="ui-icon" aria-hidden="true"><use href="#icon-repeat"/></svg>
                        <span>มีรายการไม่ตรง</span>
                        <strong><?= number_format((int) ($overallSummary['different'] ?? 0)) ?></strong>
                    </article>
                    <article class="metric metric-muted">
                        <svg class="ui-icon" aria-hidden="true"><use href="#icon-cross"/></svg>
                        <span>ไม่มีข้อมูลครบ</span>
                        <strong><?= number_format((int) ($overallSummary['missing_excel'] ?? 0) + (int) ($overallSummary['missing_db'] ?? 0)) ?></strong>
                    </article>
                </div>
                </div>

                <?php if ($activePage === 'results'): ?>
                <div class="comparison-middle">
                <section class="check-summary-panel" aria-label="สรุปตามรายการตรวจ">
                    <div class="summary-panel-header">
                        <strong><svg class="ui-icon" aria-hidden="true"><use href="#icon-layers"/></svg>สรุปผลตามรายการตรวจ</strong>
                        <span>ยอดรวมก่อนกรอง เฉพาะรายการที่พบรหัสยาใน cdrug</span>
                    </div>
                    <div class="summary-matrix-wrap">
                        <table class="summary-matrix">
                            <thead>
                                <tr>
                                    <th>รายการตรวจ</th>
                                    <th>ตรง</th>
                                    <th>ไม่ตรง</th>
                                    <th>ไฟล์ Drug Catalog ไม่มีข้อมูล</th>
                                    <th>ฐานข้อมูล JHCIS ไม่มีข้อมูล</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($selectedChecks as $checkKey): ?>
                                    <?php
                                    $check = DrugMatcher::CHECKS[$checkKey] ?? null;
                                    $checkSummary = $checkSummaries[$checkKey] ?? ['same' => 0, 'different' => 0, 'missing_excel' => 0, 'missing_db' => 0];
                                    ?>
                                    <?php if ($check): ?>
                                        <tr>
                                            <th scope="row"><?= h((string) $check['label']) ?></th>
                                            <td><span class="matrix-value matrix-good"><?= number_format((int) $checkSummary['same']) ?></span></td>
                                            <td><span class="matrix-value matrix-warn"><?= number_format((int) $checkSummary['different']) ?></span></td>
                                            <td><span class="matrix-value matrix-muted"><?= number_format((int) $checkSummary['missing_excel']) ?></span></td>
                                            <td><span class="matrix-value matrix-danger"><?= number_format((int) $checkSummary['missing_db']) ?></span></td>
                                        </tr>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </section>

                <?php elseif ($activePage === 'coverage'): ?>
                <div class="coverage-grid" aria-label="ผลตรวจความครอบคลุมรหัสยา">
                    <?php if (!empty($comparison['excluded_excel'])): ?>
                        <details class="coverage-panel">
                            <summary><strong>พบใน JHCIS แต่นอกขอบเขต</strong><span><?= number_format(count($comparison['excluded_excel'])) ?> แถว</span></summary>
                            <div class="coverage-table-wrap"><table class="coverage-table">
                                <thead><tr><th>แถว Excel</th><th>รหัสยา</th><th>ชื่อรายการ</th><th>หมวดหมู่</th></tr></thead>
                                <tbody><?php foreach ($comparison['excluded_excel'] as $entry): ?>
                                    <tr><td><?= (int) $entry['excel_row'] ?></td><td><code><?= h($entry['drugcode']) ?></code></td><td><?= tableDrugText((string) $entry['drugname']) ?></td><td><?= h((string) $entry['drugtype']) ?></td></tr>
                                <?php endforeach; ?></tbody>
                            </table></div>
                        </details>
                    <?php endif; ?>
                    <details class="coverage-panel" <?= $excelMissingJHCIS !== [] ? 'open' : '' ?>>
                        <summary>
                            <strong>Excel มี แต่ JHCIS ไม่มี</strong>
                            <span><?= number_format(count($excelMissingJHCIS)) ?> รายการ</span>
                        </summary>
                        <div class="coverage-filter-bar coverage-filter-bar-simple">
                            <input class="coverage-filter" data-coverage-filter="search" data-coverage-target="excel-missing" type="search" placeholder="ค้นหา HOSPDRUGCODE หรือชื่อยา">
                            <button class="ghost-button small-button coverage-clear" type="button" data-coverage-clear="excel-missing">ล้างตัวกรอง</button>
                        </div>
                        <div class="coverage-table-wrap">
                            <table class="coverage-table" data-sortable-table="excel-missing">
                                <thead>
                                    <tr>
                                        <th><button class="sort-button" type="button" data-sort-type="number">แถว Excel</button></th>
                                        <th><button class="sort-button" type="button">HOSPDRUGCODE</button></th>
                                        <th><button class="sort-button" type="button">ชื่อยาในไฟล์</button></th>
                                        <th><button class="sort-button" type="button">Generic / Strength</button></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if ($excelMissingJHCIS === []): ?>
                                        <tr><td colspan="4">ไม่พบรายการกลุ่มนี้</td></tr>
                                    <?php endif; ?>
                                    <?php foreach ($excelMissingJHCIS as $row): ?>
                                        <?php
                                        $excelMissingSearch = mb_strtolower(trim((string) $row['hospdrugcode'] . ' ' . $row['trade_name'] . ' ' . $row['generic_name'] . ' ' . $row['strength']), 'UTF-8');
                                        ?>
                                        <tr class="coverage-row" data-coverage-group="excel-missing" data-coverage-search="<?= h($excelMissingSearch) ?>">
                                            <td data-sort-value="<?= h((string) $row['excel_row']) ?>"><?= h((string) $row['excel_row']) ?></td>
                                            <td data-sort-value="<?= h((string) $row['hospdrugcode']) ?>"><code><?= h((string) $row['hospdrugcode']) ?></code></td>
                                            <td data-sort-value="<?= h((string) $row['trade_name']) ?>"><?= tableDrugText((string) $row['trade_name']) ?></td>
                                            <td data-sort-value="<?= h(trim((string) $row['generic_name'] . ' ' . $row['strength'])) ?>"><?= tableDrugText(trim((string) $row['generic_name'] . ' ' . $row['strength']), '', true) ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </details>

                    <details class="coverage-panel">
                        <summary>
                            <strong>JHCIS มี แต่ Excel ไม่มี</strong>
                            <span><?= number_format(count($jhcisMissingExcel)) ?> รายการ</span>
                        </summary>
                        <div class="coverage-filter-bar">
                            <input class="coverage-filter" data-coverage-filter="search" data-coverage-target="jhcis-missing" type="search" placeholder="ค้นหา drugcode หรือชื่อยา">
                            <select class="coverage-filter" data-coverage-filter="flag" data-coverage-target="jhcis-missing">
                                <option value="">ทุกสถานะ</option>
                                <?php foreach (DrugMatcher::DRUG_FLAGS as $flag => $label): ?>
                                    <option value="<?= h((string) $flag) ?>"><?= h((string) $label) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <select class="coverage-filter" data-coverage-filter="type" data-coverage-target="jhcis-missing">
                                <option value="">ทุกประเภท</option>
                                <?php foreach ($jhcisMissingTypeCounts as $type => $count): ?>
                                    <?php $typeValue = (string) $type; ?>
                                    <option value="<?= h($typeValue) ?>"><?= h($typeValue === '(blank)' ? 'ไม่ระบุ' : DrugMatcher::typeLabel($typeValue)) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <button class="ghost-button small-button coverage-clear" type="button" data-coverage-clear="jhcis-missing">ล้างตัวกรอง</button>
                        </div>
                        <?php if ($jhcisMissingTypeCounts !== []): ?>
                            <div class="coverage-type-strip">
                                <?php foreach ($jhcisMissingTypeCounts as $type => $count): ?>
                                    <?php $typeValue = (string) $type; ?>
                                    <span>
                                        <small><?= h($typeValue === '(blank)' ? 'ไม่ระบุ' : DrugMatcher::typeLabel($typeValue)) ?></small>
                                        <strong><?= number_format((int) $count) ?></strong>
                                    </span>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                        <div class="coverage-table-wrap">
                            <table class="coverage-table" data-sortable-table="jhcis-missing">
                                <thead>
                                    <tr>
                                        <th><button class="sort-button" type="button">drugcode</button></th>
                                        <th><button class="sort-button" type="button">ชื่อยาใน JHCIS</button></th>
                                        <th><button class="sort-button" type="button">สถานะ</button></th>
                                        <th><button class="sort-button" type="button">ประเภท</button></th>
                                        <th><button class="sort-button" type="button">TMT</button></th>
                                        <th><button class="sort-button" type="button">DC24</button></th>
                                        <th><button class="sort-button" type="button" data-sort-type="number">ราคา</button></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if ($jhcisMissingExcel === []): ?>
                                        <tr><td colspan="7">ไม่พบรายการกลุ่มนี้</td></tr>
                                    <?php endif; ?>
                                    <?php foreach ($jhcisMissingExcel as $row): ?>
                                        <?php
                                        $missingType = normalizeFilterValue((string) $row['drugtype']);
                                        $missingFlag = normalizeFilterValue((string) $row['drugflag']);
                                        $missingSearch = mb_strtolower(trim((string) $row['drugcode'] . ' ' . $row['drugname'] . ' ' . $row['tmtcode'] . ' ' . $row['drugcode24'] . ' ' . $row['sell']), 'UTF-8');
                                        ?>
                                        <tr class="coverage-row"
                                            data-coverage-group="jhcis-missing"
                                            data-coverage-type="<?= h($missingType) ?>"
                                            data-coverage-flag="<?= h($missingFlag) ?>"
                                            data-coverage-search="<?= h($missingSearch) ?>">
                                            <td data-sort-value="<?= h((string) $row['drugcode']) ?>"><code><?= h((string) $row['drugcode']) ?></code></td>
                                            <td data-sort-value="<?= h((string) $row['drugname']) ?>"><?= tableDrugText((string) $row['drugname']) ?></td>
                                            <td data-sort-value="<?= h((string) $row['drugflag_label']) ?>"><?= h((string) $row['drugflag_label']) ?></td>
                                            <td data-sort-value="<?= h((string) $row['drugtype_label']) ?>"><?= h((string) $row['drugtype_label']) ?></td>
                                            <td data-sort-value="<?= h((string) $row['tmtcode']) ?>"><code><?= h((string) $row['tmtcode']) ?></code></td>
                                            <td data-sort-value="<?= h((string) $row['drugcode24']) ?>"><?= tableCode((string) $row['drugcode24'], true) ?></td>
                                            <td data-sort-value="<?= h((string) $row['sell']) ?>"><code><?= h((string) $row['sell']) ?></code></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </details>
                </div>

                <?php else: ?>
                <section class="update-panel" aria-label="อัปเดตรายการยาใน JHCIS">
                    <div class="summary-panel-header">
                        <strong>อัปเดตรายการยาใน JHCIS จากไฟล์ Excel</strong>
                        <span>อ้างอิง HOSPDRUGCODE กับ cdrug.drugcode เท่านั้น</span>
                    </div>

                    <?php if ($updateReport): ?>
                        <div class="update-report">
                            <strong>ผลการอัปเดตล่าสุด</strong>
                            <span>อัปเดต <?= number_format((int) $updateReport['updated_rows']) ?> รายการ / <?= number_format((int) $updateReport['updated_fields']) ?> ช่องข้อมูล</span>
                            <?php if (isset($updateReport['skipped_rows'])): ?>
                                <span>ข้าม <?= (int) $updateReport['skipped_rows'] ?> แถว · ล้มเหลว <?= (int) $updateReport['failed_rows'] ?> · ยังไม่ประมวลผล <?= (int) $updateReport['unprocessed_rows'] ?> · คืนค่าด้วย transaction <?= (int) $updateReport['rolled_back_rows'] ?> · ยังยืนยันไม่ได้ <?= (int) $updateReport['uncertain_rows'] ?></span>
                                <?php if ($updateReport['error']): ?><pre><?= h(implode("\n", $updateReport['details'])) ?></pre><?php endif; ?>
                            <?php endif; ?>
                            <span>ข้ามค่าเดิม <?= number_format((int) $updateReport['skipped_same']) ?>, Excel ว่าง <?= number_format((int) $updateReport['skipped_empty_excel']) ?>, DB เปลี่ยนระหว่างทาง <?= number_format((int) $updateReport['skipped_stale']) ?></span>
                        </div>
                    <?php endif; ?>

                    <?php if ($duplicateUpdateCodeCount > 0): ?>
                        <div class="notice notice-error">
                            พบ HOSPDRUGCODE ซ้ำในไฟล์ Excel <?= number_format($duplicateUpdateCodeCount) ?> รหัส ระบบจะแสดงรหัสละหนึ่งแถวและปิดการเลือกอัปเดตรหัสที่ซ้ำ เพื่อป้องกันการนำค่าผิดแถวไปเขียนลง cdrug
                        </div>
                    <?php endif; ?>

                    <form method="post" id="updateForm">
                        <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
                        <input type="hidden" name="action" value="update_cdrug">

                        <div class="update-toolbar">
                            <div class="update-field-group">
                                <strong>เลือกข้อมูลที่จะอัปเดต</strong>
                                <?php foreach (DrugMatcher::CHECKS as $checkKey => $check): ?>
                                    <label class="check-chip">
                                        <input type="checkbox" name="update_fields[]" value="<?= h((string) $checkKey) ?>">
                                        <span><?= h((string) $check['label']) ?></span>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                            <div class="update-actions">
                                <button class="secondary-button" type="submit" name="action" value="export_update_excel" formnovalidate>Export Excel</button>
                                <div class="update-confirm-group">
                                <input class="update-confirm-input" name="confirm_text" type="text" aria-label="พิมพ์ UPDATE เพื่อยืนยัน" placeholder="พิมพ์ UPDATE เพื่อยืนยัน">
                                <button class="primary-button danger-button" type="submit">อัปเดต JHCIS</button>
                                </div>
                            </div>
                        </div>

                        <div class="update-filter-bar">
                            <label class="update-filter-field">
                                <span>ค้นหา</span>
                                <input class="update-filter" data-update-filter="search" type="search" placeholder="drugcode หรือชื่อยา">
                            </label>
                            <label class="update-filter-field">
                                <span>ผลตรวจ</span>
                                <select class="update-filter" data-update-filter="status">
                                    <option value="">ทุกผลตรวจ</option>
                                    <?php foreach ($statusFilters as $statusKey => $status): ?>
                                        <option value="<?= h((string) $statusKey) ?>"><?= h((string) $status['label']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </label>
                            <label class="update-filter-field">
                                <span>สถานะ Excel</span>
                                <select class="update-filter" data-update-filter="duplicate">
                                    <option value="">ทุกสถานะ Excel</option>
                                    <option value="duplicate">Excel ซ้ำ (<?= number_format($duplicateUpdateCodeCount) ?>)</option>
                                    <option value="unique">Excel ไม่ซ้ำ</option>
                                </select>
                            </label>
                            <label class="update-filter-field">
                                <span>ราคา Excel / JHCIS</span>
                                <select class="update-filter" data-update-filter="price">
                                    <option value="">ทุกราคา</option>
                                    <?php foreach ($updatePriceComparisonLabels as $priceKey => $priceLabel): ?>
                                        <option value="<?= h((string) $priceKey) ?>"><?= h($priceLabel) ?> (<?= number_format((int) ($updatePriceComparisonCounts[$priceKey] ?? 0)) ?>)</option>
                                    <?php endforeach; ?>
                                </select>
                            </label>
                            <label class="update-filter-field">
                                <span>สถานะยา</span>
                                <select class="update-filter" data-update-filter="flag">
                                    <option value="">ทุกสถานะ</option>
                                    <?php foreach ($drugFlagLabels as $flag => $label): ?>
                                        <option value="<?= h((string) $flag) ?>"><?= h((string) $label) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </label>
                            <label class="update-filter-field">
                                <span>ประเภทยา</span>
                                <select class="update-filter" data-update-filter="type">
                                    <option value="">ทุกประเภท</option>
                                    <?php foreach ($drugTypeCounts as $type => $count): ?>
                                        <?php $typeValue = (string) $type; ?>
                                        <option value="<?= h($typeValue) ?>"><?= h($typeValue === '(blank)' ? 'ไม่ระบุ' : DrugMatcher::typeLabel($typeValue)) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </label>
                            <button class="ghost-button small-button" id="selectVisibleUpdateRows" type="button">เลือกทั้งหมดที่กรอง</button>
                            <button class="ghost-button small-button" id="clearUpdateSelection" type="button">ล้างที่เลือก</button>
                        </div>

                        <div class="update-meta">
                            <span><strong id="updateVisibleCount"><?= number_format(count($updateRows)) ?></strong> รายการที่แสดง</span>
                            <span><strong id="updateSelectedCount">0</strong> รายการที่เลือก</span>
                        </div>

                        <div class="table-wrap">
                            <table class="update-table">
                                <thead>
                                    <tr>
                                        <th>เลือก</th>
                                        <th>drugcode</th>
                                        <th>ชื่อยา</th>
                                        <th>สถานะ</th>
                                        <th>ประเภท</th>
                                        <th>TMT Excel / JHCIS</th>
                                        <th>DC24 Excel / JHCIS</th>
                                        <th>ราคา Excel / JHCIS</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($updateRows as $row): ?>
                                        <?php
                                        $rowType = normalizeFilterValue((string) $row['drugtype']);
                                        $rowFlag = normalizeFilterValue((string) $row['drugflag']);
                                        $duplicateCatalogCount = (int) ($row['duplicate_catalog_count'] ?? 1);
                                        $isDuplicateCatalogCode = $duplicateCatalogCount > 1;
                                        $priceComparisonKey = updatePriceComparisonKey($row);
                                        $updateSearch = mb_strtolower(trim((string) $row['drugcode'] . ' ' . $row['drugname'] . ' ' . $row['trade_name'] . ' ' . $row['generic_name']), 'UTF-8');
                                        ?>
                                        <tr class="update-row"
                                            data-update-search="<?= h($updateSearch) ?>"
                                            data-update-status="<?= h((string) $row['match_key']) ?>"
                                            data-update-flag="<?= h($rowFlag) ?>"
                                            data-update-duplicate="<?= $isDuplicateCatalogCode ? 'duplicate' : 'unique' ?>"
                                            data-update-price="<?= h($priceComparisonKey) ?>"
                                            data-update-type="<?= h($rowType) ?>">
                                            <td>
                                                <input type="hidden" name="update_tokens[<?= h((string) $row['drugcode']) ?>]" value="<?= h(updateRowToken((string) $row['drugcode'])) ?>">
                                                <input class="update-row-check" type="checkbox" name="update_codes[]" value="<?= h((string) $row['drugcode']) ?>" <?= $isDuplicateCatalogCode ? 'disabled' : '' ?>>
                                            </td>
                                            <td><code><?= h((string) $row['drugcode']) ?></code></td>
                                            <td>
                                                <?= tableDrugText((string) $row['drugname'], implode("\n", array_filter([
                                                    (string) $row['trade_name'],
                                                    trim((string) $row['generic_name'] . ' ' . $row['strength']),
                                                ], static fn (string $text): bool => $text !== ''))) ?>
                                                <?php if ($isDuplicateCatalogCode): ?>
                                                    <span class="status-pill status-different">Excel ซ้ำ <?= number_format($duplicateCatalogCount) ?> แถว</span>
                                                <?php endif; ?>
                                            </td>
                                            <td><?= h((string) $row['drugflag_label']) ?></td>
                                            <td><?= h((string) $row['drugtype_label']) ?></td>
                                            <?php foreach (['tmt', 'ndc24', 'price'] as $fieldKey): ?>
                                                <?php $comparisonRow = $row['comparisons'][$fieldKey] ?? ['excel' => '', 'database' => '', 'status_key' => 'missing_excel', 'status_label' => 'ไม่ได้ตรวจ']; ?>
                                                <td>
                                                    <span>Drug Catalogue: <?= tableCode((string) $comparisonRow['excel'], $fieldKey === 'ndc24') ?></span>
                                                    <span>JHCIS: <?= tableCode((string) $comparisonRow['database'], $fieldKey === 'ndc24') ?></span>
                                                    <span class="status-pill status-<?= h((string) $comparisonRow['status_key']) ?>"><?= h((string) $comparisonRow['status_label']) ?></span>
                                                </td>
                                            <?php endforeach; ?>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </form>
                </section>
                <?php endif; ?>

                <?php if ($activePage === 'results'): ?>
                <section class="filters-card" aria-label="ตัวกรองรายการ">
                <div class="filter-actions">
                    <h2><svg class="ui-icon" aria-hidden="true"><use href="#icon-filter"/></svg>ตัวกรองรายการ</h2>
                    <button class="ghost-button small-button" type="button" id="clearFilters">แสดงทั้งหมด</button>
                </div>
                <div class="view-options" aria-label="เลือกข้อมูลที่ต้องการดู">
                    <div class="view-options-title">
                        <strong>เลือกข้อมูลที่ต้องการดู</strong>
                        <span>เปิดหรือปิดคอลัมน์ในตาราง</span>
                    </div>
                    <div class="view-toggle-group">
                        <?php foreach ($selectedChecks as $checkKey): ?>
                            <?php $check = DrugMatcher::CHECKS[$checkKey] ?? null; ?>
                            <?php if ($check): ?>
                                <label class="view-toggle is-active" aria-pressed="true">
                                    <input class="view-check" type="checkbox" value="<?= h((string) $checkKey) ?>" checked>
                                    <span><?= h((string) $check['label']) ?></span>
                                </label>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </div>
                </div>

                <div class="category-strip" aria-label="หมวดหมู่ผลตรวจ">
                    <span class="filter-title">ผลการตรวจ</span>
                    <?php foreach ($statusFilters as $statusKey => $status): ?>
                        <label class="category-chip category-<?= h($statusKey) ?>">
                            <input class="filter-check" type="checkbox" data-filter="status" value="<?= h($statusKey) ?>">
                            <span><?= h($status['label']) ?></span>
                            <strong title="ยอดรวมก่อนกรองทุกฟิลด์"><?= number_format($status['count']) ?></strong>
                        </label>
                    <?php endforeach; ?>
                </div>

                <div class="table-tools">
                    <div class="filter-group" aria-label="กรองสถานะการใช้งาน">
                        <span class="filter-title">สถานะการใช้</span>
                        <?php foreach ($drugFlagLabels as $flag => $label): ?>
                            <label class="check-chip">
                                <input class="filter-check" type="checkbox" data-filter="flag" value="<?= h((string) $flag) ?>">
                                <span><?= h($label) ?></span>
                                <strong><?= number_format((int) ($drugFlagCounts[(string) $flag] ?? 0)) ?></strong>
                            </label>
                        <?php endforeach; ?>
                    </div>
                    <div class="filter-group type-filter" aria-label="กรองประเภทรายการ">
                        <span class="filter-title">ประเภทรายการ</span>
                        <?php foreach ($drugTypeCounts as $type => $count): ?>
                            <?php $typeValue = (string) $type; ?>
                            <label class="check-chip">
                                <input class="filter-check" type="checkbox" data-filter="type" value="<?= h($typeValue) ?>">
                                <span><?= h($typeValue === '(blank)' ? 'ไม่ระบุ' : DrugMatcher::typeLabel($typeValue)) ?></span>
                                <strong><?= number_format((int) $count) ?></strong>
                            </label>
                        <?php endforeach; ?>
                    </div>
                </div>
                </section>
                </div>

                <section class="results-card" aria-labelledby="resultsTitle">
                <div class="result-meta">
                    <h2 id="resultsTitle"><svg class="ui-icon" aria-hidden="true"><use href="#icon-list"/></svg>ผลการตรวจรายการ</h2>
                    <div>
                        <span id="visibleCount"><?= number_format(count($results)) ?></span>
                        <span>รายการที่แสดงจากทั้งหมด <?= number_format(count($results)) ?> รายการ</span>
                    </div>
                    <label class="results-search"><svg class="ui-icon" aria-hidden="true"><use href="#icon-search"/></svg><input type="search" id="searchInput" aria-label="ค้นหารหัสหรือชื่อยา" placeholder="ค้นหารหัสยา ชื่อยา…"></label>
                    <button class="ghost-button small-button" id="clearColumnFilters" type="button">ล้างตัวกรองในตาราง</button>
                </div>

                <div class="table-wrap">
                    <table id="resultTable">
                        <thead>
                            <tr>
                                <th>ผลตรวจ</th>
                                <th>HOSPDRUGCODE</th>
                                <?php foreach ($selectedChecks as $checkKey): ?>
                                    <?php $check = DrugMatcher::CHECKS[$checkKey] ?? null; ?>
                                    <?php if ($check): ?>
                                        <th data-check-column="<?= h((string) $checkKey) ?>"><?= h((string) $check['excel_label']) ?></th>
                                        <th data-check-column="<?= h((string) $checkKey) ?>"><?= h((string) $check['db_label']) ?></th>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                                <th>ชื่อยาในไฟล์</th>
                                <th>ชื่อยาในฐานข้อมูล</th>
                                <th>สถานะ</th>
                                <th>ประเภท</th>
                            </tr>
                            <tr class="column-filter-row">
                                <th>
                                    <select class="column-filter" data-column-filter="status" aria-label="กรองผลตรวจ">
                                        <option value="">ทั้งหมด</option>
                                        <?php foreach ($statusFilters as $statusKey => $status): ?>
                                            <option value="<?= h((string) $statusKey) ?>"><?= h((string) $status['label']) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </th>
                                <th>
                                    <input class="column-filter" data-column-filter="code" type="search" placeholder="ค้นหารหัส" aria-label="กรอง HOSPDRUGCODE">
                                </th>
                                <?php foreach ($selectedChecks as $checkKey): ?>
                                    <?php $check = DrugMatcher::CHECKS[$checkKey] ?? null; ?>
                                    <?php if ($check): ?>
                                        <th data-check-column="<?= h((string) $checkKey) ?>">
                                            <input class="column-filter" data-column-filter="check" data-check-key="<?= h((string) $checkKey) ?>" data-check-side="excel" type="search" placeholder="ค้นหา" aria-label="กรอง <?= h((string) $check['excel_label']) ?>">
                                        </th>
                                        <th data-check-column="<?= h((string) $checkKey) ?>">
                                            <input class="column-filter" data-column-filter="check" data-check-key="<?= h((string) $checkKey) ?>" data-check-side="database" type="search" placeholder="ค้นหา" aria-label="กรอง <?= h((string) $check['db_label']) ?>">
                                        </th>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                                <th>
                                    <input class="column-filter" data-column-filter="file-name" type="search" placeholder="ค้นหาชื่อยา" aria-label="กรองชื่อยาในไฟล์">
                                </th>
                                <th>
                                    <input class="column-filter" data-column-filter="db-name" type="search" placeholder="ค้นหาชื่อยา" aria-label="กรองชื่อยาในฐานข้อมูล">
                                </th>
                                <th>
                                    <select class="column-filter" data-column-filter="flag" aria-label="กรองสถานะ">
                                        <option value="">ทั้งหมด</option>
                                        <?php foreach ($drugFlagLabels as $flag => $label): ?>
                                            <option value="<?= h((string) $flag) ?>"><?= h((string) $label) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </th>
                                <th>
                                    <select class="column-filter" data-column-filter="type" aria-label="กรองประเภท">
                                        <option value="">ทั้งหมด</option>
                                        <?php foreach ($drugTypeCounts as $type => $count): ?>
                                            <?php $typeValue = (string) $type; ?>
                                            <option value="<?= h($typeValue) ?>"><?= h($typeValue === '(blank)' ? 'ไม่ระบุ' : DrugMatcher::typeLabel($typeValue)) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if ($results === []): ?>
                                <tr class="empty-row">
                                    <td colspan="<?= h((string) $tableColumnCount) ?>">
                                        <strong><?= $comparison ? 'ไม่พบรหัสยาที่ตรงกัน' : 'ยังไม่มีผลลัพธ์' ?></strong>
                                        <?php if (!$comparison): ?><span>อัปโหลดไฟล์ drug catalog เพื่อเริ่มเทียบกับตาราง cdrug</span><?php endif; ?>
                                    </td>
                                </tr>
                            <?php endif; ?>
                            <?php foreach ($results as $row): ?>
                                <?php
                                $rowType = normalizeFilterValue((string) $row['drugtype']);
                                $comparisonSearch = [];
                                foreach ($selectedChecks as $checkKey) {
                                    $comparisonSearch[] = $row['comparisons'][$checkKey]['excel'] ?? '';
                                    $comparisonSearch[] = $row['comparisons'][$checkKey]['database'] ?? '';
                                }
                                $searchText = implode(' ', array_merge([
                                    $row['hospdrugcode'],
                                    $row['generic_name'],
                                    $row['trade_name'],
                                    $row['drugname'],
                                ], $comparisonSearch));
                                ?>
                                <tr data-flag="<?= h(normalizeFilterValue((string) $row['drugflag'])) ?>"
                                    data-type="<?= h($rowType) ?>"
                                    data-check-statuses="<?= h(json_encode(array_map(static fn (array $check): string => $check['status_key'], $row['comparisons']), JSON_THROW_ON_ERROR)) ?>"
                                    data-code="<?= h(mb_strtolower((string) $row['hospdrugcode'], 'UTF-8')) ?>"
                                    data-file-name="<?= h(mb_strtolower(trim((string) $row['trade_name'] . ' ' . $row['generic_name'] . ' ' . $row['strength']), 'UTF-8')) ?>"
                                    data-db-name="<?= h(mb_strtolower((string) $row['drugname'], 'UTF-8')) ?>"
                                    data-search="<?= h(mb_strtolower($searchText, 'UTF-8')) ?>">
                                    <td>
                                        <div class="row-check-statuses">
                                            <?php foreach ($selectedChecks as $checkKey): ?>
                                                <?php
                                                $check = DrugMatcher::CHECKS[$checkKey] ?? null;
                                                $comparisonRow = $row['comparisons'][$checkKey] ?? null;
                                                ?>
                                                <?php if ($check && $comparisonRow): ?>
                                                    <span class="check-status-item" data-check-column="<?= h($checkKey) ?>">
                                                        <small><?= h((string) $check['label']) ?></small>
                                                        <span class="status-pill status-<?= h((string) $comparisonRow['status_key']) ?>"><?= h((string) $comparisonRow['status_label']) ?></span>
                                                    </span>
                                                <?php endif; ?>
                                            <?php endforeach; ?>
                                        </div>
                                    </td>
                                    <td><code><?= h((string) $row['hospdrugcode']) ?></code></td>
                                    <?php foreach ($selectedChecks as $checkKey): ?>
                                        <?php $comparisonRow = $row['comparisons'][$checkKey] ?? null; ?>
                                        <?php if ($comparisonRow): ?>
                                            <td data-check-column="<?= h((string) $checkKey) ?>"
                                                data-check-key="<?= h((string) $checkKey) ?>"
                                                data-check-side="excel"
                                                data-column-value="<?= h(mb_strtolower((string) $comparisonRow['excel'], 'UTF-8')) ?>">
                                                <?= tableCode((string) $comparisonRow['excel'], $checkKey === 'ndc24') ?>
                                                <span class="status-pill status-<?= h((string) $comparisonRow['status_key']) ?>"><?= h((string) $comparisonRow['status_label']) ?></span>
                                            </td>
                                            <td data-check-column="<?= h((string) $checkKey) ?>"
                                                data-check-key="<?= h((string) $checkKey) ?>"
                                                data-check-side="database"
                                                data-column-value="<?= h(mb_strtolower((string) $comparisonRow['database'], 'UTF-8')) ?>"><?= tableCode((string) $comparisonRow['database'], $checkKey === 'ndc24') ?></td>
                                        <?php endif; ?>
                                    <?php endforeach; ?>
                                    <td>
                                        <?= tableDrugText((string) $row['trade_name'], trim((string) $row['generic_name'] . ' ' . $row['strength'])) ?>
                                    </td>
                                    <td><?= tableDrugText((string) $row['drugname']) ?></td>
                                    <td><?= h((string) $row['drugflag_label']) ?></td>
                                    <td><?= h((string) $row['drugtype_label']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                            <tr class="empty-row" id="noDisplayChecks" hidden>
                                <td colspan="<?= $tableColumnCount ?>">เลือก TMT, DC24 หรือราคายาอย่างน้อยหนึ่งรายการเพื่อแสดงผล</td>
                            </tr>
                            <tr class="empty-row filter-empty-row" hidden>
                                <td colspan="<?= h((string) $tableColumnCount) ?>">
                                    <strong>ไม่พบรายการตามตัวกรอง</strong>
                                    <span>กดแสดงทั้งหมด หรือปรับหมวดหมู่ที่เลือกอีกครั้ง</span>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                </section>
                <?php endif; ?>
            </section>
            <?php endif; ?>
        </main>

        <div class="settings-modal" id="settingsModal" hidden>
            <div class="modal-backdrop" data-close-settings></div>
            <section class="modal-card" role="dialog" aria-modal="true" aria-labelledby="settingsTitle">
                <div class="modal-header">
                    <svg class="ui-icon" aria-hidden="true"><use href="#icon-db"/></svg>
                    <div>
                        <h2 id="settingsTitle">ตั้งค่าฐานข้อมูล</h2>
                        <p>การเชื่อมต่อ JHCIS</p>
                    </div>
                    <button class="icon-button" type="button" data-close-settings title="ปิด" aria-label="ปิด">×</button>
                </div>
                <form class="settings-grid" method="post">
                    <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
                    <input type="hidden" name="action" value="save_config">
                    <label>
                        <span>Host</span>
                        <input name="host" value="<?= h((string) $config['host']) ?>" autocomplete="off">
                    </label>
                    <label>
                        <span>Port</span>
                        <input name="port" type="number" min="1" max="65535" value="<?= h((string) $config['port']) ?>">
                    </label>
                    <label>
                        <span>Database</span>
                        <input name="database" value="<?= h((string) $config['database']) ?>" autocomplete="off">
                    </label>
                    <label>
                        <span>PCUCODE ที่คาดไว้</span>
                        <input name="expected_pcucode" type="text" inputmode="numeric" pattern="[0-9]{5}" maxlength="5"
                            value="<?= h((string) $config['expected_pcucode']) ?>" autocomplete="off">
                    </label>
                    <label>
                        <span>Username</span>
                        <input name="username" value="<?= h((string) $config['username']) ?>" autocomplete="off">
                    </label>
                    <label>
                        <span>Password (เว้นว่างเพื่อใช้ค่าเดิม)</span>
                        <input name="password" type="password" autocomplete="new-password">
                    </label>
                    <div class="button-row">
                        <button class="primary-button" type="submit">บันทึก</button>
                        <button class="ghost-button" name="action" value="test_connection" type="submit">ทดสอบการเชื่อมต่อ</button>
                    </div>
                </form>
            </section>
        </div>
    </div>
    <div id="cellDetailPopup" class="cell-popup" popover="manual" role="dialog" aria-label="รายละเอียดข้อมูล" hidden>
        <div class="cell-popup-actions">
            <button type="button" class="ghost-button small-button" id="cellDetailCopy"><svg class="ui-icon" aria-hidden="true" viewBox="0 0 24 24"><rect x="8" y="8" width="12" height="12" rx="2"/><path d="M16 5V4H4v12h1"/></svg>คัดลอก</button>
            <button type="button" class="ghost-button small-button" id="cellDetailClose" aria-label="ปิดรายละเอียด">×</button>
        </div>
        <div class="cell-popup-value" id="cellDetailValue"></div>
        <span class="cell-popup-status" id="cellDetailStatus" role="status"></span>
    </div>
    <script src="assets/app.js?v=<?= h($assetVersion) ?>"></script>
</body>
</html>
