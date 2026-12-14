<?php

declare(strict_types=1);

final class ExcelReader
{
    private const XML_NS = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

    public static function readFirstSheet(string $file): array
    {
        if (!is_file($file)) {
            throw new RuntimeException('ไม่พบไฟล์ Excel');
        }

        $zip = new ZipArchive();
        if ($zip->open($file) !== true) {
            throw new RuntimeException('ไม่สามารถเปิดไฟล์ Excel ได้');
        }

        $sharedStrings = self::readSharedStrings($zip);
        $sheetPath = self::firstSheetPath($zip);
        $sheetXml = $zip->getFromName($sheetPath);
        $zip->close();

        if ($sheetXml === false) {
            throw new RuntimeException('ไม่พบข้อมูล sheet ในไฟล์ Excel');
        }

        $reader = new XMLReader();
        $reader->XML($sheetXml, null, LIBXML_NONET | LIBXML_COMPACT);

        $rows = [];
        while ($reader->read()) {
            if ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === 'row') {
                $rows[] = self::readRow($reader, $sharedStrings);
            }
        }
        $reader->close();

        return $rows;
    }

    public static function rowsByHeaders(string $file, array $requiredHeaders): array
    {
        $rows = self::readFirstSheet($file);
        if ($rows === []) {
            throw new RuntimeException('ไฟล์ Excel ไม่มีข้อมูล');
        }

        $headerRow = $rows[0];
        $headerMap = [];
        foreach ($headerRow as $column => $label) {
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

        return [
            'columns' => $columns,
            'rows' => array_slice($rows, 1),
        ];
    }

    private static function readSharedStrings(ZipArchive $zip): array
    {
        $xml = $zip->getFromName('xl/sharedStrings.xml');
        if ($xml === false) {
            return [];
        }

        $document = simplexml_load_string($xml);
        if ($document === false) {
            return [];
        }

        $strings = [];
        foreach ($document->si as $si) {
            $parts = [];
            if (isset($si->t)) {
                $parts[] = (string) $si->t;
            }
            foreach ($si->r ?? [] as $run) {
                $parts[] = (string) $run->t;
            }
            $strings[] = implode('', $parts);
        }

        return $strings;
    }

    private static function firstSheetPath(ZipArchive $zip): string
    {
        $workbook = simplexml_load_string((string) $zip->getFromName('xl/workbook.xml'));
        $relations = simplexml_load_string((string) $zip->getFromName('xl/_rels/workbook.xml.rels'));

        if ($workbook === false || $relations === false) {
            return 'xl/worksheets/sheet1.xml';
        }

        $workbook->registerXPathNamespace('m', self::XML_NS);
        $workbook->registerXPathNamespace('r', 'http://schemas.openxmlformats.org/officeDocument/2006/relationships');
        $sheets = $workbook->xpath('//m:sheet');
        $firstSheet = $sheets[0] ?? null;
        $relationId = $firstSheet ? (string) $firstSheet->attributes('r', true)['id'] : '';

        foreach ($relations->Relationship as $relationship) {
            if ((string) $relationship['Id'] === $relationId) {
                $target = ltrim((string) $relationship['Target'], '/');
                return str_starts_with($target, 'xl/') ? $target : 'xl/' . $target;
            }
        }

        return 'xl/worksheets/sheet1.xml';
    }

    private static function readRow(XMLReader $reader, array $sharedStrings): array
    {
        $row = [];
        $rowDepth = $reader->depth;

        while ($reader->read()) {
            if ($reader->nodeType === XMLReader::END_ELEMENT && $reader->localName === 'row' && $reader->depth === $rowDepth) {
                break;
            }

            if ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === 'c') {
                $reference = (string) $reader->getAttribute('r');
                preg_match('/^[A-Z]+/', $reference, $matches);
                $column = $matches[0] ?? '';
                if ($column !== '') {
                    $row[$column] = self::readCell($reader, $sharedStrings);
                }
            }
        }

        return $row;
    }

    private static function readCell(XMLReader $reader, array $sharedStrings): string
    {
        $type = (string) $reader->getAttribute('t');
        $value = '';
        $cellDepth = $reader->depth;

        if ($reader->isEmptyElement) {
            return '';
        }

        while ($reader->read()) {
            if ($reader->nodeType === XMLReader::END_ELEMENT && $reader->localName === 'c' && $reader->depth === $cellDepth) {
                break;
            }

            if ($reader->nodeType !== XMLReader::ELEMENT) {
                continue;
            }

            if ($reader->localName === 'v') {
                $raw = $reader->readString();
                $value = $type === 's' ? ($sharedStrings[(int) $raw] ?? '') : $raw;
            }

            if ($reader->localName === 't') {
                $value .= $reader->readString();
            }
        }

        return trim($value);
    }

    private static function normalizeHeader(string $value): string
    {
        return strtoupper(preg_replace('/[^A-Z0-9_]/i', '', trim($value)) ?? '');
    }
}
