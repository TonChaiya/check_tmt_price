<?php

declare(strict_types=1);

final class DrugMatcher
{
    public const CHECKS = [
        'tmt' => [
            'label' => 'TMT',
            'excel_header' => 'TMTID',
            'db_column' => 'tmtcode',
            'excel_label' => 'TMTID จากไฟล์',
            'db_label' => 'tmtcode ใน cdrug',
        ],
        'ndc24' => [
            'label' => 'รหัสยา 24 หลัก',
            'excel_header' => 'NDC24',
            'db_column' => 'drugcode24',
            'excel_label' => 'NDC24 จากไฟล์',
            'db_label' => 'drugcode24 ใน cdrug',
        ],
        'price' => [
            'label' => 'ราคายา',
            'excel_header' => 'UNITPRICE',
            'db_column' => 'sell',
            'excel_label' => 'UNITPRICE จากไฟล์',
            'db_label' => 'sell ใน cdrug',
        ],
    ];

    public const DRUG_FLAGS = [
        '1' => 'มีใช้',
        '2' => 'ปิดใช้',
    ];

    public const DRUG_TYPES = [
        '1' => 'ยาแผนปัจจุบัน',
        '2' => 'หัตถการ',
        '3' => 'วัสดุการแพทย์',
        '4' => 'ยาคุมกำเนิด',
        '5' => 'วัคซีน',
        '6' => 'ค่าบริการ',
        '7' => 'ค่าตรวจแลป',
        '10' => 'ยาสมุนไพร',
        '11' => 'เวชภัณฑ์ที่มิใช่ยา',
        '91' => 'อื่นๆ',
    ];

    public static function typeLabel(string $type): string
    {
        $normalized = ltrim($type, '0');
        $normalized = $normalized === '' ? '0' : $normalized;

        if (!isset(self::DRUG_TYPES[$normalized])) {
            return $normalized === '(blank)' ? 'ไม่ระบุประเภท' : 'ประเภท ' . $normalized;
        }

        $code = in_array($normalized, ['10', '11', '91'], true)
            ? $normalized
            : str_pad($normalized, 2, '0', STR_PAD_LEFT);

        return $code . ' = ' . self::DRUG_TYPES[$normalized];
    }

