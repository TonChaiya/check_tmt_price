<?php

declare(strict_types=1);

final class DataScope
{
    public const DEFAULT_CATEGORIES = ['01', '04', '05', '06', '10'];

    public static function identity(PDO $pdo, array $config): string
    {
        return self::facility($pdo, $config)['identity'];
    }

    public static function facility(PDO $pdo, array $config): array
    {
        $server = $pdo->query('SELECT DATABASE() AS db, @@port AS port, @@hostname AS host, @@server_id AS server_id')->fetch();
        if ($server['db'] !== $config['database'] || (int) $server['port'] !== (int) $config['port']) {
            throw new RuntimeException('ฐานข้อมูลที่เชื่อมต่อไม่ตรงกับค่าที่ตั้งไว้');
        }
        $uuid = $pdo->query("SHOW VARIABLES LIKE 'server_uuid'")->fetchColumn(1);
        $offices = $pdo->query('SELECT o.offid, h.hosname FROM office o LEFT JOIN chospital h ON h.hoscode = o.offid')->fetchAll();
        $offices = array_values(array_filter($offices, static fn (array $row): bool =>
            preg_match('/^[0-9]{5}$/D', (string) $row['offid']) === 1));
        if (count($offices) !== 1 || trim((string) $offices[0]['hosname']) === '') {
            throw new RuntimeException('ยืนยันรหัสและชื่อหน่วยบริการจาก JHCIS ไม่ได้');
        }
        $code = (string) $offices[0]['offid'];
        return [
            'code' => $code,
            'name' => (string) $offices[0]['hosname'],
            'identity' => hash('sha256', serialize([strtolower($config['host']), $server, $uuid, $code])),
            'matches' => self::matchesFacility((string) ($config['expected_pcucode'] ?? ''), $code),
        ];
    }

    public static function matchesFacility(string $expected, string $actual): bool
    {
        return preg_match('/^[0-9]{5}$/D', $expected) === 1 && $expected === $actual;
    }

    public static function requireFacility(array $facility): string
    {
        if (!$facility['matches']) {
            throw new RuntimeException('PCUCODE ที่ตั้งไว้ไม่ตรงกับ JHCIS หรือยังไม่ได้ตั้งค่า');
        }
        return $facility['identity'];
    }

    public static function defaults(): array
    {
        return ['categories' => self::DEFAULT_CATEGORIES, 'status' => 'active', 'rules' => []];
    }

    private static function path(string $identity): string
    {
        $root = getenv('TMT_SCOPE_DIR') ?: dirname(rtrim(($_SERVER['DOCUMENT_ROOT'] ?? '') ?: dirname(__DIR__), '/\\'))
            . '/.tmt-scope-' . substr(hash('sha256', dirname(__DIR__)), 0, 12);
        return $root . '/' . $identity . '.json';
    }

    public static function load(string $identity): array
    {
        $path = self::path($identity);
        if (!is_file($path)) {
            return self::defaults();
        }
        $file = fopen($path, 'rb');
        if (!$file || !flock($file, LOCK_SH)) {
            throw new RuntimeException('อ่านการตั้งค่าขอบเขตไม่ได้');
        }
        try {
            return json_decode(stream_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
        } finally {
            fclose($file);
        }
    }

    public static function save(string $identity, array $scope): void
    {
        $path = self::path($identity);
        if (!is_dir(dirname($path)) && !mkdir(dirname($path), 0700, true) && !is_dir(dirname($path))) {
            throw new RuntimeException('สร้างพื้นที่เก็บการตั้งค่าไม่ได้');
        }
        $json = json_encode($scope, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $temporary = tempnam(dirname($path), 'scope-');
        if ($temporary === false) {
            throw new RuntimeException('สร้างไฟล์การตั้งค่าไม่ได้');
        }
        try {
            if (file_put_contents($temporary, $json) !== strlen($json) || !rename($temporary, $path)) {
                throw new RuntimeException('บันทึกขอบเขตไม่สำเร็จ');
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }

    public static function catalog(PDO $pdo): array
    {
        return $pdo->query('SELECT drugcode, drugname, drugtype, drugflag FROM cdrug ORDER BY drugcode, drugname')->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function category(array $row): string
    {
        return (string) ($row['drugtype'] ?? '');
    }

    public static function includes(array $scope, array $row): bool
    {
        $category = self::category($row);
        if ($scope['categories'] !== null && !in_array($category, $scope['categories'], true)) {
            return false;
        }
        $status = $scope['status'];
        if ($status !== 'all' && (string) ($row['drugflag'] ?? '') !== ($status === 'active' ? '1' : '2')) {
            return false;
        }
        $rule = $scope['rules'][$category] ?? [];
        $code = (string) $row['drugcode'];
        return match ($rule['mode'] ?? 'all') {
            'include' => in_array($code, $rule['include'], true),
            'exclude' => !in_array($code, $rule['exclude'], true),
            default => true,
        };
    }

    public static function fromInput(array $input, array $catalog, array $previous): array
    {
        $byCategory = [];
        foreach ($catalog as $row) {
            $byCategory[self::category($row)][] = (string) $row['drugcode'];
        }
        $status = $input['status'] ?? null;
        if (!in_array($status, ['all', 'active', 'inactive'], true) || !array_key_exists('categories', $input)
            || ($input['categories'] !== null && !is_array($input['categories'])) || !is_array($input['rules'] ?? null)) {
            throw new RuntimeException('ขอบเขตที่ส่งมาไม่ถูกต้อง');
        }
        $categories = $input['categories'];
        if ($categories !== null && array_filter($categories, static fn ($code) =>
            !is_string($code) || !array_key_exists($code, $byCategory))) {
            throw new RuntimeException('พบหมวดหมู่ที่ไม่มีในฐานข้อมูลปัจจุบัน');
        }
        $rules = [];
        foreach ($input['rules'] as $category => $rule) {
            if (!is_array($rule) || !in_array($rule['mode'] ?? '', ['all', 'include', 'exclude'], true)) {
                throw new RuntimeException('รูปแบบกฎหมวดหมู่ไม่ถูกต้อง');
            }
            $rules[$category] = ['mode' => $rule['mode']];
            foreach (['include', 'exclude'] as $mode) {
                $allowed = array_merge($byCategory[$category] ?? [], $previous['rules'][$category][$mode] ?? []);
                $codes = $rule[$mode] ?? [];
                if (!is_array($codes) || array_filter($codes, static fn ($code) => !is_string($code) || !in_array($code, $allowed, true))) {
                    throw new RuntimeException('มีรหัสรายการที่ไม่ได้อยู่ในหมวดหมู่');
                }
                $rules[$category][$mode] = array_values(array_unique($codes));
            }
            $rules[$category]['known'] = $byCategory[$category] ?? [];
        }
        return ['categories' => $categories, 'status' => $status, 'rules' => $rules];
    }
}
