<?php
// SPDX-License-Identifier: BSD-3-Clause

namespace AKlump\Directio\Command;

use AKlump\Directio\FixtureFramework\AbstractFixture;
use AKlump\Directio\Config\Names;
use AKlump\Directio\Exception\InvalidAttributesException;
use AKlump\Directio\Helper\ApplyStateToDocument;
use AKlump\Directio\IO\GetCacheDirectory;
use AKlump\Directio\IO\GetLogsDirectory;
use AKlump\Directio\IO\GetResultFilename;
use AKlump\Directio\IO\GetShortPath;
use AKlump\Directio\IO\ReadDocument;
use AKlump\Directio\IO\ReadState;
use AKlump\Directio\IO\WriteDocument;
use AKlump\Directio\Model\DocumentInterface;
use AKlump\Directio\TextProcessor\HasLegacyMarkup;
use AKlump\Directio\TextProcessor\ParseTasks;
use AKlump\Directio\TextProcessor\ValidateTaskSyntax;
use DateTimeInterface;
use Exception;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SebastianBergmann\Diff\Differ;
use SebastianBergmann\Diff\Output\UnifiedDiffOutputBuilder;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use AKlump\LocalTimezone\LocalTimezone;

#[AsCommand(name: 'import', description: 'Import document, applying project task state')]
class ImportCommand extends Command {

  use InitializedDirCommandTrait;

  private const IMPORT_STATUS_FAILURE = 0;

  private const IMPORT_STATUS_SUCCESS = 1;

  private const IMPORT_STATUS_IDENTICAL = 2;

  protected static $defaultName = 'import';

  protected static $defaultDescription = 'Import document, applying project task state';

  /**
   * @var \Symfony\Component\Console\Output\OutputInterface
   */
  private OutputInterface $output;

  private InputInterface $input;

  private string $directioDirectory;

  private DateTimeInterface $now;

  private SymfonyStyle $io;

  private function io(): SymfonyStyle {
    return $this->io ??= new SymfonyStyle($this->input, $this->output);
  }

  protected function configure() {
    $this->addArgument('source document', InputArgument::REQUIRED, 'The source document to be filtered.');
  }

  protected function execute(InputInterface $input, OutputInterface $output) {
    $this->now = date_create('now', LocalTimezone::get());
    $this->output = $output;
    $this->input = $input;

    $base_dir = $this->getBaseDirOrInitializeCurrent($input, $output);
    if (!$base_dir) {
      return Command::FAILURE;
    }
    $this->directioDirectory = $base_dir . DIRECTORY_SEPARATOR . Names::FILENAME_INIT;

    $logs_dir = (new GetLogsDirectory($this->directioDirectory))();
    if (is_dir($logs_dir) && count(array_diff(scandir($logs_dir), [
        '.',
        '..',
      ])) > 0) {
      if ($this->io()->confirm('Delete existing logs? ', FALSE)) {
        $this->deleteDirectory($logs_dir, TRUE);
        $this->io()->info('Logs deleted.');
      }
    }

    $cache_dir = (new GetCacheDirectory($this->directioDirectory))();
    if (is_dir($cache_dir) && count(array_diff(scandir($cache_dir), [
        '.',
        '..',
      ])) > 0) {
      if ($this->io()->confirm('Flush the cache? ')) {
        $this->deleteDirectory($cache_dir, TRUE);
        $this->io()->info('Cache flushed.');
      }
    }

    $source = $input->getArgument('source document');
    if (is_dir($source)) {
      return $this->importFromDirectory($source);
    }

    if (basename($source) === AbstractFixture::YAML_OPTIONS_FILENAME) {
      $status = $this->importOptionsFile($source);

      return $status === self::IMPORT_STATUS_FAILURE ? Command::FAILURE : Command::SUCCESS;
    }

    if ($this->isFixtureFile($source)) {
      $this->importOptionsFile(dirname($source) . DIRECTORY_SEPARATOR . AbstractFixture::YAML_OPTIONS_FILENAME);

      $status = $this->importFixture($source);

      return $status === self::IMPORT_STATUS_FAILURE ? Command::FAILURE : Command::SUCCESS;
    }

    if ($this->hasDirectioMarkup($source)) {
      return $this->importDocumentWithMarkup($source);
    }

    $document_path = $source;
    try {
      $document = (new ReadDocument())($document_path);
      (new ValidateTaskSyntax())($document->getContent());
      $state = (new ReadState())($this->directioDirectory . DIRECTORY_SEPARATOR . Names::FILENAME_STATE . '.' . Names::EXTENSION_STATE);

      // We only validate ID collisions for documents WITHOUT markup (legacy import).
      // If it has markup, it's handled by importDocumentWithMarkup, which also does this.
      // But wait, if it's a single file import of a plain doc, we want to check.
      $this->tryValidateIncomingIdsDoNotAlreadyExists($document, $document_path);
      $document = (new ApplyStateToDocument($this->now))($state, $document);
    }
    catch (Exception $exception) {
      $this->io()->error($exception->getMessage());

      return Command::FAILURE;
    }
    if ($this->createNewDocument($document_path, $document) === self::IMPORT_STATUS_FAILURE) {
      return Command::FAILURE;
    }

    return Command::SUCCESS;
  }