    public static function compare(PDO $pdo, string $excelFile, array $checks = ['tmt']): array
    {
        $checks = self::normalizeChecks($checks);
        $requiredHeaders = ['HOSPDRUGCODE'];
        foreach ($checks as $check) {
            $requiredHeaders[] = self::CHECKS[$check]['excel_header'];
        }

        $sheet = ExcelReader::rowsByHeaders($excelFile, array_values(array_unique($requiredHeaders)));
        $columns = $sheet['columns'];
        $catalogRows = [];
        $drugCodes = [];

        foreach ($sheet['rows'] as $rowNumber => $row) {
            $drugCode = self::cleanCode($row[$columns['HOSPDRUGCODE']] ?? '');
            if ($drugCode === '') {
                continue;
            }

            $catalogRows[] = [
                'excel_row' => $rowNumber + 2,
                'hospdrugcode' => $drugCode,
                'values' => self::excelValues($row, $columns, $checks),
                'generic_name' => $row['E'] ?? '',
                'trade_name' => $row['F'] ?? '',
                'dosage_form' => $row['H'] ?? '',
                'strength' => $row['I'] ?? '',
            ];
            $drugCodes[$drugCode] = $drugCode;
        }

        if ($catalogRows === []) {
            throw new RuntimeException('ไม่พบรหัส HOSPDRUGCODE ในไฟล์ Excel');
        }

        $allDatabaseRows = self::fetchAllCdrugRows($pdo);
        $databaseMap = [];
        foreach ($allDatabaseRows as $dbRow) {
            $databaseMap[self::cleanCode((string) $dbRow['drugcode'])] = $dbRow;
        }
        $excelMissingJHCIS = [];
        $jhcisMissingExcel = [];

        $results = [];
        $summary = [
            'excel_count' => count($catalogRows),
            'matched_code_count' => 0,
            'excel_missing_jhcis_count' => 0,
            'jhcis_missing_excel_count' => 0,
            'selected_checks' => $checks,
            'overall' => self::emptyCheckSummary(),
            'checks' => [],
        ];
        foreach ($checks as $check) {
            $summary['checks'][$check] = self::emptyCheckSummary();
        }

        foreach ($catalogRows as $item) {
            $drugCode = self::cleanCode((string) $item['hospdrugcode']);
            $dbRow = $databaseMap[$drugCode] ?? null;
            if ($dbRow === null) {
                $excelMissingJHCIS[] = [
                    'excel_row' => $item['excel_row'],
                    'hospdrugcode' => $item['hospdrugcode'],
                    'generic_name' => $item['generic_name'],
                    'trade_name' => $item['trade_name'],
                    'dosage_form' => $item['dosage_form'],
                    'strength' => $item['strength'],
                ];
                continue;
            }

            $summary['matched_code_count']++;
            $comparisons = [];
            $overallKey = 'same';

            foreach ($checks as $check) {
                $excelValue = $item['values'][$check] ?? '';
                $dbValue = self::databaseValue((string) ($dbRow[self::CHECKS[$check]['db_column']] ?? ''), $check);
                $status = self::matchStatus($excelValue, $dbValue, $check);
                $summary['checks'][$check][$status['key']]++;
                $comparisons[$check] = [
                    'excel' => $excelValue,
                    'database' => $dbValue,
                    'status_key' => $status['key'],
                    'status_label' => $status['label'],
                ];

                if ($status['key'] !== 'same') {
                    $overallKey = self::overallPriority($overallKey, $status['key']);
                }
            }

            $summary['overall'][$overallKey]++;

            $flag = self::cleanCode((string) ($dbRow['drugflag'] ?? ''));
            $type = self::cleanCode((string) ($dbRow['drugtype'] ?? ''));

            $results[] = [
                'excel_row' => $item['excel_row'],
                'hospdrugcode' => $item['hospdrugcode'],
                'comparisons' => $comparisons,
                'generic_name' => $item['generic_name'],
                'trade_name' => $item['trade_name'],
                'dosage_form' => $item['dosage_form'],
                'strength' => $item['strength'],
                'drugcode' => $drugCode,
                'drugname' => (string) ($dbRow['drugname'] ?? ''),
                'drugflag' => $flag,
                'drugflag_label' => self::DRUG_FLAGS[$flag] ?? ('สถานะ ' . ($flag ?: '-')),
                'drugtype' => $type,
                'drugtype_label' => self::typeLabel($type),
                'match_key' => $overallKey,
                'match_label' => self::overallLabel($overallKey),
            ];
        }

        foreach ($allDatabaseRows as $dbRow) {
            $drugCode = self::cleanCode((string) $dbRow['drugcode']);
            if ($drugCode === '' || isset($drugCodes[$drugCode])) {
                continue;
            }

            $flag = self::cleanCode((string) ($dbRow['drugflag'] ?? ''));
            $type = self::cleanCode((string) ($dbRow['drugtype'] ?? ''));

            $jhcisMissingExcel[] = [
                'drugcode' => $drugCode,
                'drugname' => (string) ($dbRow['drugname'] ?? ''),
                'drugflag' => $flag,
                'drugflag_label' => self::DRUG_FLAGS[$flag] ?? ('สถานะ ' . ($flag ?: '-')),
                'drugtype' => $type,
                'drugtype_label' => self::typeLabel($type),
                'tmtcode' => self::cleanCode((string) ($dbRow['tmtcode'] ?? '')),
                'drugcode24' => self::cleanCode((string) ($dbRow['drugcode24'] ?? '')),
                'sell' => self::normalizeComparableValue((string) ($dbRow['sell'] ?? ''), 'price'),
            ];
        }

        $summary['excel_missing_jhcis_count'] = count($excelMissingJHCIS);
        $summary['jhcis_missing_excel_count'] = count($jhcisMissingExcel);

        return [
            'summary' => $summary,
            'results' => $results,
            'excel_missing_jhcis' => $excelMissingJHCIS,
            'jhcis_missing_excel' => $jhcisMissingExcel,
        ];
    }

