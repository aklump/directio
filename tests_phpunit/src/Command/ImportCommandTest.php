<?php

namespace AKlump\Directio\Tests\Command;

use AKlump\Directio\Command\ImportCommand;
use AKlump\Directio\IO\InitializeDirectory;
use AKlump\Directio\Tests\TestingTraits\TestWithFilesTrait;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * @covers \AKlump\Directio\Command\ImportCommand
 * @covers \AKlump\Directio\IO\InitializeDirectory
 *
 * @uses \AKlump\Directio\Config\Names
 * @uses \AKlump\Directio\Config\SpecialAttributes
 * @uses \AKlump\Directio\Helper\ApplyStateToDocument
 * @uses \AKlump\Directio\IO\GetCacheDirectory
 * @uses \AKlump\Directio\IO\GetDirectioRoot
 * @uses \AKlump\Directio\IO\GetLogsDirectory
 * @uses \AKlump\Directio\IO\GetResultFilename
 * @uses \AKlump\Directio\IO\GetShortPath
 * @uses \AKlump\Directio\IO\ReadDocument
 * @uses \AKlump\Directio\IO\ReadState
 * @uses \AKlump\Directio\IO\OpenStateDatabase
 * @uses \AKlump\Directio\IO\WriteDocument
 * @uses \AKlump\Directio\Model\Document
 * @uses \AKlump\Directio\Model\Heading
 * @uses \AKlump\Directio\Model\Task
 * @uses \AKlump\Directio\TextProcessor\HasLegacyMarkup
 * @uses \AKlump\Directio\TextProcessor\ParseAttributes
 * @uses \AKlump\Directio\TextProcessor\ParseTasks
 * @uses \AKlump\Directio\TextProcessor\ScanHeadings
 * @uses \AKlump\Directio\TextProcessor\ScanLines
 * @uses \AKlump\Directio\TextProcessor\ValidateTaskSyntax
 */
class ImportCommandTest extends TestCase {

  use TestWithFilesTrait;

  private string $projectRoot;

  protected function setUp(): void {
    $this->projectRoot = $this->getTestFilePath('project/', TRUE);
    (new InitializeDirectory())($this->projectRoot);
    chdir($this->projectRoot);
  }

  protected function tearDown(): void {
    $this->deleteAllTestFiles();
  }

  public function testImportSingleFixtureSucceeds() {
    $fixturePath = $this->getTestFilePath('SourceFixture.php');
    $content = <<<'EOD'
<?php
namespace AKlump\Directio\Fixture;
use AKlump\FixtureFramework\Fixture;
#[Fixture(id: 'test_fixture')]
class SourceFixture {}
EOD;
    file_put_contents($fixturePath, $content);

    $commandTester = $this->executeCommand(['source document' => $fixturePath]);

    $this->assertStringContainsString('Fixture imported to ./.directio/src/Fixture/SourceFixture.php', $commandTester->getDisplay());
    $this->assertFileExists($this->projectRoot . '/.directio/src/Fixture/SourceFixture.php');
  }

  public function testImportSingleFixtureOverwritePrompt() {
    $fixturePath = $this->getTestFilePath('SourceFixture.php');
    $content = <<<'EOD'
<?php
namespace AKlump\Directio\Fixture;
use AKlump\FixtureFramework\Fixture;
#[Fixture(id: 'test_fixture')]
class SourceFixture {}
EOD;
    file_put_contents($fixturePath, $content);

    // First import
    $this->executeCommand(['source document' => $fixturePath]);
    $this->assertFileExists($this->projectRoot . '/.directio/src/Fixture/SourceFixture.php');

    // Second import, answer No
    file_put_contents($fixturePath, $content . "\n// Changed");
    $commandTester = $this->executeCommand(['source document' => $fixturePath], ['no']);
    $display = $commandTester->getDisplay();
    $this->assertStringContainsString('--- existing', $display);
    $this->assertStringContainsString('+++ incoming', $display);
    $this->assertStringContainsString('+// Changed', $display);
    $this->assertLessThan(strpos($display, 'Fixture "SourceFixture.php" already exists. Overwrite?'), strpos($display, '+// Changed'));
    // In this case it returns Command::FAILURE because importFixture returns FALSE
    $this->assertEquals(1, $commandTester->getStatusCode());

    // Third import, answer Yes
    $commandTester = $this->executeCommand(['source document' => $fixturePath], ['yes']);
    $this->assertStringContainsString('Fixture imported', $commandTester->getDisplay());
    $this->assertEquals(0, $commandTester->getStatusCode());
  }

