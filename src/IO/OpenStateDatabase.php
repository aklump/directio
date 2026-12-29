<?php
// SPDX-License-Identifier: BSD-3-Clause

declare(strict_types=1);

namespace AKlump\Directio\IO;

use PDO;
use Throwable;

/**
 * Opens a state database, making sure its task_state table is current.
 *
 * The table is created when missing. A "redo" column, left by versions that
 * saved a redo date, is dropped.
 */
final class OpenStateDatabase {

  private const COLUMNS = "(
      id TEXT PRIMARY KEY,
      completed TEXT NOT NULL DEFAULT '',
      env TEXT NOT NULL DEFAULT '',
      user TEXT NOT NULL DEFAULT ''
    )";

  /**
   * @param string $path The path to the SQLite file; created if missing.
   *
   * @return \PDO A connection that throws on errors.
   */
  public function __invoke(string $path): PDO {
    $pdo = new PDO('sqlite:' . $path);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('CREATE TABLE IF NOT EXISTS task_state ' . self::COLUMNS);
    if ($this->hasRedoColumn($pdo)) {
      $this->dropRedoColumn($pdo);
    }

    return $pdo;
  }

  /**
   * @param \PDO $pdo
   *
   * @return bool TRUE if the task_state table still has the "redo" column.
   */
  private function hasRedoColumn(PDO $pdo): bool {
    $columns = $pdo->query('PRAGMA table_info(task_state)')->fetchAll(PDO::FETCH_COLUMN, 1);

    return in_array('redo', $columns, TRUE);
  }

  /**
   * Rebuilds the table without the column, in one transaction.
   *
   * "ALTER TABLE … DROP COLUMN" needs SQLite 3.35, which PHP may not have.
   *
   * @param \PDO $pdo
   *
   * @return void
   */
  private function dropRedoColumn(PDO $pdo): void {
    // IMMEDIATE takes the write lock now, so no other process can migrate or
    // save a completion between the check and the copy.
    $pdo->exec('BEGIN IMMEDIATE');
    try {
      if ($this->hasRedoColumn($pdo)) {
        $pdo->exec('CREATE TABLE task_state_new ' . self::COLUMNS);
        $pdo->exec('INSERT INTO task_state_new (id, completed, env, user) SELECT id, completed, env, user FROM task_state');
        $pdo->exec('DROP TABLE task_state');
        $pdo->exec('ALTER TABLE task_state_new RENAME TO task_state');
      }
      $pdo->exec('COMMIT');
    }
    catch (Throwable $exception) {
      $pdo->exec('ROLLBACK');
      throw $exception;
    }
  }

}
