<?php

declare(strict_types=1);

use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\RichText\RichText;
use PhpOffice\PhpSpreadsheet\Reader\Xls;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;

final class ExcelReader
{
    private const CODE_HEADERS = ['HOSPDRUGCODE', 'TMTID', 'NDC24'];

    public static function readFirstSheet(string $file): array
    {
        return array_values(self::readRows($file));
    }

    private static function readRows(string $file): array
    {
        $autoload = __DIR__ . '/../vendor/autoload.php';
        if (!is_file($autoload)) {
            throw new RuntimeException('กรุณาติดตั้งตัวอ่าน Excel ด้วย composer install');
        }
        require_once $autoload;

        $reader = match (strtolower(pathinfo($file, PATHINFO_EXTENSION))) {
            'xls' => new Xls(),
            'xlsx' => new Xlsx(),
            default => throw new RuntimeException('รองรับเฉพาะไฟล์ .xls และ .xlsx'),
        };

        try {
            if (!$reader->canRead($file)) {
                throw new RuntimeException('รูปแบบไฟล์ไม่ตรงกับนามสกุล');
            }
            $names = $reader->listWorksheetNames($file);
            $reader->setLoadSheetsOnly($names[0] ?? throw new RuntimeException('ไม่พบแผ่นงาน'));
            $reader->setReadEmptyCells(false);
            $workbook = $reader->load($file);
        } catch (Throwable $exception) {
            throw new RuntimeException('อ่านไฟล์ Excel ไม่ได้ กรุณาตรวจสอบว่าไฟล์ไม่เสียหายและตรงกับนามสกุล', 0, $exception);
        }

        try {
            $rows = [];
            $codeColumns = [];
            foreach ($workbook->getSheet(0)->getRowIterator() as $row) {
                $values = [];
                foreach ($row->getCellIterator(iterateOnlyExistingCells: true) as $cell) {
                    $column = $cell->getColumn();
                    $values[$column] = self::cellValue($cell, isset($codeColumns[$column]));
                }
                if ($values === []) {
                    continue;
                }
                if ($rows === []) {
                    $codeColumns = array_filter($values, static fn (string $value): bool =>
                        in_array(self::normalizeHeader($value), self::CODE_HEADERS, true)
                    );
                }
                $rows[$row->getRowIndex()] = $values;
            }
            return $rows;
        } finally {
            $workbook->disconnectWorksheets();
        }
    }

    public static function rowsByHeaders(string $file, array $requiredHeaders): array
    {
        $rows = self::readRows($file);
        if ($rows === []) {
            throw new RuntimeException('ไฟล์ Excel ไม่มีข้อมูล');
        }

        $headerMap = [];
        foreach (reset($rows) as $column => $label) {
            $headerMap[self::normalizeHeader($label)] = $column;
        }

        $columns = [];
        foreach ($requiredHeaders as $header) {
            $key = self::normalizeHeader($header);
            if (!isset($headerMap[$key])) {
                throw new RuntimeException("ไม่พบคอลัมน์ {$header} ในไฟล์ Excel");
            }
            $columns[$header] = $headerMap[$key];
        }

        return ['columns' => $columns, 'rows' => array_slice($rows, 1, null, true)];
    }

    private static function cellValue(Cell $cell, bool $isCode): string
    {
        $type = $cell->getDataType();
        $value = $type === DataType::TYPE_FORMULA ? $cell->getOldCalculatedValue() : $cell->getValue();
        if ($type === DataType::TYPE_ERROR
            || ($type === DataType::TYPE_FORMULA && ($value === null || (is_string($value) && isset(DataType::getErrorCodes()[$value]))))
        ) {
            throw new RuntimeException('อ่านค่า Excel ไม่ได้ที่เซลล์ ' . $cell->getCoordinate());
        }
        if ($isCode && (is_int($value) || is_float($value))) {
            if (!is_finite((float) $value) || $value < 0 || $value >= 1e15 || floor((float) $value) !== (float) $value) {
                throw new RuntimeException('รหัสที่เซลล์ ' . $cell->getCoordinate() . ' อาจสูญเสียความแม่นยำ กรุณาใช้รหัสต้นฉบับที่เก็บเป็นข้อความ');
            }
            $format = $cell->getStyle()->getNumberFormat()->getFormatCode();
            return sprintf('%0' . (preg_match('/^0+$/D', $format ?? '') ? strlen($format) : 1) . '.0f', $value);
        }
        if ($isCode && is_bool($value)) {
            throw new RuntimeException('รูปแบบรหัสไม่ถูกต้องที่เซลล์ ' . $cell->getCoordinate());
        }
        return trim($value instanceof RichText ? $value->getPlainText() : (string) $value);
    }

    private static function normalizeHeader(string $value): string
    {
        return strtoupper(preg_replace('/[^A-Z0-9_]/i', '', trim($value)) ?? '');
    }
}
