<?php

declare(strict_types=1);

final class Database
{
    public static function connect(array $config): PDO
    {
        if (!preg_match('/^[a-zA-Z0-9_.:-]+$/D', (string) $config['host'])
            || !preg_match('/^[a-zA-Z0-9_-]+$/D', (string) $config['database'])
            || !in_array($config['charset'] ?? 'utf8', ['utf8', 'utf8mb4'], true)
            || (int) $config['port'] < 1 || (int) $config['port'] > 65535) {
            throw new RuntimeException('ปลายทางฐานข้อมูลไม่ถูกต้อง');
        }
        $developmentPassword = getenv('TMT_DEV_DB_PASSWORD');
        if ($developmentPassword !== false && (
            [$config['host'], (int) $config['port'], $config['database'], $config['username'], $config['password']]
                !== ['localhost', 3333, 'jhcisdb', 'root', $developmentPassword]
            || gethostbyname('localhost') !== '127.0.0.1'
        )) {
            throw new RuntimeException('การพัฒนานี้อนุญาตเฉพาะฐาน JHCIS ในเครื่อง');
        }
        $charset = (string) ($config['charset'] ?? 'utf8');
        $collation = $charset === 'utf8' ? 'utf8_general_ci' : null;

        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=%s',
            $config['host'],
            (int) $config['port'],
            $config['database'],
            $charset
        );

        $pdo = new PDO($dsn, $config['username'], $config['password'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);

        if ($collation !== null) {
            $pdo->exec("SET NAMES {$charset} COLLATE {$collation}");
        }

        return $pdo;
    }
}