    public static function updateSelected(PDO $pdo, array $comparison, array $drugCodes, array $fields): array
    {
        $fields = array_values(array_unique(array_filter(
            array_map('strval', $fields),
            static fn (string $field): bool => isset(self::CHECKS[$field])
        )));
        $drugCodes = array_values(array_unique(array_map([self::class, 'cleanCode'], array_map('strval', $drugCodes))));
        $resultMap = [];
        $resultCodeCounts = [];

        foreach ($comparison['results'] ?? [] as $row) {
            $drugCode = self::cleanCode((string) ($row['drugcode'] ?? ''));
            if ($drugCode === '') {
                continue;
            }

            $resultCodeCounts[$drugCode] = ($resultCodeCounts[$drugCode] ?? 0) + 1;
            if ($resultCodeCounts[$drugCode] === 1) {
                $resultMap[$drugCode] = $row;
            } else {
                unset($resultMap[$drugCode]);
            }
        }

        if ($drugCodes === []) {
            throw new RuntimeException('กรุณาเลือกรายการยาที่ต้องการอัปเดต');
        }

        if ($fields === []) {
            throw new RuntimeException('กรุณาเลือกข้อมูลที่ต้องการอัปเดต');
        }

        $report = [
            'updated_rows' => 0,
            'updated_fields' => 0,
            'skipped_same' => 0,
            'skipped_empty_excel' => 0,
            'skipped_stale' => 0,
            'invalid_rows' => 0,
            'details' => [],
        ];

        $select = $pdo->prepare('SELECT drugcode, tmtcode, drugcode24, sell FROM cdrug WHERE drugcode = ?');
        $pdo->beginTransaction();

        try {
            foreach ($drugCodes as $drugCode) {
                if (($resultCodeCounts[$drugCode] ?? 0) > 1) {
                    $report['invalid_rows']++;
                    $report['details'][] = "{$drugCode}: HOSPDRUGCODE ซ้ำในไฟล์ Excel ข้ามการอัปเดตเพื่อป้องกันการเลือกข้อมูลผิดแถว";
                    continue;
                }

                $sourceRow = $resultMap[$drugCode] ?? null;
                if ($sourceRow === null) {
                    $report['invalid_rows']++;
                    $report['details'][] = "{$drugCode}: ไม่พบข้อมูล match ใน session";
                    continue;
                }

                $select->execute([$drugCode]);
                $currentRow = $select->fetch();
                if (!$currentRow) {
                    $report['invalid_rows']++;
                    $report['details'][] = "{$drugCode}: ไม่พบ drugcode ใน cdrug ขณะอัปเดต";
                    continue;
                }

                $sets = [];
                $params = [];
                $rowUpdatedFields = [];

                foreach ($fields as $field) {
                    $check = self::CHECKS[$field];
                    $column = $check['db_column'];
                    $comparisonRow = $sourceRow['comparisons'][$field] ?? null;
                    $excelValue = (string) ($comparisonRow['excel'] ?? '');
                    $expectedDbValue = (string) ($comparisonRow['database'] ?? '');
                    $currentValue = self::databaseValue((string) ($currentRow[$column] ?? ''), $field);

                    if ($excelValue === '') {
                        $report['skipped_empty_excel']++;
                        continue;
                    }

                    if ($currentValue !== $expectedDbValue) {
                        $report['skipped_stale']++;
                        $report['details'][] = "{$drugCode} {$check['label']}: ค่าใน DB เปลี่ยนจากตอนตรวจสอบ ข้ามเพื่อความปลอดภัย";
                        continue;
                    }

                    if (self::valuesEqual($excelValue, $currentValue, $field)) {
                        $report['skipped_same']++;
                        continue;
                    }

                    $sets[] = "{$column} = ?";
                    $params[] = $excelValue;
                    $rowUpdatedFields[] = $check['label'];
                }

                if ($sets === []) {
                    continue;
                }

                $params[] = $drugCode;
                $sql = 'UPDATE cdrug SET ' . implode(', ', $sets) . ' WHERE drugcode = ?';
                $statement = $pdo->prepare($sql);
                $statement->execute($params);

                if ($statement->rowCount() > 0) {
                    $report['updated_rows']++;
                    $report['updated_fields'] += count($rowUpdatedFields);
                    $report['details'][] = "{$drugCode}: อัปเดต " . implode(', ', $rowUpdatedFields);
                }
            }

            $pdo->commit();
        } catch (Throwable $exception) {
            $pdo->rollBack();
            throw $exception;
        }

        return $report;
    }