  public function testImportSingleDocumentOverwritePrompt() {
    $docPath = $this->getTestFilePath('project/document.md');
    $content = '## My Tasks' . PHP_EOL . '### Do Something {#task1}' . PHP_EOL . 'Do something';
    file_put_contents($docPath, $content);

    // First import
    $this->executeCommand(['source document' => $docPath]);

    // Modify content so we don't trigger ID collision if it was being checked too early
    // (though in this test it is checking against the file about to be overwritten)
    $content2 = '## My Tasks 2' . PHP_EOL . '### Do Something Else {#task2}' . PHP_EOL . 'Do something else';
    file_put_contents($docPath, $content2);

    // Second import, answer No
    $commandTester = $this->executeCommand(['source document' => $docPath], ['no']);
    $this->assertStringContainsString('already exists. Overwrite?', $commandTester->getDisplay());
    $this->assertEquals(1, $commandTester->getStatusCode());

    // Third import, answer Yes
    $commandTester = $this->executeCommand(['source document' => $docPath], ['yes']);
    $this->assertStringContainsString('File imported', $commandTester->getDisplay());
    $this->assertEquals(0, $commandTester->getStatusCode());
  }

  public function testImportSingleFixtureWithWrongNamespaceDoesNotImportAsFixture() {
    $fixturePath = $this->getTestFilePath('WrongNamespaceFixture.php');
    $content = <<<'EOD'
<?php
namespace Wrong\Namespace;
use AKlump\FixtureFramework\Fixture;
#[Fixture(id: 'test_fixture')]
class WrongNamespaceFixture {}
EOD;
    file_put_contents($fixturePath, $content);

    // It should try to import as a document. Since it has no markup, it's imported as a plain document.
    $commandTester = $this->executeCommand(['source document' => $fixturePath]);

    $this->assertStringContainsString('File imported to ./.directio/imported/', $commandTester->getDisplay());
    $this->assertFileDoesNotExist($this->projectRoot . '/.directio/src/Fixture/WrongNamespaceFixture.php');
  }

  /**
   * Provides PHP files a fixture may depend on, which are not fixtures.
   *
   * @return array[]
   *   Each case: the declaration that follows the namespace.
   */
  public function dataForFixtureHelperProvider(): array {
    return [
      'class' => ['class Helper {}'],
      'final class' => ['final class Helper {}'],
      'abstract class' => ['abstract class Helper {}'],
      'interface' => ['interface Helper {}'],
      'trait' => ['trait Helper {}'],
      'enum' => ['enum Helper {}'],
    ];
  }

  /**
   * Helpers in the fixture namespace are imported along with the fixtures.
   *
   * @param string $declaration
   *   The declaration that follows the namespace.
   *
   * @dataProvider dataForFixtureHelperProvider
   */
  public function testImportDirectoryImportsFixtureHelpers(string $declaration): void {
    $source_dir = $this->getTestFilePath('helper_dir/', TRUE);
    file_put_contents($source_dir . '/Helper.php', "<?php\n\ndeclare(strict_types=1);\n\nnamespace AKlump\\Directio\\Fixture;\n\n$declaration\n");
    chdir($this->projectRoot);

    $command_tester = $this->executeCommand(['source document' => $source_dir]);

    $this->assertFileExists($this->projectRoot . '/.directio/src/Fixture/Helper.php');
    $this->assertStringContainsString('Imported 1 of 1 items found', $command_tester->getDisplay());
  }

