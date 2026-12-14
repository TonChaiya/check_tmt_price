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
            'label' => 'DC24',
            'excel_header' => 'NDC24',
            'db_column' => 'drugcode24',
            'excel_label' => 'DC24 จากไฟล์',
            'db_label' => 'DC24 ใน cdrug',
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

    public static function compare(PDO $pdo, string $excelFile, array $checks = ['tmt'], ?array $scope = null): array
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
                'excel_row' => $rowNumber,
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
        $excludedExcel = [];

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
        if ($scope !== null) {
            $summary['db_total'] = count($allDatabaseRows);
            $summary['db_scoped'] = count(array_filter($allDatabaseRows, static fn (array $row): bool => DataScope::includes($scope, $row)));
            $summary['db_excluded'] = $summary['db_total'] - $summary['db_scoped'];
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

            if ($scope !== null && !DataScope::includes($scope, $dbRow)) {
                $excludedExcel[] = ['drugcode' => $drugCode, 'drugname' => $dbRow['drugname'], 'drugtype' => $dbRow['drugtype'], 'excel_row' => $item['excel_row']];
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
            if ($drugCode === '' || isset($drugCodes[$drugCode]) || ($scope !== null && !DataScope::includes($scope, $dbRow))) {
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
        ] + ($scope === null ? [] : [
            'excluded_excel' => $excludedExcel,
            'database_snapshot' => self::snapshot($allDatabaseRows),
        ]);
    }

    public static function assertCurrent(PDO $pdo, array $comparison): array
    {
        $rows = self::fetchAllCdrugRows($pdo);
        if (($comparison['database_snapshot'] ?? '') !== self::snapshot($rows)) {
            throw new RuntimeException('ข้อมูล cdrug เปลี่ยน กรุณานำเข้าไฟล์และตรวจสอบใหม่');
        }
        return $rows;
    }

    private static function snapshot(array $rows): string
    {
        usort($rows, static fn (array $a, array $b): int => strcmp((string) $a['drugcode'], (string) $b['drugcode']));
        return hash('sha256', serialize($rows));
    }

    public static function updateSelected(PDO $pdo, array $comparison, array $drugCodes, array $fields, ?array $scope = null, string $engine = 'InnoDB'): array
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
            'skipped_rows' => 0,
            'failed_rows' => 0,
            'unprocessed_rows' => 0,
            'uncertain_rows' => 0,
            'rolled_back_rows' => 0,
            'error' => false,
        ];

        $select = $pdo->prepare('SELECT drugcode, drugtype, drugflag, tmtcode, drugcode24, sell FROM cdrug WHERE drugcode = ?');
        $isMysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $transactional = $engine !== 'MyISAM';
        if ($transactional) {
            if ($isMysql && $scope !== null) {
                // A zero-row conditional update must be checked against current committed data.
                $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            }
            $pdo->beginTransaction();
        }
        $started = 0;
        $failedCode = null;
        $executing = false;

        try {
            $verifiedRows = [];
            if ($scope !== null) {
                $currentRows = array_column(self::assertCurrent($pdo, $comparison), null, 'drugcode');
                foreach ($drugCodes as $drugCode) {
                    $currentRow = $currentRows[$drugCode] ?? null;
                    if (!isset($resultMap[$drugCode]) || !$currentRow || (string) $currentRow['drugcode'] !== $drugCode
                        || !DataScope::includes($scope, $currentRow)) {
                        throw new RuntimeException('พบรายการที่ไม่อยู่ในผลตรวจหรือไม่อยู่ในขอบเขตอัปเดต');
                    }
                    $verifiedRows[$drugCode] = $currentRow;
                }
            }
            foreach ($drugCodes as $drugCode) {
                $started++;
                $failedCode = $drugCode;
                if (($resultCodeCounts[$drugCode] ?? 0) > 1) {
                    $report['invalid_rows']++;
                    $report['skipped_rows']++;
                    $report['details'][] = "{$drugCode}: HOSPDRUGCODE ซ้ำในไฟล์ Excel ข้ามการอัปเดตเพื่อป้องกันการเลือกข้อมูลผิดแถว";
                    continue;
                }

                $sourceRow = $resultMap[$drugCode] ?? null;
                if ($sourceRow === null) {
                    $report['invalid_rows']++;
                    $report['skipped_rows']++;
                    $report['details'][] = "{$drugCode}: ไม่พบข้อมูล match ใน session";
                    continue;
                }

                if ($scope === null) {
                    $select->execute([$drugCode]);
                    $currentRow = $select->fetch();
                    $select->closeCursor();
                } else {
                    $currentRow = array_intersect_key($verifiedRows[$drugCode],
                        array_flip(['drugcode', 'drugtype', 'drugflag', 'tmtcode', 'drugcode24', 'sell']));
                }
                if (!$currentRow) {
                    $report['invalid_rows']++;
                    $report['skipped_rows']++;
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
                    $report['skipped_rows']++;
                    continue;
                }

                $params[] = $drugCode;
                $sql = 'UPDATE cdrug SET ' . implode(', ', $sets) . ' WHERE drugcode = ?';
                if ($scope !== null) {
                    // MyISAM ignores transaction rollback. Guard the exact row in the write itself.
                    foreach (['drugcode', 'drugtype', 'drugflag', 'tmtcode', 'drugcode24', 'sell'] as $column) {
                        $sql .= $isMysql ? " AND CAST({$column} AS BINARY) <=> CAST(? AS BINARY)" : " AND {$column} IS ?";
                        $params[] = $currentRow[$column];
                    }
                }
                $statement = $pdo->prepare($sql);
                $executing = true;
                $statement->execute($params);
                $executing = false;
                if ($scope !== null && $statement->rowCount() === 0) {
                    // A price can round to the stored value under the existing DB precision.
                    $select->execute([$drugCode]);
                    $after = $select->fetch(PDO::FETCH_ASSOC);
                    $select->closeCursor();
                    if (!$after || array_replace($currentRow, $after) !== $currentRow) {
                        throw new RuntimeException('ข้อมูลเปลี่ยนระหว่างอัปเดต กรุณาตรวจสอบใหม่ รายการก่อนหน้าอาจบันทึกแล้ว');
                    }
                }

                if ($statement->rowCount() > 0) {
                    $report['updated_rows']++;
                    $report['updated_fields'] += count($rowUpdatedFields);
                    $report['details'][] = "{$drugCode}: อัปเดต " . implode(', ', $rowUpdatedFields);
                } else {
                    $report['skipped_rows']++;
                }
            }

            $failedCode = null;
            if ($transactional) {
                $pdo->commit();
            }
        } catch (Throwable $exception) {
            if ($started === 0) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $exception;
            }
            $report['error'] = true;
            $report['unprocessed_rows'] = count($drugCodes) - $started;
            $commitUncertain = $transactional && $failedCode === null;
            $connectionLost = $exception instanceof PDOException
                && (in_array((int) ($exception->errorInfo[1] ?? 0), [2006, 2013, 2055], true)
                    || str_starts_with((string) $exception->getCode(), '08'));
            if ($failedCode !== null) {
                $report['failed_rows'] = $executing && $connectionLost ? 0 : 1;
                $report['uncertain_rows'] = $executing && $connectionLost ? 1 : 0;
                $report['details'][] = "{$failedCode}: หยุดการอัปเดต กรุณาตรวจค่าปัจจุบัน";
            }
            if ($transactional) {
                try {
                    $rolledBack = $pdo->inTransaction() && $pdo->rollBack();
                } catch (Throwable $rollbackError) {
                    $rolledBack = false;
                }
                if ($rolledBack && !$commitUncertain) {
                    $report['rolled_back_rows'] = $report['updated_rows'];
                } else {
                    $report['uncertain_rows'] += $report['updated_rows'];
                }
                $report['updated_rows'] = $report['updated_fields'] = 0;
            }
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
