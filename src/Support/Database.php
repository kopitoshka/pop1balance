<?php

declare(strict_types=1);

namespace P1Bot\Support;

use PDO;
use PDOStatement;
use Throwable;

/**
	Thin PDO wrapper: prepared queries plus nestable transactions.
	Repositories use only portable SQL so tests can run on SQLite.
*/
class Database {
	protected int $depth = 0;

	/**
		Number of INSERT/UPDATE/DELETE statements run so far, per table (lower case).

		@var array<string, int>
	*/
	protected array $writes = [];

	public function __construct(protected PDO $pdo) {
		$this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
		$this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
		$this->pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
		$this->pdo->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, false);
		if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
			$this->pdo->exec('PRAGMA foreign_keys = ON');
		}
	}

	/**
		@param array{dsn: string, user: string, password: string} $config
	*/
	public static function fromConfig(array $config): self {
		return new self(new PDO($config['dsn'], $config['user'], $config['password']));
	}

	public function pdo(): PDO {
		return $this->pdo;
	}

	/**
		@param array<string, scalar|null> $params
	*/
	public function run(string $sql, array $params = []): PDOStatement {
		self::assertUniqueNamedPlaceholders($sql);
		$stmt = $this->pdo->prepare($sql);
		$stmt->execute($params);
		$this->noteWrite($sql);
		return $stmt;
	}

	protected function noteWrite(string $sql): void {
		if (preg_match('/^\s*(?:INSERT\s+(?:IGNORE\s+)?INTO|REPLACE\s+INTO|UPDATE|DELETE\s+FROM)\s+`?(\w+)/i', $sql, $m) === 1) {
			$table = strtolower($m[1]);
			$this->writes[$table] = ($this->writes[$table] ?? 0) + 1;
		}
	}

	/**
		How many writes the given tables got through this connection. Two equal readings mean
		nothing changed in between, so callers can skip work that depends on those tables.

		@param list<string> $tables
	*/
	public function writeCount(array $tables): int {
		$total = 0;
		foreach ($tables as $table) {
			$total += $this->writes[strtolower($table)] ?? 0;
		}
		return $total;
	}

	/**
		Native PDO MySQL prepares (ATTR_EMULATE_PREPARES=false) reject a named placeholder
		used more than once in one statement (HY093). SQLite is lenient — catch it here.
	*/
	public static function assertUniqueNamedPlaceholders(string $sql): void {
		if (!preg_match_all('/:([a-zA-Z_][a-zA-Z0-9_]*)/', $sql, $m)) {
			return;
		}
		$seen = [];
		foreach ($m[1] as $name) {
			if (isset($seen[$name])) {
				throw new \InvalidArgumentException(
					'Duplicate named placeholder :' . $name . ' in SQL (MySQL native prepares forbid reuse)',
				);
			}
			$seen[$name] = true;
		}
	}

	/**
		@return list<string> placeholder names in order of appearance (may contain duplicates)
	*/
	public static function namedPlaceholders(string $sql): array {
		preg_match_all('/:([a-zA-Z_][a-zA-Z0-9_]*)/', $sql, $m);
		return $m[1];
	}

	/**
		@param array<string, scalar|null> $params
		@return array<string, mixed>|null
	*/
	public function fetchOne(string $sql, array $params = []): ?array {
		$row = $this->run($sql, $params)->fetch();
		return $row === false ? null : $row;
	}

	/**
		@param array<string, scalar|null> $params
		@return list<array<string, mixed>>
	*/
	public function fetchAll(string $sql, array $params = []): array {
		return $this->run($sql, $params)->fetchAll();
	}

	/**
		@param array<string, scalar|null> $params
	*/
	public function fetchValue(string $sql, array $params = []): mixed {
		$value = $this->run($sql, $params)->fetchColumn();
		return $value === false ? null : $value;
	}

	/**
		@param array<string, scalar|null> $params
	*/
	public function insert(string $sql, array $params = []): int {
		$this->run($sql, $params);
		return (int) $this->pdo->lastInsertId();
	}

	/**
		Runs $fn inside a transaction. Nested calls join the outer transaction.

		@template T
		@param callable(): T $fn
		@return T
	*/
	public function transactional(callable $fn): mixed {
		if ($this->depth === 0) {
			$this->pdo->beginTransaction();
		}
		$this->depth++;
		try {
			$result = $fn();
			$this->depth--;
			if ($this->depth === 0) {
				$this->pdo->commit();
			}
			return $result;
		} catch (Throwable $e) {
			$this->depth--;
			if ($this->depth === 0 && $this->pdo->inTransaction()) {
				$this->pdo->rollBack();
			}
			throw $e;
		}
	}
}