  /**
   * PHP that declares nothing is left alone, even in the fixture namespace.
   */
  public function testImportDirectoryIgnoresPhpThatDeclaresNothing(): void {
    $source_dir = $this->getTestFilePath('other_dir/', TRUE);
    file_put_contents($source_dir . '/Script.php', "<?php\nnamespace AKlump\\Directio\\Fixture;\necho 'a class of its own';\n");
    file_put_contents($source_dir . '/Similar.php', "<?php\nnamespace AKlump\\Directio\\FixtureOther;\nclass Similar {}\n");
    chdir($this->projectRoot);

    $this->executeCommand(['source document' => $source_dir]);

    $this->assertFileDoesNotExist($this->projectRoot . '/.directio/src/Fixture/Script.php');
    $this->assertFileDoesNotExist($this->projectRoot . '/.directio/src/Fixture/Similar.php');
  }

  /**
   * The namespace decides the subfolder, so that the class can be autoloaded.
   */
  public function testImportPutsSubNamespaceInMatchingSubfolder(): void {
    $source_dir = $this->getTestFilePath('nested_dir/', TRUE);
    $helper_path = $source_dir . '/Advisor.php';
    $content = "<?php\nnamespace AKlump\\Directio\\Fixture\\Helper\\Deep;\nclass Advisor {}\n";
    file_put_contents($helper_path, $content);
    chdir($this->projectRoot);
    $target_path = $this->projectRoot . '/.directio/src/Fixture/Helper/Deep/Advisor.php';

    $this->executeCommand(['source document' => $source_dir]);
    $this->assertFileExists($target_path);
    $this->assertFileDoesNotExist($this->projectRoot . '/.directio/src/Fixture/Advisor.php');

    file_put_contents($helper_path, $content . "// Changed\n");
    $command_tester = $this->executeCommand(['source document' => $helper_path], ['yes']);
    $this->assertStringContainsString('Fixture "Helper/Deep/Advisor.php" already exists. Overwrite?', $command_tester->getDisplay());
    $this->assertStringContainsString('// Changed', file_get_contents($target_path));
  }

  public function testImportSingleDocumentWithMarkupSucceeds() {
    $docPath = $this->getTestFilePath('project/document.md');
    $content = '## My Tasks' . PHP_EOL . '### Do Something {#task1}' . PHP_EOL . 'Do something';
    file_put_contents($docPath, $content);

    $commandTester = $this->executeCommand(['source document' => $docPath]);

    $this->assertStringContainsString('File imported to ./.directio/imported/', $commandTester->getDisplay());
    $importedFiles = glob($this->projectRoot . '/.directio/imported/*_document.md');
    $this->assertCount(1, $importedFiles);
  }

  public function testImportDirectoryMixedContent() {
    $sourceDir = $this->getTestFilePath('source_dir/', TRUE);
    $this->assertDirectoryExists($sourceDir);

    // 1. Valid Fixture
    file_put_contents($sourceDir . '/ValidFixture.php', <<<'EOD'
<?php
namespace AKlump\Directio\Fixture;
use AKlump\FixtureFramework\Fixture;
#[Fixture(id: 'valid')]
class ValidFixture {}
EOD
    );

    // 2. Invalid Fixture (Wrong Namespace)
    file_put_contents($sourceDir . '/InvalidNamespace.php', <<<'EOD'
<?php
namespace Wrong\Namespace;
use AKlump\FixtureFramework\Fixture;
#[Fixture(id: 'invalid')]
class InvalidNamespace {}
EOD
    );

    // 3. Document with Markup
    file_put_contents($sourceDir . '/markup.md', '## Tasks' . PHP_EOL . '### Do The Task {#m1}' . PHP_EOL . 'task');

    // 4. Plain Document (No markup, no fixture)
    file_put_contents($sourceDir . '/plain.txt', 'Just some text');

    // We need to ensure we are in the project root for the command to find .directio
    chdir($this->projectRoot);

    $commandTester = $this->executeCommand(['source document' => $sourceDir]);

    // Check Valid Fixture
    $this->assertFileExists($this->projectRoot . '/.directio/src/Fixture/ValidFixture.php');

    // Check Invalid Fixture (should NOT be in Fixture dir)
    $this->assertFileDoesNotExist($this->projectRoot . '/.directio/src/Fixture/InvalidNamespace.php');

    // Check Document with Markup
    $importedMarkup = glob($this->projectRoot . '/.directio/imported/*_markup.md');
    $this->assertCount(1, $importedMarkup);

    // Check Plain Document (should be ignored in directory import)
    $importedPlain = glob($this->projectRoot . '/.directio/imported/*_plain.txt');
    $this->assertCount(0, $importedPlain);

    $this->assertStringContainsString('Fixture imported', $commandTester->getDisplay());
    $this->assertStringContainsString('File imported', $commandTester->getDisplay());
    $this->assertStringContainsString('Imported 2 of 2 items found', $commandTester->getDisplay());
  }