    private static function fetchAllCdrugRows(PDO $pdo): array
    {
        $sql = 'SELECT drugcode, drugname, drugflag, drugtype, tmtcode, drugcode24, sell FROM cdrug';
        return $pdo->query($sql)->fetchAll();
    }

    private static function fetchCdrugRows(PDO $pdo, array $drugCodes): array
    {
        $rows = [];
        foreach (array_chunk($drugCodes, 500) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '?'));
            $sql = "SELECT drugcode, drugname, drugflag, drugtype, tmtcode, drugcode24, sell FROM cdrug WHERE drugcode IN ({$placeholders})";
            $statement = $pdo->prepare($sql);
            $statement->execute(array_values($chunk));
            foreach ($statement->fetchAll() as $row) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    private static function matchStatus(string $excelValue, string $dbValue, string $check): array
    {
        if ($excelValue === '') {
            return ['key' => 'missing_excel', 'label' => 'ไฟล์ไม่มีข้อมูล'];
        }

        if ($dbValue === '') {
            return ['key' => 'missing_db', 'label' => 'ฐานข้อมูลไม่มีข้อมูล'];
        }

        if (self::valuesEqual($excelValue, $dbValue, $check)) {
            return ['key' => 'same', 'label' => 'ตรงกัน'];
        }

        return ['key' => 'different', 'label' => 'ไม่ตรงกัน'];
    }

    private static function cleanCode(string $value): string
    {
        $value = trim($value);
        if (preg_match('/^\d+\.0$/', $value)) {
            return substr($value, 0, -2);
        }

        return $value;
    }

    private static function normalizeChecks(array $checks): array
    {
        $selected = [];
        foreach ($checks as $check) {
            $check = (string) $check;
            if (isset(self::CHECKS[$check])) {
                $selected[] = $check;
            }
        }

        return $selected === [] ? ['tmt'] : array_values(array_unique($selected));
    }

    private static function excelValues(array $row, array $columns, array $checks): array
    {
        $values = [];
        foreach ($checks as $check) {
            $header = self::CHECKS[$check]['excel_header'];
            $raw = (string) ($row[$columns[$header]] ?? '');
            $values[$check] = self::normalizeComparableValue($raw, $check);
        }

        return $values;
    }

    private static function databaseValue(string $value, string $check): string
    {
        return self::normalizeComparableValue($value, $check);
    }

    private static function normalizeComparableValue(string $value, string $check): string
    {
        $value = self::cleanCode($value);
        if ($check === 'price') {
            return self::normalizePrice($value);
        }

        return $value;
    }

    private static function normalizePrice(string $value): string
    {
        $value = str_replace(',', '', trim($value));
        if ($value === '' || !is_numeric($value)) {
            return $value;
        }

        return rtrim(rtrim(number_format((float) $value, 4, '.', ''), '0'), '.');
    }

    private static function valuesEqual(string $excelValue, string $dbValue, string $check): bool
    {
        if ($check === 'price') {
            return is_numeric($excelValue)
                && is_numeric($dbValue)
                && abs((float) $excelValue - (float) $dbValue) < 0.0001;
        }

        return $excelValue === $dbValue;
    }

    private static function emptyCheckSummary(): array
    {
        return [
            'same' => 0,
            'different' => 0,
            'missing_excel' => 0,
            'missing_db' => 0,
        ];
    }

    private static function overallPriority(string $current, string $next): string
    {
        $priority = [
            'same' => 0,
            'missing_excel' => 1,
            'missing_db' => 2,
            'different' => 3,
        ];

        return $priority[$next] > $priority[$current] ? $next : $current;
    }

    private static function overallLabel(string $key): string
    {
        return [
            'same' => 'ตรงกัน',
            'different' => 'มีรายการไม่ตรง',
            'missing_excel' => 'ไฟล์ไม่มีข้อมูล',
            'missing_db' => 'ฐานข้อมูลไม่มีข้อมูล',
        ][$key] ?? 'ไม่ทราบผล';
    }
}
