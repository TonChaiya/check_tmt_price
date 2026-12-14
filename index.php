<?php

declare(strict_types=1);

session_start();

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

require_once __DIR__ . '/src/Config.php';
require_once __DIR__ . '/src/Database.php';
require_once __DIR__ . '/src/ExcelReader.php';
require_once __DIR__ . '/src/DrugMatcher.php';

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(16));
}

function h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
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
    return hash_hmac('sha256', $drugCode, (string) $_SESSION['csrf_token']);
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

function selectedUpdateCodesFromPost(): array
{
    $updateCodes = $_POST['update_codes'] ?? [];
    $updateTokens = $_POST['update_tokens'] ?? [];
    $safeUpdateCodes = [];

    if (!is_array($updateCodes) || !is_array($updateTokens)) {
        return [];
    }

    foreach ($updateCodes as $code) {
        $code = (string) $code;
        $token = (string) ($updateTokens[$code] ?? '');
        if (hash_equals(updateRowToken($code), $token)) {
            $safeUpdateCodes[] = $code;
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

function refreshComparisonFromUploadedFile(PDO $pdo): bool
{
    $path = (string) ($_SESSION['uploaded_path'] ?? '');
    if ($path === '' || !is_file($path)) {
        return false;
    }

    $currentComparison = $_SESSION['comparison'] ?? [];
    $selectedChecks = $currentComparison['summary']['selected_checks'] ?? ['tmt'];
    $_SESSION['comparison'] = DrugMatcher::compare(
        $pdo,
        $path,
        is_array($selectedChecks) ? $selectedChecks : ['tmt']
    );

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

    $extension = strtolower(pathinfo((string) $file['name'], PATHINFO_EXTENSION));
    if ($extension !== 'xlsx') {
        throw new RuntimeException('รองรับเฉพาะไฟล์ .xlsx เท่านั้น');
    }

    $uploadDir = __DIR__ . '/storage/uploads';
    if (!is_dir($uploadDir)) {
        mkdir($uploadDir, 0775, true);
    }

    $target = $uploadDir . '/' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.xlsx';
    if (!move_uploaded_file((string) $file['tmp_name'], $target)) {
        throw new RuntimeException('ไม่สามารถบันทึกไฟล์อัปโหลดได้');
    }

    return $target;
}

$config = Config::load();

try {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        ensureCsrf();
        $action = (string) ($_POST['action'] ?? '');

        if ($action === 'save_config') {
            Config::save($_POST);
            notice('success', 'บันทึกการตั้งค่าฐานข้อมูลแล้ว');
            header('Location: ./');
            exit;
        }

        if ($action === 'test_connection') {
            Database::connect(Config::load());
            notice('success', 'เชื่อมต่อฐานข้อมูลสำเร็จ');
            header('Location: ./');
            exit;
        }

        if ($action === 'upload') {
            $path = uploadedExcelPath($_FILES['drug_catalog'] ?? []);
            $selectedChecks = $_POST['checks'] ?? ['tmt'];
            $comparison = DrugMatcher::compare(Database::connect($config), $path, is_array($selectedChecks) ? $selectedChecks : ['tmt']);
            $_SESSION['comparison'] = $comparison;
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
            $safeUpdateCodes = selectedUpdateCodesFromPost();
            $pdo = Database::connect($config);
            $report = DrugMatcher::updateSelected(
                $pdo,
                $_SESSION['comparison'],
                $safeUpdateCodes,
                is_array($updateFields) ? $updateFields : []
            );
            $_SESSION['update_report'] = $report;
            try {
                $refreshed = refreshComparisonFromUploadedFile($pdo);
                $refreshMessage = $refreshed
                    ? ' และรีเฟรชผลตรวจล่าสุดแล้ว'
                    : ' แต่ไม่พบไฟล์ต้นฉบับสำหรับรีเฟรชผลตรวจ กรุณาตรวจสอบไฟล์อีกครั้ง';
            } catch (Throwable $refreshException) {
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

            exportUpdateRowsExcel($_SESSION['comparison'], selectedUpdateCodesFromPost());
        }

        if ($action === 'clear') {
            unset($_SESSION['comparison'], $_SESSION['uploaded_file'], $_SESSION['uploaded_path'], $_SESSION['update_report']);
            notice('success', 'ล้างผลลัพธ์บนหน้าจอแล้ว');
            header('Location: ./');
            exit;
        }
    }
} catch (Throwable $exception) {
    notice('error', $exception->getMessage());
    $failedAction = (string) ($_POST['action'] ?? '');
    $redirect = in_array($failedAction, ['update_cdrug', 'export_update_excel'], true) ? '?page=update' : './';
    header('Location: ' . $redirect);
    exit;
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
$selectedChecks = $summary['selected_checks'] ?? ['tmt'];
$selectedChecks = array_values(array_filter($selectedChecks, static fn ($check): bool => isset(DrugMatcher::CHECKS[(string) $check])));
if ($selectedChecks === []) {
    $selectedChecks = ['tmt'];
}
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
$activePage = in_array($activePage, ['coverage', 'update'], true) ? $activePage : 'results';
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
<body>
    <div class="app-shell">
        <header class="topbar">
            <div>
                <p class="system-name">JHCISDB TMT CHECKER</p>
                <h1>ตรวจสอบรหัส TMT จาก Drug Catalog ที่ผ่านการตรวจแล้วกับฐานข้อมูล JHCIS</h1>
            </div>
            <div class="topbar-actions">
                <a class="nav-button <?= $activePage === 'results' ? 'is-active' : '' ?>" href="./">ผลตรวจหลัก</a>
                <a class="nav-button <?= $activePage === 'coverage' ? 'is-active' : '' ?>" href="?page=coverage">ความครอบคลุมรหัสยา</a>
                <a class="nav-button <?= $activePage === 'update' ? 'is-active' : '' ?>" href="?page=update">อัปเดต JHCIS</a>
                <button class="nav-button" type="button" data-open-settings>ตั้งค่าฐานข้อมูล</button>
                <form method="post">
                    <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
                    <input type="hidden" name="action" value="clear">
                    <button class="icon-button" type="submit" title="ล้างผลลัพธ์" aria-label="ล้างผลลัพธ์">
                        <span aria-hidden="true">↻</span>
                    </button>
                </form>
            </div>
        </header>

        <?php if ($notice): ?>
            <div class="notice notice-<?= h((string) $notice['type']) ?>"><?= h((string) $notice['message']) ?></div>
        <?php endif; ?>

        <main class="layout">
            <section class="control-panel" aria-label="นำเข้าไฟล์">
                <div class="panel-block">
                    <div class="section-heading">
                        <h2>นำเข้าไฟล์</h2>
                        <p>เลือกไฟล์ APPROVED_05957 หรือ drug catalog ที่ผ่านการตรวจแล้ว</p>
                    </div>
                    <form class="upload-box" method="post" enctype="multipart/form-data">
                        <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
                        <input type="hidden" name="action" value="upload">
                        <label class="file-drop">
                            <span class="file-icon" aria-hidden="true">⇧</span>
                            <span>
                                <strong>เลือกไฟล์ .xlsx</strong>
                                <small id="fileName"><?= $uploadedFile !== '' ? h($uploadedFile) : 'ยังไม่ได้เลือกไฟล์' ?></small>
                            </span>
                            <input id="drugCatalog" name="drug_catalog" type="file" accept=".xlsx" required>
                        </label>
                        <div class="compare-options" aria-label="เลือกรายการตรวจสอบ">
                            <strong>เลือกข้อมูลที่ต้องการตรวจ</strong>
                            <?php foreach (DrugMatcher::CHECKS as $checkKey => $check): ?>
                                <label class="check-chip">
                                    <input type="checkbox" name="checks[]" value="<?= h((string) $checkKey) ?>" <?= in_array($checkKey, $selectedChecks, true) ? 'checked' : '' ?>>
                                    <span><?= h((string) $check['label']) ?></span>
                                </label>
                            <?php endforeach; ?>
                        </div>
                        <button class="primary-button" type="submit">ตรวจสอบข้อมูล</button>
                    </form>
                </div>
            </section>

            <section class="workspace" aria-label="ผลการตรวจสอบ">
                <div class="summary-grid">
                    <article class="metric">
                        <span>รายการในไฟล์</span>
                        <strong><?= number_format((int) $summary['excel_count']) ?></strong>
                    </article>
                    <article class="metric">
                        <span>พบใน cdrug</span>
                        <strong><?= number_format((int) $summary['matched_code_count']) ?></strong>
                    </article>
                    <article class="metric metric-warn">
                        <span>Excel มี แต่ JHCIS ไม่มี</span>
                        <strong><?= number_format((int) $summary['excel_missing_jhcis_count']) ?></strong>
                    </article>
                    <article class="metric metric-muted">
                        <span>JHCIS มี แต่ Excel ไม่มี</span>
                        <strong><?= number_format((int) $summary['jhcis_missing_excel_count']) ?></strong>
                    </article>
                    <article class="metric metric-good">
                        <span>ตรงกันทั้งหมด</span>
                        <strong><?= number_format((int) ($overallSummary['same'] ?? 0)) ?></strong>
                    </article>
                    <article class="metric metric-warn">
                        <span>มีรายการไม่ตรง</span>
                        <strong><?= number_format((int) ($overallSummary['different'] ?? 0)) ?></strong>
                    </article>
                    <article class="metric metric-muted">
                        <span>ไม่มีข้อมูลครบ</span>
                        <strong><?= number_format((int) ($overallSummary['missing_excel'] ?? 0) + (int) ($overallSummary['missing_db'] ?? 0)) ?></strong>
                    </article>
                </div>

                <?php if ($activePage === 'results'): ?>
                <section class="check-summary-panel" aria-label="สรุปตามรายการตรวจ">
                    <div class="summary-panel-header">
                        <strong>สรุปผลตามรายการตรวจ</strong>
                        <span>เทียบเฉพาะรายการที่พบรหัสยาใน cdrug</span>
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
                                            <td data-sort-value="<?= h((string) $row['trade_name']) ?>"><?= h((string) $row['trade_name']) ?></td>
                                            <td data-sort-value="<?= h(trim((string) $row['generic_name'] . ' ' . $row['strength'])) ?>"><?= h(trim((string) $row['generic_name'] . ' ' . $row['strength'])) ?></td>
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
                                        <th><button class="sort-button" type="button">รหัสยา 24 หลัก</button></th>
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
                                            <td data-sort-value="<?= h((string) $row['drugname']) ?>"><?= h((string) $row['drugname']) ?></td>
                                            <td data-sort-value="<?= h((string) $row['drugflag_label']) ?>"><?= h((string) $row['drugflag_label']) ?></td>
                                            <td data-sort-value="<?= h((string) $row['drugtype_label']) ?>"><?= h((string) $row['drugtype_label']) ?></td>
                                            <td data-sort-value="<?= h((string) $row['tmtcode']) ?>"><code><?= h((string) $row['tmtcode']) ?></code></td>
                                            <td data-sort-value="<?= h((string) $row['drugcode24']) ?>"><code><?= h((string) $row['drugcode24']) ?></code></td>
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
                                <input class="update-confirm-input" name="confirm_text" type="text" placeholder="พิมพ์ UPDATE เพื่อยืนยัน">
                                <button class="secondary-button" type="submit" name="action" value="export_update_excel" formnovalidate>Export Excel</button>
                                <button class="primary-button danger-button" type="submit">อัปเดต JHCIS</button>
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
                                        <th>24 หลัก Excel / JHCIS</th>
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
                                                <strong><?= h((string) $row['drugname']) ?></strong>
                                                <span><?= h((string) $row['trade_name']) ?></span>
                                                <?php if ($isDuplicateCatalogCode): ?>
                                                    <span class="status-pill status-different">Excel ซ้ำ <?= number_format($duplicateCatalogCount) ?> แถว</span>
                                                <?php endif; ?>
                                            </td>
                                            <td><?= h((string) $row['drugflag_label']) ?></td>
                                            <td><?= h((string) $row['drugtype_label']) ?></td>
                                            <?php foreach (['tmt', 'ndc24', 'price'] as $fieldKey): ?>
                                                <?php $comparisonRow = $row['comparisons'][$fieldKey] ?? ['excel' => '', 'database' => '', 'status_key' => 'missing_excel', 'status_label' => 'ไม่ได้ตรวจ']; ?>
                                                <td>
                                                    <span>Drug Catalogue: <code><?= h((string) $comparisonRow['excel']) ?></code></span>
                                                    <span>JHCIS: <code><?= h((string) $comparisonRow['database']) ?></code></span>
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
                    <?php foreach ($statusFilters as $statusKey => $status): ?>
                        <label class="category-chip category-<?= h($statusKey) ?>">
                            <input class="filter-check" type="checkbox" data-filter="status" value="<?= h($statusKey) ?>">
                            <span><?= h($status['label']) ?></span>
                            <strong><?= number_format($status['count']) ?></strong>
                        </label>
                    <?php endforeach; ?>
                </div>

                <div class="table-tools">
                    <div class="filter-actions">
                        <strong>ตัวกรองรายการ</strong>
                        <button class="ghost-button small-button" type="button" id="clearFilters">แสดงทั้งหมด</button>
                    </div>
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

                <div class="result-meta">
                    <div>
                        <span id="visibleCount"><?= number_format(count($results)) ?></span>
                        <span>รายการที่แสดงจากทั้งหมด <?= number_format(count($results)) ?> รายการ</span>
                    </div>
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
                                        <strong>ยังไม่มีผลลัพธ์</strong>
                                        <span>อัปโหลดไฟล์ drug catalog เพื่อเริ่มเทียบกับตาราง cdrug</span>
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
                                    data-status="<?= h((string) $row['match_key']) ?>"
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
                                                    <span class="check-status-item">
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
                                                <code><?= h((string) $comparisonRow['excel']) ?></code>
                                                <span class="status-pill status-<?= h((string) $comparisonRow['status_key']) ?>"><?= h((string) $comparisonRow['status_label']) ?></span>
                                            </td>
                                            <td data-check-column="<?= h((string) $checkKey) ?>"
                                                data-check-key="<?= h((string) $checkKey) ?>"
                                                data-check-side="database"
                                                data-column-value="<?= h(mb_strtolower((string) $comparisonRow['database'], 'UTF-8')) ?>"><code><?= h((string) $comparisonRow['database']) ?></code></td>
                                        <?php endif; ?>
                                    <?php endforeach; ?>
                                    <td>
                                        <strong><?= h((string) $row['trade_name']) ?></strong>
                                        <span><?= h(trim((string) $row['generic_name'] . ' ' . $row['strength'])) ?></span>
                                    </td>
                                    <td><?= h((string) $row['drugname']) ?></td>
                                    <td><?= h((string) $row['drugflag_label']) ?></td>
                                    <td><?= h((string) $row['drugtype_label']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                            <tr class="empty-row filter-empty-row" hidden>
                                <td colspan="<?= h((string) $tableColumnCount) ?>">
                                    <strong>ไม่พบรายการตามตัวกรอง</strong>
                                    <span>กดแสดงทั้งหมด หรือปรับหมวดหมู่ที่เลือกอีกครั้ง</span>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <?php endif; ?>
            </section>
        </main>

        <div class="settings-modal" id="settingsModal" hidden>
            <div class="modal-backdrop" data-close-settings></div>
            <section class="modal-card" role="dialog" aria-modal="true" aria-labelledby="settingsTitle">
                <div class="modal-header">
                    <div>
                        <h2 id="settingsTitle">ตั้งค่าฐานข้อมูล</h2>
                        <p>แก้ไขค่าการเชื่อมต่อ jhcisdb ได้จาก popup นี้</p>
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
                        <span>Database</span>
                        <input name="database" value="<?= h((string) $config['database']) ?>" autocomplete="off">
                    </label>
                    <label>
                        <span>User</span>
                        <input name="username" value="<?= h((string) $config['username']) ?>" autocomplete="off">
                    </label>
                    <label>
                        <span>Password</span>
                        <input name="password" type="password" value="<?= h((string) $config['password']) ?>">
                    </label>
                    <label>
                        <span>Port</span>
                        <input name="port" type="number" min="1" max="65535" value="<?= h((string) $config['port']) ?>">
                    </label>
                    <div class="button-row">
                        <button class="secondary-button" type="submit">บันทึก</button>
                        <button class="ghost-button" name="action" value="test_connection" type="submit">ทดสอบ</button>
                    </div>
                </form>
            </section>
        </div>
    </div>
    <script src="assets/app.js?v=<?= h($assetVersion) ?>"></script>
</body>
</html>