  /**
   * Determines if a file belongs in the project's fixture directory.
   *
   * This includes helper classes, interfaces, traits and enums, because the
   * fixtures that use them would otherwise fail when they run.
   *
   * @param string $path
   *   The path to the file.
   *
   * @return bool
   *   True if the file declares something in the fixture namespace.
   */
  private function isFixtureFile(string $path): bool {
    if (!is_file($path) || pathinfo($path, PATHINFO_EXTENSION) !== 'php') {
      return FALSE;
    }
    // We use a regex to avoid loading the class, which might fail if dependencies are missing.
    $content = file_get_contents($path);

    if (NULL === $this->getFixtureSubdirectory($content)) {
      return FALSE;
    }

    return preg_match('/^\s*(?:#\[.*\]\s*)?(?:(?:abstract|final|readonly)\s+)*(?:class|interface|trait|enum)\s+\w+/m', $content) === 1;
  }

  /**
   * Gets the subdirectory of src/Fixture that a PHP file's namespace calls for.
   *
   * @param string $content
   *   The PHP code.
   *
   * @return string|null
   *   The relative directory, e.g. "Helper"; empty for the fixture namespace
   *   itself; null if the code is not in the fixture namespace.
   */
  private function getFixtureSubdirectory(string $content): ?string {
    if (!preg_match('/^\s*(?:<\?php\s+)?namespace\s+AKlump\\\\Directio\\\\Fixture((?:\\\\\w+)*)\s*[;{]/m', $content, $matches)) {
      return NULL;
    }

    return str_replace('\\', DIRECTORY_SEPARATOR, ltrim($matches[1], '\\'));
  }

  /**
   * A document with the retired "<directio" markup, or a heading block that
   * fails to parse, counts as having markup so that ValidateTaskSyntax
   * reports the problem instead of the file being skipped in silence.
   */
  private function hasDirectioMarkup(string $path): bool {
    if (!is_file($path)) {
      return FALSE;
    }
    $content = file_get_contents($path);
    if ((new HasLegacyMarkup())($content)) {
      return TRUE;
    }
    try {
      return !empty((new ParseTasks())($content));
    }
    catch (InvalidAttributesException $exception) {
      return TRUE;
    }
  }

