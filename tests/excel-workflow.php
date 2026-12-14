<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../src/ExcelReader.php';
require __DIR__ . '/../src/DrugMatcher.php';
require __DIR__ . '/../src/DataScope.php';
require __DIR__ . '/../src/Compatibility.php';

use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xls;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$db = new PDO('sqlite::memory:');
check(Compatibility::inspect($db)['issues'] !== [], 'unsupported metadata must block writes');
check(DataScope::matchesFacility('05957', '05957') && !DataScope::matchesFacility('5957', '05957')
    && !DataScope::matchesFacility('00000', '05957') && !DataScope::matchesFacility('', '05957'), 'facility PCUCODE exact match');
$db->exec('CREATE TABLE cdrug (drugcode TEXT PRIMARY KEY, drugname TEXT, drugflag TEXT, drugtype TEXT, tmtcode TEXT, drugcode24 TEXT, sell TEXT)');
$db->exec("INSERT INTO cdrug VALUES ('0001','Test','1','06','00007','001234567890123456789012','1.2300'), ('0002','Other','2','02','7','','2'), ('0004','Coverage','1','01','8','','3')");
$before = $db->query('SELECT * FROM cdrug')->fetchAll();
$book = new Spreadsheet();
$sheet = $book->getActiveSheet();
$headers = ['HOSPDRUGCODE', 'TMTID', 'NDC24', 'UNITPRICE'];
$sheet->fromArray($headers);
$dc24 = '001234567890123456789012';
foreach (['A2' => '0001', 'B2' => '00007', 'C2' => $dc24, 'A3' => '0002', 'B3' => '0007', 'A4' => '0003'] as $cell => $value) {
    $sheet->setCellValueExplicit($cell, $value, DataType::TYPE_STRING);
}
$sheet->setCellValue('D2', 1.23);
$files = [];
try {
    $first = null;
    foreach (['xls' => Xls::class, 'xlsx' => Xlsx::class] as $extension => $writer) {
        $file = sys_get_temp_dir() . '/tmt-test-' . bin2hex(random_bytes(8)) . '.' . $extension;
        $files[] = $file;
        (new $writer($book))->save($file);
        $comparison = DrugMatcher::compare($db, $file, array_keys(DrugMatcher::CHECKS));
        $row = $comparison['results'][0];
        check($row['drugcode'] === '0001' && $row['comparisons']['tmt']['excel'] === '00007'
            && $row['comparisons']['ndc24']['excel'] === $dc24, "$extension: code integrity");
        check($row['comparisons']['price']['status_key'] === 'same', "$extension: price precision");
        check($comparison['summary']['overall'] === ['same' => 1, 'different' => 1, 'missing_excel' => 0, 'missing_db' => 0],
            "$extension: combined counts");
        check($comparison['results'][1]['comparisons']['ndc24']['status_key'] === 'missing_excel', "$extension: missing-value precedence");
        check($comparison['summary']['jhcis_missing_excel_count'] === 1
            && $comparison['summary']['excel_missing_jhcis_count'] === 1, "$extension: coverage");
        check($first === null || $first === $comparison, 'XLS/XLSX parity');
        $first = $comparison;

        $sheet->setCellValueExplicit('C2', 123456789012345678901234.0, DataType::TYPE_NUMERIC);
        (new $writer($book))->save($file);
        try {
            ExcelReader::rowsByHeaders($file, $headers);
            throw new LogicException("$extension: unsafe numeric DC24 accepted");
        } catch (RuntimeException $error) {
            check(str_contains($error->getMessage(), 'C2'), "$extension: offending cell reported");
        }
        $sheet->setCellValueExplicit('C2', $dc24, DataType::TYPE_STRING);
        file_put_contents($file, 'invalid workbook');
        try {
            ExcelReader::rowsByHeaders($file, $headers);
            throw new LogicException("$extension: corrupt file accepted");
        } catch (RuntimeException $error) {
            check(str_contains($error->getMessage(), 'Excel'), "$extension: corrupt file reported");
        }
        echo "PASS $extension import, code integrity, comparisons, coverage and invalid files\n";
    }
    check($db->query('SELECT * FROM cdrug')->fetchAll() === $before, 'comparison changed the fixture database');
    echo "PASS comparison leaves fixture database unchanged\n";
    $default = DataScope::defaults();
    (new Xls($book))->save($files[0]);
    $scoped = DrugMatcher::compare($db, $files[0], array_keys(DrugMatcher::CHECKS), $default);
    check($scoped['summary']['db_scoped'] === 2 && $scoped['summary']['db_excluded'] === 1
        && $scoped['summary']['excel_missing_jhcis_count'] === 1 && count($scoped['excluded_excel']) === 1, 'scope coverage');
    $all = ['categories' => null, 'status' => 'all', 'rules' => []];
    $unrestricted = DrugMatcher::compare($db, $files[0], array_keys(DrugMatcher::CHECKS), $all);
    check($unrestricted['results'] === $first['results'] && $unrestricted['jhcis_missing_excel'] === $first['jhcis_missing_excel'], 'unrestricted parity');
    $catalog = DataScope::catalog($db);
    $inactive = array_replace($all, ['status' => 'inactive']);
    check(array_column(array_filter($catalog, fn ($row) => DataScope::includes($inactive, $row)), 'drugcode') === ['0002'], 'inactive status');
    $input = ['categories' => ['06'], 'status' => 'all', 'rules' => ['06' => ['mode' => 'include', 'include' => [], 'exclude' => ['0001']]]];
    $empty = DataScope::fromInput($input, $catalog, $default);
    check(!DataScope::includes($empty, $catalog[0]), 'empty include must exclude every record');
    $input['rules']['06']['include'] = ['0001'];
    $include = DataScope::fromInput($input, $catalog, $default);
    check(DataScope::includes($include, $catalog[0]), 'allowlist must match exact code');
    $input['rules']['06']['mode'] = 'exclude';
    check(!DataScope::includes(DataScope::fromInput($input, $catalog, $include), $catalog[0]), 'exclusion must be independent');
    $scopeDir = sys_get_temp_dir() . '/tmt-scope-test-' . bin2hex(random_bytes(8));
    $oldScopeDir = getenv('TMT_SCOPE_DIR');
    putenv('TMT_SCOPE_DIR=' . $scopeDir);
    try {
        DataScope::save('facility-one', $include);
        check(DataScope::load('facility-one') === $include && DataScope::load('facility-two') === $default, 'persistence and facility isolation');
    } finally {
        unlink($scopeDir . '/facility-one.json');
        rmdir($scopeDir);
        putenv($oldScopeDir === false ? 'TMT_SCOPE_DIR' : 'TMT_SCOPE_DIR=' . $oldScopeDir);
    }
    try {
        DrugMatcher::updateSelected($db, $scoped, ['0002'], ['tmt'], $default);
        throw new LogicException('out-of-scope update accepted');
    } catch (RuntimeException $error) {
        check(str_contains($error->getMessage(), 'ขอบเขต'), 'scope enforcement');
    }
    $report = DrugMatcher::updateSelected($db, $unrestricted, ['0002'], ['tmt', 'drugflag'], $all);
    $updated = $db->query("SELECT tmtcode, drugflag, drugtype, sell FROM cdrug WHERE drugcode = '0002'")->fetch(PDO::FETCH_ASSOC);
    check($report['updated_rows'] === 1 && $report['updated_fields'] === 1, 'expected one supported field update');
    check($updated === ['tmtcode' => '0007', 'drugflag' => '2', 'drugtype' => '02', 'sell' => '2'],
        'update touched other fields or changed TMT representation');
    $report = DrugMatcher::updateSelected($db, $first, ['0002'], ['tmt']);
    check($report['updated_rows'] === 0 && $report['skipped_stale'] === 1, 'stale update should be skipped');
    try {
        DrugMatcher::updateSelected($db, $unrestricted, ['0002'], ['tmt'], $all);
        throw new LogicException('stale snapshot accepted');
    } catch (RuntimeException $error) {
        check(str_contains($error->getMessage(), 'cdrug'), 'stale snapshot enforcement');
    }
    echo "PASS fixture update allowlist and stale-value check\n";
    $sheet->setCellValueExplicit('B2', '00008', DataType::TYPE_STRING);
    $sheet->setCellValueExplicit('A5', '0004', DataType::TYPE_STRING);
    $sheet->setCellValueExplicit('B5', '00009', DataType::TYPE_STRING);
    (new Xls($book))->save($files[0]);
    // SQLite fixtures simulate a statement error, independent commits and rollback.
    $db->exec("CREATE TRIGGER fixture_failure BEFORE UPDATE ON cdrug WHEN OLD.drugcode = '0002' AND NEW.sell = '4' BEGIN SELECT RAISE(ABORT, 'fixture failure'); END");
    $sheet->setCellValue('D3', 4);
    (new Xls($book))->save($files[0]);
    foreach (['MyISAM', 'InnoDB'] as $engine) {
        $db->exec("UPDATE cdrug SET tmtcode = '00007' WHERE drugcode = '0001'");
        $fixture = DrugMatcher::compare($db, $files[0], array_keys(DrugMatcher::CHECKS), $all);
        $partial = DrugMatcher::updateSelected($db, $fixture, ['0001', '0002', '0004'], ['tmt', 'price'], $all, $engine);
        $commit = $engine === 'MyISAM';
        check($partial['error'] && $partial['failed_rows'] === 1 && $partial['unprocessed_rows'] === 1
            && $partial['updated_rows'] === (int) $commit && $partial['rolled_back_rows'] === (int) !$commit,
            "$engine simulated outcome counters");
        check($db->query("SELECT tmtcode FROM cdrug WHERE drugcode = '0001'")->fetchColumn() === ($commit ? '00008' : '00007'),
            "$engine simulated recovery");
    }
    echo "PASS simulated MyISAM partial commit and InnoDB rollback outcomes\n";
} finally {
    foreach ($files as $file) {
        if (is_file($file)) {
            unlink($file);
        }
    }
}
