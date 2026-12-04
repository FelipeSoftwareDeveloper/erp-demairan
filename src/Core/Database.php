<?php

declare(strict_types=1);

namespace App\Core;

use InvalidArgumentException;
use PDO;
use PDOStatement;
use Throwable;

/**
 * Thin PDO wrapper. Every value goes through prepared statements; identifiers
 * (table and column names) only come from code and are checked against a whitelist pattern.
 */
final class Database
{
    private PDO $pdo;
    private string $driver;
    private int $txDepth = 0;
    /** @var array<string, int> */
    private array $lastIds = [];

    /** @param array<string, string> $config */
    public function __construct(array $config)
    {
        $this->driver = $config['driver'];
        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ];

        switch ($this->driver) {
            case 'mysql':
                $dsn = sprintf(
                    'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
                    $config['host'],
                    $config['port'] ?: '3306',
                    $config['name']
                );
                $this->pdo = new PDO($dsn, $config['user'], $config['pass'], $options);
                $this->pdo->exec("SET SESSION sql_mode = 'STRICT_ALL_TABLES,NO_ZERO_DATE,NO_ZERO_IN_DATE,ERROR_FOR_DIVISION_BY_ZERO'");
                break;
            case 'pgsql':
                $dsn = sprintf(
                    'pgsql:host=%s;port=%s;dbname=%s',
                    $config['host'],
                    $config['port'] ?: '5432',
                    $config['name']
                );
                $this->pdo = new PDO($dsn, $config['user'], $config['pass'], $options);
                $this->pdo->exec("SET client_encoding TO 'UTF8'");
                break;
            case 'sqlite':
                $path = $config['path'];
                if (!preg_match('~^([a-zA-Z]:)?[\\\\/]~', $path)) {
                    $path = BASE_PATH . '/' . $path;
                }
                $this->pdo = new PDO('sqlite:' . $path, null, null, $options);
                $this->pdo->exec('PRAGMA foreign_keys = ON');
                break;
            default:
                throw new InvalidArgumentException("Unsupported DB driver [{$this->driver}].");
        }
    }

    public function driver(): string
    {
        return $this->driver;
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    /** @param array<int|string, mixed> $params */
    public function run(string $sql, array $params = []): PDOStatement
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute($params);
        return $statement;
    }

    /** @return list<array<string, mixed>> */
    public function all(string $sql, array $params = []): array
    {
        return $this->run($sql, $params)->fetchAll();
    }

    /** @return array<string, mixed>|null */
    public function one(string $sql, array $params = []): ?array
    {
        $row = $this->run($sql, $params)->fetch();
        return $row === false ? null : $row;
    }

    public function value(string $sql, array $params = []): mixed
    {
        $value = $this->run($sql, $params)->fetchColumn();
        return $value === false ? null : $value;
    }

    /** @return array<int|string, mixed> key => value pairs from the first two columns */
    public function pairs(string $sql, array $params = []): array
    {
        return $this->run($sql, $params)->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    /** @param array<string, mixed> $data */
    public function insert(string $table, array $data): int
    {
        $this->assertIdentifier($table);
        $columns = array_keys($data);
        array_walk($columns, fn (string $c) => $this->assertIdentifier($c));

        $sql = sprintf(
            'INSERT INTO %s (%s) VALUES (%s)',
            $table,
            implode(', ', $columns),
            implode(', ', array_fill(0, count($columns), '?'))
        );

        if ($this->driver === 'pgsql') {
            $id = (int) $this->run($sql . ' RETURNING id', array_values($data))->fetchColumn();
        } else {
            $this->run($sql, array_values($data));
            $id = (int) $this->pdo->lastInsertId();
        }
        $this->lastIds[$table] = $id;
        return $id;
    }

    /** Last id inserted into $table during this request (used by the MCP bridge to report created records). */
    public function lastInsertedId(string $table): ?int
    {
        return $this->lastIds[$table] ?? null;
    }

    public function forgetInsertedIds(): void
    {
        $this->lastIds = [];
    }

    /** @param array<string, mixed> $data */
    public function update(string $table, array $data, string $where, array $params = []): int
    {
        $this->assertIdentifier($table);
        $sets = [];
        foreach (array_keys($data) as $column) {
            $this->assertIdentifier($column);
            $sets[] = "$column = ?";
        }
        $sql = sprintf('UPDATE %s SET %s WHERE %s', $table, implode(', ', $sets), $where);
        return $this->run($sql, [...array_values($data), ...$params])->rowCount();
    }

    public function delete(string $table, string $where, array $params = []): int
    {
        $this->assertIdentifier($table);
        return $this->run("DELETE FROM $table WHERE $where", $params)->rowCount();
    }

    /** @return array<string, mixed>|null */
    public function find(string $table, int $id): ?array
    {
        $this->assertIdentifier($table);
        return $this->one("SELECT * FROM $table WHERE id = ?", [$id]);
    }

    /**
     * Runs $sql (without ORDER BY / LIMIT) with pagination.
     *
     * @return array{rows: list<array<string, mixed>>, total: int, page: int, pages: int, per: int}
     */
    public function paginate(string $sql, array $params, string $orderBy, int $page, int $perPage = 20): array
    {
        $total = (int) $this->value("SELECT COUNT(*) FROM ($sql) paged", $params);
        $pages = max(1, (int) ceil($total / $perPage));
        $page = min(max(1, $page), $pages);
        $offset = ($page - 1) * $perPage;
        $rows = $this->all("$sql ORDER BY $orderBy LIMIT " . (int) $perPage . ' OFFSET ' . (int) $offset, $params);

        return ['rows' => $rows, 'total' => $total, 'page' => $page, 'pages' => $pages, 'per' => $perPage];
    }

    /** Case-insensitive LIKE that behaves the same on MySQL, PostgreSQL and SQLite. */
    public function like(string $column): string
    {
        return "LOWER($column) LIKE ?";
    }

    /**
     * @template T
     * @param callable(Database): T $callback
     * @return T
     */
    public function transaction(callable $callback): mixed
    {
        if ($this->txDepth === 0) {
            $this->pdo->beginTransaction();
        }
        $this->txDepth++;
        try {
            $result = $callback($this);
            $this->txDepth--;
            if ($this->txDepth === 0) {
                $this->pdo->commit();
            }
            return $result;
        } catch (Throwable $e) {
            $this->txDepth = 0;
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function exec(string $sql): void
    {
        $this->pdo->exec($sql);
    }

    private function assertIdentifier(string $name): void
    {
        if (!preg_match('/^[a-z_][a-z0-9_]*$/', $name)) {
            throw new InvalidArgumentException("Invalid SQL identifier [$name].");
        }
    }
}
