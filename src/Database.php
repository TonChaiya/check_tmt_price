<?php

declare(strict_types=1);

final class Database
{
    public static function connect(array $config): PDO
    {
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
