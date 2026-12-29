<?php
// SPDX-License-Identifier: BSD-3-Clause

declare(strict_types=1);

namespace AKlump\Directio\Tests\IO;

use AKlump\Directio\IO\OpenStateDatabase;
use AKlump\Directio\IO\ReadState;
use AKlump\Directio\IO\WriteState;
use AKlump\Directio\Model\TaskState;
use AKlump\Directio\Tests\TestingTraits\TestWithFilesTrait;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * @covers \AKlump\Directio\IO\OpenStateDatabase
 * @uses \AKlump\Directio\IO\ReadState
 * @uses \AKlump\Directio\IO\WriteState
 * @uses \AKlump\Directio\Model\TaskState
 */
class OpenStateDatabaseTest extends TestCase {

  use TestWithFilesTrait;

  private const COLUMNS = ['id', 'completed', 'env', 'user'];

  protected function tearDown(): void {
    $this->deleteAllTestFiles();
  }

  public function testNewDatabaseHasNoRedoColumn(): void {
    $path = $this->getTestFilePath('new.sqlite', TRUE);
    $this->assertSame(self::COLUMNS, $this->columns((new OpenStateDatabase())($path)));
  }

  public function testRedoColumnIsDroppedAndEverythingElseIsKept(): void {
    $path = $this->createLegacyDatabase();
    $pdo = (new OpenStateDatabase())($path);

    $this->assertSame(self::COLUMNS, $this->columns($pdo));
    $this->assertSame([
      ['id' => 'bar', 'completed' => '', 'env' => '', 'user' => ''],
      ['id' => 'foo', 'completed' => '2025-01-01', 'env' => 'mac', 'user' => 'me'],
    ], $pdo->query('SELECT * FROM task_state ORDER BY id')->fetchAll(PDO::FETCH_ASSOC));
    $this->assertSame('kept', $pdo->query('SELECT value FROM run_context')->fetchColumn());
    $this->assertSame(['run_context', 'task_state'], $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' ORDER BY name")
      ->fetchAll(PDO::FETCH_COLUMN));
  }

  public function testOpeningAgainChangesNothing(): void {
    $path = $this->createLegacyDatabase();
    (new OpenStateDatabase())($path);
    $before = md5_file($path);
    (new OpenStateDatabase())($path);
    $this->assertSame($before, md5_file($path));
  }

  public function testIdStaysUniqueAfterTheDrop(): void {
    $path = $this->createLegacyDatabase();
    (new WriteState())->writeOne($path, (new TaskState())->setId('foo')->setCompleted('2025-02-01'));
    $this->assertCount(2, (new ReadState())($path));
    $this->assertSame('2025-02-01', (new ReadState())->readById($path, 'foo')->getCompleted());
  }

  public function testReadingAloneDropsTheColumn(): void {
    $path = $this->createLegacyDatabase();
    (new ReadState())($path);
    $this->assertSame(self::COLUMNS, $this->columns(new PDO('sqlite:' . $path)));
  }

  /**
   * Creates a database as directio made it when it still saved redo dates.
   *
   * @return string The path to the database.
   */
  private function createLegacyDatabase(): string {
    $path = $this->getTestFilePath('legacy.sqlite', TRUE);
    $pdo = new PDO('sqlite:' . $path);
    $pdo->exec("CREATE TABLE task_state (id TEXT PRIMARY KEY, completed TEXT NOT NULL DEFAULT '', redo TEXT NOT NULL DEFAULT '', env TEXT NOT NULL DEFAULT '', user TEXT NOT NULL DEFAULT '')");
    $pdo->exec("INSERT INTO task_state VALUES ('foo', '2025-01-01', '2025-01-02', 'mac', 'me'), ('bar', '', '', '', '')");
    $pdo->exec('CREATE TABLE run_context ("key" TEXT PRIMARY KEY, "value" BLOB)');
    $pdo->exec("INSERT INTO run_context VALUES ('a', 'kept')");

    return $path;
  }

  /**
   * @param \PDO $pdo
   *
   * @return string[] The column names of the task_state table.
   */
  private function columns(PDO $pdo): array {
    return $pdo->query('PRAGMA table_info(task_state)')->fetchAll(PDO::FETCH_COLUMN, 1);
  }

}
