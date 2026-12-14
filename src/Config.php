<?php

declare(strict_types=1);

final class Config
{
    private const CONFIG_FILE = __DIR__ . '/../config/config.json';

    public static function load(): array
    {
        $defaults = [
            'host' => 'localhost',
            'database' => 'jhcisdb',
            'username' => '',
            'password' => '',
            'port' => 3333,
            'charset' => 'utf8',
            'expected_pcucode' => '',
        ];

        if (!is_file(self::CONFIG_FILE)) {
            return $defaults;
        }

        $decoded = json_decode((string) file_get_contents(self::CONFIG_FILE), true);

        return is_array($decoded) ? array_merge($defaults, $decoded) : $defaults;
    }

    public static function save(array $input): void
    {
        $expected = trim((string) ($input['expected_pcucode'] ?? ''));
        if ($expected !== '' && !preg_match('/^[0-9]{5}$/D', $expected)) {
            throw new RuntimeException('PCUCODE ต้องเป็นตัวเลข 5 หลัก รวมเลขศูนย์นำหน้า');
        }
        $config = [
            'host' => trim((string) ($input['host'] ?? 'localhost')),
            'database' => trim((string) ($input['database'] ?? 'jhcisdb')),
            'username' => trim((string) ($input['username'] ?? '')),
            'password' => (string) ($input['password'] ?? '') !== '' ? (string) $input['password'] : (string) self::load()['password'],
            'port' => (int) ($input['port'] ?? 3333),
            'charset' => 'utf8',
            'expected_pcucode' => $expected,
        ];

        file_put_contents(
            self::CONFIG_FILE,
            json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)
        );
    }
}
