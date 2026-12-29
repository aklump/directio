<?php
// SPDX-License-Identifier: BSD-3-Clause

namespace AKlump\Directio\IO;

use AKlump\Directio\Model\TaskStateInterface;
use PDO;
use RuntimeException;

class WriteState {

  private array $pdos = [];

  /**
   * @param string $path
   * @param \AKlump\Directio\Model\TaskStateInterface[] $state
   *
   * @return void
   *
   * @throws \RuntimeException If the file can't be written.
   *
   */
  public function __invoke(string $path, array $state): void {
    $this->writeMany($path, $state);
  }

  public function writeOne(string $path, TaskStateInterface $state): void {
    $pdo = $this->getPdo($path);
    $sql = "INSERT INTO task_state (id, completed, env, user)
            VALUES (:id, :completed, :env, :user)
            ON CONFLICT(id) DO UPDATE SET
              completed = excluded.completed,
              env = excluded.env,
              user = excluded.user";
    $stmt = $pdo->prepare($sql);
    try {
      $stmt->execute([
        'id' => $state->getId(),
        'completed' => $state->getCompleted(),
        'env' => $state->getEnv(),
        'user' => $state->getUser(),
      ]);
    }
    catch (\Exception $e) {
      throw new RuntimeException(sprintf('Failed to write to "%s": %s', $path, $e->getMessage()), 0, $e);
    }
  }

  public function writeMany(string $path, array $state): void {
    $pdo = $this->getPdo($path);
    $pdo->beginTransaction();
    try {
      foreach ($state as $item) {
        $this->writeOne($path, $item);
      }
      $pdo->commit();
    }
    catch (\Exception $e) {
      $pdo->rollBack();
      throw new RuntimeException(sprintf('Failed to write to "%s": %s', $path, $e->getMessage()), 0, $e);
    }
  }

  private function getPdo(string $path): PDO {
    if (!isset($this->pdos[$path])) {
      $this->pdos[$path] = (new OpenStateDatabase())($path);
    }

    return $this->pdos[$path];
  }

}
