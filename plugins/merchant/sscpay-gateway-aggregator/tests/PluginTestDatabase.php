<?php
/** WordPress SQL adapter for isolated plugin tests, using in-memory SQLite. */
final class PluginTestDatabase
{
    public $prefix = 'test_';
    public $last_error = '';
    public $insert_id;
    public $pdo;
    public $tableEngines = [];
    public function __construct(array $schema)
    {
        $this->pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->pdo->sqliteCreateFunction('UTC_TIMESTAMP', static function () { return gmdate('Y-m-d H:i:s'); });
        $this->pdo->sqliteCreateFunction('GET_LOCK', static function () { return 1; }, 2);
        $this->pdo->sqliteCreateFunction('RELEASE_LOCK', static function () { return 1; }, 1);
        foreach ($schema as $suffix => $columns) { $this->pdo->exec("CREATE TABLE test_{$suffix} ({$columns})"); }
    }
    public function prepare($sql, ...$args)
    {
        return preg_replace_callback('/%[sd]/', function () use (&$args) { return $this->pdo->quote((string) array_shift($args)); }, $sql);
    }
    public function query($sql)
    {
        if ($sql === 'START TRANSACTION') { return $this->pdo->beginTransaction(); }
        if ($sql === 'COMMIT') { return $this->pdo->commit(); }
        if ($sql === 'ROLLBACK') { return $this->pdo->rollBack(); }
        if (strpos($sql, 'ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)') !== false) {
            $sql = str_replace('ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)', 'ON CONFLICT(receipt_key) DO UPDATE SET receipt_key=excluded.receipt_key RETURNING id', $sql);
            $this->insert_id = $this->pdo->query($sql)->fetchColumn();
            return 1;
        }
        $sql = str_replace('INSERT IGNORE INTO ', 'INSERT OR IGNORE INTO ', $sql);
        $sql = str_replace('ON DUPLICATE KEY UPDATE ref_hash = VALUES(ref_hash)', 'ON CONFLICT(ref_hash) DO NOTHING', $sql);
        $sql = str_replace('ON DUPLICATE KEY UPDATE id=id', 'ON CONFLICT DO NOTHING', $sql);
        return $this->pdo->exec(preg_replace('/DATE_ADD\(UTC_TIMESTAMP\(\),\s*INTERVAL ([0-9]+) MINUTE\)/', "datetime('now','+$1 minutes')", $sql));
    }
    public function get_col($sql) { return $this->pdo->query($sql)->fetchAll(PDO::FETCH_COLUMN); }
    public function get_row($sql, $format)
    {
        if (preg_match("/^SHOW TABLE STATUS WHERE Name = '(\w+)'$/", $sql, $match)) {
            return ['Engine' => $this->tableEngines[$match[1]] ?? 'InnoDB'];
        }
        return $this->pdo->query(str_replace(' FOR UPDATE', '', $sql))->fetch(PDO::FETCH_ASSOC) ?: null;
    }
    public function get_results($sql, $format) { return $this->pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC); }
    public function get_var($sql)
    {
        $value = $this->pdo->query(str_replace(' FOR UPDATE', '', $sql))->fetchColumn();
        return $value === false ? null : $value;
    }
    public function insert($table, array $data, $format = null)
    {
        $sql = 'INSERT INTO ' . $table . ' (' . implode(',', array_keys($data)) . ') VALUES (' . implode(',', array_fill(0, count($data), '?')) . ')';
        $this->pdo->prepare($sql)->execute(array_values($data));
        $this->insert_id = (int) $this->pdo->lastInsertId();
        return 1;
    }
    public function update($table, $values, $where)
    {
        $pairs = static function ($keys, $separator) { return implode($separator, array_map(static function ($key) { return $key . '=?'; }, $keys)); };
        $query = $this->pdo->prepare('UPDATE ' . $table . ' SET ' . $pairs(array_keys($values), ',') . ' WHERE ' . $pairs(array_keys($where), ' AND '));
        $query->execute(array_merge(array_values($values), array_values($where)));
        return $query->rowCount();
    }
}
