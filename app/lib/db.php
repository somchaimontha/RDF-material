<?php
declare(strict_types=1);

// MySQL/MariaDB layer (managed from Plesk's phpMyAdmin). Each Google Sheet
// becomes one table whose columns are exactly the sheet's headers, stored as
// text — values come back identical to what Sheets' getDisplayValues() gave
// the frontend before, so index.html needs no changes beyond API_URL.
// The `id` primary key replaces the sheet row number (`_rowIndex`).

function db_connect(array $c): PDO
{
    $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $c['host'], (int)($c['port'] ?? 3306), $c['name']);
    $pdo = new PDO($dsn, $c['user'], $c['pass'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $pdo->exec("SET time_zone = '+07:00'");
    return $pdo;
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) $pdo = db_connect(app_config()['db']);
    return $pdo;
}

function q(string $sql, array $params = []): PDOStatement
{
    $st = db()->prepare($sql);
    $st->execute($params);
    return $st;
}

function qi(string $identifier): string
{
    return '`' . str_replace('`', '``', $identifier) . '`';
}

// Indexed columns need a bounded length; everything else is TEXT.
const INDEXED_COLUMNS = [
    'assets' => ['inventoryId'],
    'history' => ['inventoryId'],
    'staff' => ['username', 'email'],
    'funding_sources' => ['name'],
    'location_options' => ['name'],
    'login_history' => ['username'],
];

function schema_sql(): array
{
    $sql = [];
    foreach (DATA_TABLES as [$table, $headers]) {
        $cols = ['`id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY'];
        $idx = INDEXED_COLUMNS[$table] ?? [];
        foreach ($headers as $h) {
            $cols[] = qi($h) . (in_array($h, $idx, true) ? " VARCHAR(191) NOT NULL DEFAULT ''" : ' TEXT NULL');
        }
        foreach ($idx as $h) $cols[] = 'KEY ' . qi('idx_' . $h) . ' (' . qi($h) . ')';
        $sql[] = 'CREATE TABLE IF NOT EXISTS ' . qi($table) . " (\n  " . implode(",\n  ", $cols) . "\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
    }
    $sql[] = "CREATE TABLE IF NOT EXISTS `sessions` (
  `token` CHAR(36) NOT NULL PRIMARY KEY,
  `payload` TEXT NOT NULL,
  `expires_at` INT UNSIGNED NOT NULL,
  KEY `idx_expires` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
    $sql[] = "CREATE TABLE IF NOT EXISTS `kv_cache` (
  `k` VARCHAR(191) NOT NULL PRIMARY KEY,
  `v` TEXT NOT NULL,
  `expires_at` INT UNSIGNED NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
    $sql[] = "CREATE TABLE IF NOT EXISTS `settings` (
  `k` VARCHAR(191) NOT NULL PRIMARY KEY,
  `v` TEXT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
    return $sql;
}

function create_schema(PDO $pdo): void
{
    foreach (schema_sql() as $sql) $pdo->exec($sql);
}

// Row from a data table -> object keyed by headers, '' for NULL (like display values).
function row_values(array $row, array $headers): array
{
    $obj = [];
    foreach ($headers as $h) $obj[$h] = isset($row[$h]) ? (string)$row[$h] : '';
    return $obj;
}

function insert_row(string $table, array $values): int
{
    $cols = array_keys($values);
    $sql = 'INSERT INTO ' . qi($table) . ' (' . implode(',', array_map('qi', $cols)) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')';
    q($sql, array_map(function ($v) { return $v === null ? null : (string)$v; }, array_values($values)));
    return (int)db()->lastInsertId();
}

function update_row(string $table, int $id, array $values): void
{
    if (!$values) return;
    $sets = [];
    foreach (array_keys($values) as $c) $sets[] = qi($c) . ' = ?';
    $params = array_map(function ($v) { return $v === null ? null : (string)$v; }, array_values($values));
    $params[] = $id;
    q('UPDATE ' . qi($table) . ' SET ' . implode(', ', $sets) . ' WHERE `id` = ?', $params);
}

// ----- CacheService replacement (rate limiting) -----
function cache_get(string $k): ?string
{
    $row = q('SELECT `v` FROM `kv_cache` WHERE `k` = ? AND `expires_at` > ?', [$k, time()])->fetch();
    return $row ? (string)$row['v'] : null;
}

function cache_put(string $k, string $v, int $ttl): void
{
    q('REPLACE INTO `kv_cache` (`k`, `v`, `expires_at`) VALUES (?, ?, ?)', [$k, $v, time() + $ttl]);
}

function cache_remove(string $k): void
{
    q('DELETE FROM `kv_cache` WHERE `k` = ?', [$k]);
}

// ----- PropertiesService replacement -----
function setting_get(string $k, string $default = ''): string
{
    $row = q('SELECT `v` FROM `settings` WHERE `k` = ?', [$k])->fetch();
    return $row ? (string)$row['v'] : $default;
}

function setting_set(string $k, string $v): void
{
    q('REPLACE INTO `settings` (`k`, `v`) VALUES (?, ?)', [$k, $v]);
}

// LockService replacement — a named MySQL lock held for the callback.
function with_lock(string $name, callable $fn)
{
    $got = q('SELECT GET_LOCK(?, 30) AS l', [$name])->fetch();
    if (!$got || (int)$got['l'] !== 1) throw new ApiError('ระบบกำลังทำงานอยู่ ลองใหม่อีกครั้ง');
    try {
        return $fn();
    } finally {
        q('SELECT RELEASE_LOCK(?)', [$name]);
    }
}