  public function testImportDirectoryReportsALegacyDocumentAndPointsAtConvert() {
    $sourceDir = $this->getTestFilePath('source_dir_legacy/', TRUE);
    file_put_contents($sourceDir . '/old.md', '<directio id="old">' . PHP_EOL . 'body' . PHP_EOL . '</directio>');

    $commandTester = $this->executeCommand(['source document' => $sourceDir]);

    $this->assertStringContainsString('directio convert', $commandTester->getDisplay());
    $this->assertStringNotContainsString('No fixtures or documents with directio markup found', $commandTester->getDisplay());
    $this->assertCount(0, glob($this->projectRoot . '/.directio/imported/*'));
  }

  public function testImportDirectoryReportsAnUnparseableBlockInsteadOfCrashing() {
    $sourceDir = $this->getTestFilePath('source_dir_pandoc/', TRUE);
    file_put_contents($sourceDir . '/README.md', '## Install {.unnumbered}' . PHP_EOL);
    file_put_contents($sourceDir . '/markup.md', '## Tasks' . PHP_EOL . '### Do The Task {#m1}' . PHP_EOL . 'task');

    $commandTester = $this->executeCommand(['source document' => $sourceDir]);

    $this->assertStringContainsString('.unnumbered', $commandTester->getDisplay());
    $this->assertCount(1, glob($this->projectRoot . '/.directio/imported/*_markup.md'));
    $this->assertCount(0, glob($this->projectRoot . '/.directio/imported/*_README.md'));
  }

  public function testImportDirectoryWithSkips() {
    $sourceDir = $this->getTestFilePath('source_dir_skips/', TRUE);
    file_put_contents($sourceDir . '/Fixture1.php', <<<'EOD'
<?php
namespace AKlump\Directio\Fixture;
use AKlump\FixtureFramework\Fixture;
#[Fixture(id: 'f1')]
class Fixture1 {}
EOD
    );
    file_put_contents($sourceDir . '/markup.md', '## M1 {#m1}' . PHP_EOL);

    // First import all
    $this->executeCommand(['source document' => $sourceDir], ['yes', 'yes']);

    // Second import, skip both
    file_put_contents($sourceDir . '/Fixture1.php', <<<'EOD'
<?php
namespace AKlump\Directio\Fixture;
use AKlump\FixtureFramework\Fixture;
#[Fixture(id: 'f1')]
class Fixture1 {
  // Changed
}
EOD
    );
    file_put_contents($sourceDir . '/markup.md', '## M1 {#m1}' . PHP_EOL . 'changed');
    $commandTester = $this->executeCommand(['source document' => $sourceDir], ['no', 'no']);
    // The warning block wraps at the terminal width, so collapse whitespace.
    $display = preg_replace('/\s+/', ' ', $commandTester->getDisplay());
    $this->assertStringContainsString('All of the 2 items found', $display);
    $this->assertStringContainsString('were skipped or failed', $display);

    // Third import, skip one
    file_put_contents($sourceDir . '/Fixture1.php', <<<'EOD'
<?php
namespace AKlump\Directio\Fixture;
use AKlump\FixtureFramework\Fixture;
#[Fixture(id: 'f1')]
class Fixture1 {
  // Changed again
}
EOD
    );
    file_put_contents($sourceDir . '/markup.md', '## M1 {#m1}' . PHP_EOL . 'changed again');
    $commandTester = $this->executeCommand(['source document' => $sourceDir], ['yes', 'no']);
    $this->assertStringContainsString('Imported 1 of 2 items found', $commandTester->getDisplay());
  }

