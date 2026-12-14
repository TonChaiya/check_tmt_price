<?php

declare(strict_types=1);

final class Compatibility
{
    private const COLUMNS = [
        'cdrug' => ['drugcode', 'drugname', 'drugtype', 'drugflag', 'tmtcode', 'drugcode24', 'sell'],
        'office' => ['offid'],
        'chospital' => ['hoscode', 'hosname'],
    ];

    public static function inspect(PDO $pdo): array
    {
        $version = '';
        $engines = [];
        $capacity = [];
        $issues = [];
        $unique = false;
        $canInspectTriggers = false;
        try {
            $version = (string) $pdo->query('SELECT VERSION()')->fetchColumn();
            $tables = "'cdrug','office','chospital'";
            $engines = $pdo->query("SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ($tables)")->fetchAll(PDO::FETCH_KEY_PAIR);
            $columns = [];
            foreach ($pdo->query("SELECT TABLE_NAME, COLUMN_NAME, DATA_TYPE, COLUMN_TYPE, CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ($tables)") as $column) {
                $columns[$column['TABLE_NAME']][$column['COLUMN_NAME']] = $column;
            }
            foreach (self::COLUMNS as $table => $required) {
                if (array_diff($required, array_keys($columns[$table] ?? []))) {
                    $issues[] = "คอลัมน์ที่ต้องใช้ใน {$table} ไม่ครบ";
                }
            }
            foreach (['drugcode', 'tmtcode', 'drugcode24', 'sell'] as $field) {
                $capacity[$field] = $columns['cdrug'][$field]['COLUMN_TYPE'] ?? '?';
            }
            foreach (['drugcode' => 1, 'tmtcode' => 1, 'drugcode24' => 24] as $field => $min) {
                if (!in_array($columns['cdrug'][$field]['DATA_TYPE'] ?? '', ['char', 'varchar'], true)
                    || (int) ($columns['cdrug'][$field]['CHARACTER_MAXIMUM_LENGTH'] ?? 0) < $min) {
                    $issues[] = "ชนิดหรือความจุ {$field} ไม่รองรับ";
                }
            }
            if (($columns['cdrug']['sell']['DATA_TYPE'] ?? '') !== 'decimal') {
                $issues[] = 'ยืนยันชนิดราคาขายไม่ได้';
            }
            foreach (['drugcode', 'drugname', 'drugtype', 'drugflag'] as $field) {
                if (!in_array($columns['cdrug'][$field]['DATA_TYPE'] ?? '', ['char', 'varchar', 'tinytext', 'text'], true)) {
                    $issues[] = "ชนิดข้อมูล {$field} ไม่รองรับ";
                }
            }
            foreach (['office' => 'offid', 'chospital' => 'hoscode'] as $table => $field) {
                if (!in_array($columns[$table][$field]['DATA_TYPE'] ?? '', ['char', 'varchar'], true)
                    || (int) ($columns[$table][$field]['CHARACTER_MAXIMUM_LENGTH'] ?? 0) < 5) {
                    $issues[] = "ชนิดหรือความจุ {$table}.{$field} ไม่รองรับ";
                }
            }
            if (!in_array($engines['cdrug'] ?? '', ['MyISAM', 'InnoDB'], true)) {
                $issues[] = 'ไม่รองรับ engine ของ cdrug';
            }
            $unique = $pdo->query("SELECT INDEX_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cdrug' AND NON_UNIQUE = 0 GROUP BY INDEX_NAME HAVING COUNT(*) = 1 AND MAX(COLUMN_NAME) = 'drugcode' AND MAX(COALESCE(SUB_PART, 0)) = 0")->fetchColumn();
            if (!$unique) {
                $issues[] = 'ไม่พบ unique key เต็มคอลัมน์ drugcode';
            }
            // MySQL hides trigger metadata from accounts without TRIGGER visibility.
            $grants = $pdo->query('SHOW GRANTS')->fetchAll(PDO::FETCH_COLUMN);
            $db = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
            $domains = ['*.*', '`' . $db . '`.*', '`' . $db . '`.`cdrug`'];
            foreach ($grants as $grant) {
                if (preg_match('/^GRANT (.+) ON (\S+) TO /i', $grant, $parts)
                    && in_array($parts[2], $domains, true)
                    && preg_match('/(?:^|,\s*)(?:ALL PRIVILEGES|TRIGGER)(?:,|$)/i', $parts[1])) {
                    $canInspectTriggers = true;
                }
            }
            if (!$canInspectTriggers) {
                $issues[] = 'สิทธิ์ตรวจ trigger ไม่เพียงพอ';
            }
            if ($pdo->query("SELECT 1 FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() AND EVENT_OBJECT_TABLE = 'cdrug' AND EVENT_MANIPULATION = 'UPDATE' LIMIT 1")->fetchColumn()) {
                $issues[] = 'พบ UPDATE trigger ใน cdrug';
            }
            if ($pdo->query("SELECT 1 FROM information_schema.KEY_COLUMN_USAGE WHERE REFERENCED_TABLE_NAME IS NOT NULL AND ((TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cdrug' AND COLUMN_NAME IN ('tmtcode','drugcode24','sell')) OR (REFERENCED_TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME = 'cdrug' AND REFERENCED_COLUMN_NAME IN ('tmtcode','drugcode24','sell'))) LIMIT 1")->fetchColumn()) {
                $issues[] = 'คอลัมน์อัปเดตเกี่ยวข้องกับ foreign key';
            }
            if ($pdo->query("SELECT 1 FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cdrug' AND CONSTRAINT_TYPE = 'CHECK' LIMIT 1")->fetchColumn()) {
                $issues[] = 'พบ CHECK constraint ใน cdrug ต้องตรวจด้วยตนเอง';
            }
        } catch (PDOException $error) {
            $issues[] = 'อ่าน metadata ฐานข้อมูลไม่ครบ';
        }
        return ['version' => $version, 'engines' => $engines, 'capacity' => $capacity, 'issues' => $issues,
            'unique_key' => $unique, 'trigger_visibility' => $canInspectTriggers];
    }
}
