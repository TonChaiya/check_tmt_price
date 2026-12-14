<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/ExcelReader.php';

$file = __DIR__ . '/../excel/cdrug.xlsx';
$sheet = ExcelReader::readFirstSheet($file);
$headers = $sheet[0] ?? [];
$headerToColumn = [];

foreach ($headers as $column => $header) {
    $headerToColumn[(string) $header] = $column;
}

$columns = [
    'drugcode' => $headerToColumn['drugcode'] ?? 'A',
    'drugname' => $headerToColumn['drugname'] ?? 'E',
    'drugtype' => $headerToColumn['drugtype'] ?? 'N',
    'drugflag' => $headerToColumn['drugflag'] ?? 'AC',
    'tmtcode' => $headerToColumn['tmtcode'] ?? 'AQ',
];

$typeStats = [];
$typeFlagStats = [];
$typeTmtStats = [];
$flagStats = [];
$drugCodeStats = [];
$tmtStats = ['has_tmt' => 0, 'missing_tmt' => 0];
$examples = [];

for ($i = 1; $i < count($sheet); $i++) {
    $row = $sheet[$i];
    $type = normalizeType((string) ($row[$columns['drugtype']] ?? ''));
    $flag = normalizeBlank((string) ($row[$columns['drugflag']] ?? ''));
    $tmt = trim((string) ($row[$columns['tmtcode']] ?? ''));

    $typeStats[$type] = ($typeStats[$type] ?? 0) + 1;
    $flagStats[$flag] = ($flagStats[$flag] ?? 0) + 1;
    $typeFlagStats[$type][$flag] = ($typeFlagStats[$type][$flag] ?? 0) + 1;
    $drugCode = trim((string) ($row[$columns['drugcode']] ?? ''));
    $drugCodeKey = $drugCode === '' ? '(blank)' : $drugCode;
    $drugCodeStats[$drugCodeKey] = ($drugCodeStats[$drugCodeKey] ?? 0) + 1;

    if ($tmt === '') {
        $tmtStats['missing_tmt']++;
        $typeTmtStats[$type]['missing_tmt'] = ($typeTmtStats[$type]['missing_tmt'] ?? 0) + 1;
    } else {
        $tmtStats['has_tmt']++;
        $typeTmtStats[$type]['has_tmt'] = ($typeTmtStats[$type]['has_tmt'] ?? 0) + 1;
    }

    if (!isset($examples[$type])) {
        $examples[$type] = [];
    }

    if (count($examples[$type]) < 3) {
        $examples[$type][] = [
            'row' => $i + 1,
            'drugcode' => (string) ($row[$columns['drugcode']] ?? ''),
            'drugname' => (string) ($row[$columns['drugname']] ?? ''),
            'drugflag' => $flag,
            'tmtcode' => $tmt,
        ];
    }
}

ksort($typeStats, SORT_NATURAL);
ksort($flagStats, SORT_NATURAL);
ksort($typeFlagStats, SORT_NATURAL);
ksort($typeTmtStats, SORT_NATURAL);
$duplicateDrugCodes = array_filter($drugCodeStats, static fn (int $count): bool => $count > 1);
arsort($duplicateDrugCodes, SORT_NUMERIC);

echo "FILE: {$file}\n";
echo "TOTAL_ROWS_WITH_HEADER: " . count($sheet) . "\n";
echo "DATA_ROWS: " . max(0, count($sheet) - 1) . "\n\n";

echo "HEADERS:\n";
foreach ($headers as $column => $header) {
    echo "{$column}: {$header}\n";
}

echo "\nKEY_COLUMNS:\n";
foreach ($columns as $name => $column) {
    echo "{$name}: {$column}\n";
}

echo "\nDRUGTYPE_COUNTS:\n";
foreach ($typeStats as $type => $count) {
    echo "{$type}: {$count}\n";
}

echo "\nDRUGFLAG_COUNTS:\n";
foreach ($flagStats as $flag => $count) {
    echo "{$flag}: {$count}\n";
}

echo "\nTMT_COUNTS:\n";
foreach ($tmtStats as $key => $count) {
    echo "{$key}: {$count}\n";
}

echo "\nTMT_BY_DRUGTYPE:\n";
foreach ($typeTmtStats as $type => $counts) {
    $has = $counts['has_tmt'] ?? 0;
    $missing = $counts['missing_tmt'] ?? 0;
    echo "{$type}: has_tmt={$has}, missing_tmt={$missing}\n";
}

echo "\nDUPLICATE_DRUGCODE_SUMMARY:\n";
echo "duplicate_codes: " . count($duplicateDrugCodes) . "\n";
echo "duplicate_rows_extra: " . array_sum(array_map(static fn (int $count): int => $count - 1, $duplicateDrugCodes)) . "\n";
echo "top_duplicate_codes:\n";
$shown = 0;
foreach ($duplicateDrugCodes as $drugCode => $count) {
    echo "- {$drugCode}: {$count}\n";
    $shown++;
    if ($shown >= 10) {
        break;
    }
}

echo "\nDRUGTYPE_BY_FLAG:\n";
foreach ($typeFlagStats as $type => $flags) {
    ksort($flags, SORT_NATURAL);
    $parts = [];
    foreach ($flags as $flag => $count) {
        $parts[] = "{$flag}={$count}";
    }
    echo "{$type}: " . implode(', ', $parts) . "\n";
}

echo "\nEXAMPLES_BY_TYPE:\n";
foreach ($examples as $type => $items) {
    echo "TYPE {$type}\n";
    foreach ($items as $item) {
        echo "- row {$item['row']} | {$item['drugcode']} | flag {$item['drugflag']} | tmt {$item['tmtcode']} | {$item['drugname']}\n";
    }
}

function normalizeType(string $value): string
{
    $value = trim($value);
    if ($value === '') {
        return '(blank)';
    }

    $value = ltrim($value, '0');
    return $value === '' ? '0' : $value;
}

function normalizeBlank(string $value): string
{
    $value = trim($value);
    return $value === '' ? '(blank)' : $value;
}