  public function testImportAsksToDeleteLogsAndDeletesThemWithMessage() {
    $logDir = $this->projectRoot . '/.directio/logs';
    if (!is_dir($logDir)) {
      mkdir($logDir, 0755, TRUE);
    }
    file_put_contents($logDir . '/test.log', 'some logs');
    $this->assertDirectoryExists($logDir);

    $docPath = $this->getTestFilePath('project/document.md');
    file_put_contents($docPath, 'some content');

    // Answer 'yes' to the prompt
    $commandTester = $this->executeCommand(['source document' => $docPath], ['yes']);

    $this->assertStringContainsString('Delete existing logs?', $commandTester->getDisplay());
    $this->assertStringContainsString('Logs deleted.', $commandTester->getDisplay());
    $this->assertDirectoryExists($logDir);
    $this->assertCount(0, glob($logDir . '/*'));
  }

  public function testImportAsksToDeleteLogsAndDoesNotDeleteThemNoMessage() {
    $logDir = $this->projectRoot . '/.directio/logs';
    if (!is_dir($logDir)) {
      mkdir($logDir, 0755, TRUE);
    }
    file_put_contents($logDir . '/test.log', 'some logs');
    $this->assertDirectoryExists($logDir);

    $docPath = $this->getTestFilePath('project/document.md');
    file_put_contents($docPath, 'some content');

    // Answer 'no' to the prompt
    $commandTester = $this->executeCommand(['source document' => $docPath], ['no']);

    $this->assertStringContainsString('Delete existing logs?', $commandTester->getDisplay());
    $this->assertStringNotContainsString('Logs deleted.', $commandTester->getDisplay());
    $this->assertDirectoryExists($logDir);
  }

  public function testImportAsksToFlushCacheAndFlushesItWithMessage() {
    $cacheDir = $this->projectRoot . '/.directio/.cache';
    if (!is_dir($cacheDir)) {
      mkdir($cacheDir, 0755, TRUE);
    }
    file_put_contents($cacheDir . '/test.cache', 'some cache');
    $this->assertDirectoryExists($cacheDir);

    $docPath = $this->getTestFilePath('project/document.md');
    file_put_contents($docPath, 'some content');

    // Answer 'yes' to the prompt
    $commandTester = $this->executeCommand(['source document' => $docPath], ['yes']);

    $this->assertStringContainsString('Flush the cache?', $commandTester->getDisplay());
    $this->assertStringContainsString('Cache flushed.', $commandTester->getDisplay());
    $this->assertDirectoryExists($cacheDir);
    $this->assertCount(0, glob($cacheDir . '/*'));
  }

  public function testImportAsksToFlushCacheAndDoesNotFlushItNoMessage() {
    $cacheDir = $this->projectRoot . '/.directio/.cache';
    if (!is_dir($cacheDir)) {
      mkdir($cacheDir, 0755, TRUE);
    }
    file_put_contents($cacheDir . '/test.cache', 'some cache');
    $this->assertDirectoryExists($cacheDir);

    $docPath = $this->getTestFilePath('project/document.md');
    file_put_contents($docPath, 'some content');

    // Answer 'no' to the prompt
    $commandTester = $this->executeCommand(['source document' => $docPath], ['no']);

    $this->assertStringContainsString('Flush the cache?', $commandTester->getDisplay());
    $this->assertStringNotContainsString('Cache flushed.', $commandTester->getDisplay());
    $this->assertDirectoryExists($cacheDir);
    $this->assertFileExists($cacheDir . '/test.cache');
  }

  private function executeCommand(array $arguments, array $inputs = []): CommandTester {
    $application = new Application();
    $application->add(new ImportCommand());
    $command = $application->find('import');
    $commandTester = new CommandTester($command);
    $commandTester->setInputs($inputs);
    $commandTester->execute($arguments);

    return $commandTester;
  }
}