  private function importFromDirectory(string $directory): int {
    $found_count = 0;
    $newly_imported_count = 0;
    $identical_count = 0;
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::FOLLOW_SYMLINKS));
    foreach ($iterator as $file) {
      if ($file->isDir()) {
        continue;
      }
      $path = $file->getPathname();
      if ($this->isFixtureFile($path)) {
        $found_count++;
        $status = $this->importFixture($path);
        if ($status === self::IMPORT_STATUS_SUCCESS) {
          $newly_imported_count++;
        }
        elseif ($status === self::IMPORT_STATUS_IDENTICAL) {
          $identical_count++;
        }
      }
      elseif (basename($path) === AbstractFixture::YAML_OPTIONS_FILENAME) {
        $found_count++;
        $status = $this->importOptionsFile($path);
        if ($status === self::IMPORT_STATUS_SUCCESS) {
          $newly_imported_count++;
        }
        elseif ($status === self::IMPORT_STATUS_IDENTICAL) {
          $identical_count++;
        }
      }
      elseif ($this->hasDirectioMarkup($path)) {
        $found_count++;
        $status = $this->importDocumentWithMarkupAsStatus($path);
        if ($status === self::IMPORT_STATUS_SUCCESS) {
          $newly_imported_count++;
        }
        elseif ($status === self::IMPORT_STATUS_IDENTICAL) {
          $identical_count++;
        }
      }
    }

    $shortpath_directory = (new GetShortPath())($directory);
    if ($found_count === 0) {
      $this->io()
        ->warning(sprintf('No fixtures or documents with directio markup found in %s', $shortpath_directory));
    }
    elseif ($newly_imported_count + $identical_count === 0) {
      $this->io()
        ->warning(sprintf('All of the %d items found in %s were skipped or failed.', $found_count, $shortpath_directory));
    }
    else {
      $message = sprintf('Imported %d', $newly_imported_count);
      if ($identical_count > 0) {
        $message .= sprintf(', skipped %d identical', $identical_count);
      }
      $message .= sprintf(' of %d items found in %s.', $found_count, $shortpath_directory);
      $this->io()->success($message);
    }

    return Command::SUCCESS;
  }

  private function importDocumentWithMarkupAsStatus(string $path): int {
    try {
      $document = (new ReadDocument())($path);
      (new ValidateTaskSyntax())($document->getContent());
      $state = (new ReadState())($this->directioDirectory . DIRECTORY_SEPARATOR . Names::FILENAME_STATE . '.' . Names::EXTENSION_STATE);

      $this->tryValidateIncomingIdsDoNotAlreadyExists($document, $path);
      $document = (new ApplyStateToDocument($this->now))($state, $document);
    }
    catch (Exception $exception) {
      $this->io()->error($exception->getMessage());

      return self::IMPORT_STATUS_FAILURE;
    }

    return $this->createNewDocument($path, $document);
  }

  private function importDocumentWithMarkup(string $path): int {
    $status = $this->importDocumentWithMarkupAsStatus($path);

    return $status === self::IMPORT_STATUS_FAILURE ? Command::FAILURE : Command::SUCCESS;
  }

  private function importFixture(string $path): int {
    $subdirectory = $this->getFixtureSubdirectory(file_get_contents($path)) ?? '';
    $relative_path = ltrim($subdirectory . DIRECTORY_SEPARATOR . basename($path), DIRECTORY_SEPARATOR);
    $target_path = $this->directioDirectory . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Fixture' . DIRECTORY_SEPARATOR . $relative_path;
    $target_dir = dirname($target_path);
    if (!file_exists($target_dir)) {
      mkdir($target_dir, 0755, TRUE);
    }

    $shortpath = (new GetShortPath())($target_path);
    if (file_exists($target_path)) {
      if (md5_file($path) === md5_file($target_path)) {
        $this->io()
          ->writeln(sprintf('Fixture %s skipped as contents are identical.', $shortpath));

        return self::IMPORT_STATUS_IDENTICAL;
      }
      $this->showDiff(file_get_contents($target_path), file_get_contents($path));
      if (!$this->io()
        ->confirm(sprintf('Fixture "%s" already exists. Overwrite? ', $relative_path), FALSE)) {
        $message = sprintf("Failed to import \"%s\" because it already exists.", $relative_path);
        $this->io()->error($message);

        return self::IMPORT_STATUS_FAILURE;
      }
    }

    if (!copy($path, $target_path)) {
      $this->io()->error(sprintf('Failed to copy fixture to %s', $shortpath));

      return self::IMPORT_STATUS_FAILURE;
    }

    $this->io()->success(sprintf('Fixture imported to %s', $shortpath));

    return self::IMPORT_STATUS_SUCCESS;
  }

  private function createNewDocument($document_path, DocumentInterface $document): int {
    $imported_doc_path = $this->directioDirectory . DIRECTORY_SEPARATOR . Names::FILENAME_IMPORTED . DIRECTORY_SEPARATOR . (new GetResultFilename($this->now))($document_path);
    $parent = dirname($imported_doc_path);
    if (!file_exists($parent)) {
      mkdir($parent, 0755, TRUE);
    }

    $shortpath = (new GetShortPath())($imported_doc_path);
    if (file_exists($imported_doc_path)) {
      if (file_get_contents($imported_doc_path) === $document->getContent()) {
        $this->io()
          ->writeln(sprintf('File %s skipped as contents are identical.', $shortpath));

        return self::IMPORT_STATUS_IDENTICAL;
      }
      if (!$this->io()
        ->confirm(sprintf('Document "%s" already exists. Overwrite? ', basename($imported_doc_path)), FALSE)) {
        return self::IMPORT_STATUS_FAILURE;
      }
    }
    (new WriteDocument())($imported_doc_path, $document);
    $this->io()->success(sprintf('File imported to %s', $shortpath));

    return self::IMPORT_STATUS_SUCCESS;
  }

  private function tryValidateIncomingIdsDoNotAlreadyExists(DocumentInterface $importing_document, string $document_path): void {
    $target_filename = (new GetResultFilename($this->now))($document_path);
    $new_ids = $importing_document->getIds();
    $read_document = new ReadDocument();
    $imported_files = glob($this->directioDirectory . DIRECTORY_SEPARATOR . Names::FILENAME_IMPORTED . DIRECTORY_SEPARATOR . '*');
    $invalid = FALSE;
    foreach ($imported_files as $imported_path) {
      if (basename($imported_path) === $target_filename) {
        continue;
      }
      $existing_document = $read_document($imported_path);
      $existing_ids = $existing_document->getIds();
      $duplicated_ids = array_intersect($new_ids, $existing_ids);
      if ($duplicated_ids) {
        if (!$invalid) {
          $this->io()
            ->writeln('The following tasks have already been imported:');
        }
        $invalid = TRUE;
        $shortpath_imported = (new GetShortPath())($imported_path);
        $this->io()
          ->writeln(sprintf('<info>├── %s</info>', $shortpath_imported));
        $this->io()->write(array_map(function ($line) {
          return "<comment>│   ├── $line</comment>";
        }, $duplicated_ids), TRUE);
      }
    }

    if ($invalid) {
      $shortpath_document_path = (new GetShortPath())($document_path);
      $this->io()
        ->note(sprintf('Try deleting or moving "%s" if it is no longer in use.', $shortpath_document_path));
      $message = sprintf('Failed to import "%s" due to ID collision.', $shortpath_document_path);
      throw new RuntimeException($message);
    }
  }

  private function deleteDirectory(string $dir, bool $keep_root = FALSE): void {
    if (!is_dir($dir)) {
      return;
    }
    $files = new RecursiveIteratorIterator(
      new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS),
      RecursiveIteratorIterator::CHILD_FIRST
    );

    foreach ($files as $fileinfo) {
      $todo = ($fileinfo->isDir() ? 'rmdir' : 'unlink');
      $todo($fileinfo->getRealPath());
    }

    if (!$keep_root) {
      rmdir($dir);
    }
  }

  private function importOptionsFile(string $path): int {
    if (!is_file($path)) {
      return self::IMPORT_STATUS_FAILURE;
    }
    $target_path = $this->directioDirectory . DIRECTORY_SEPARATOR . basename($path);
    $shortpath = (new GetShortPath())($target_path);
    if (file_exists($target_path)) {
      if (md5_file($path) === md5_file($target_path)) {
        $this->io()
          ->writeln(sprintf('Options %s skipped as contents are identical.', $shortpath));

        return self::IMPORT_STATUS_IDENTICAL;
      }
      $this->showDiff(file_get_contents($target_path), file_get_contents($path));
      if (!$this->io()
        ->confirm(sprintf('Options file "%s" already exists. Overwrite? ', basename($target_path)), TRUE)) {
        return self::IMPORT_STATUS_FAILURE;
      }
    }

    if (!copy($path, $target_path)) {
      $this->io()
        ->error(sprintf('Failed to copy options file to %s', $shortpath));

      return self::IMPORT_STATUS_FAILURE;
    }

    $this->io()->success(sprintf('Options imported to %s', $shortpath));

    return self::IMPORT_STATUS_SUCCESS;
  }

  private function showDiff(string $existing, string $incoming): void {
    $differ = new Differ(new UnifiedDiffOutputBuilder("--- existing\n+++ incoming\n"));
    $diff = rtrim($differ->diff($existing, $incoming), "\n");
    foreach (explode("\n", $diff) as $line) {
      $text = OutputFormatter::escape($line);
      $color = [
                 '-' => 'red',
                 '+' => 'green',
                 '@' => 'cyan',
               ][$line[0] ?? ''] ?? NULL;
      $this->io()
        ->writeln($color ? sprintf('<fg=%s>%s</>', $color, $text) : $text);
    }
  }

}
