<?php

namespace AKlump\Directio\Tests\Fixture;

use AKlump\Directio\Fixture\AbstractDrupalReports;
use AKlump\FixtureFramework\Exception\FixtureException;
use AKlump\FixtureFramework\Runtime\RunContext;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * @covers \AKlump\Directio\Fixture\AbstractDrupalReports
 * @uses \AKlump\Directio\FixtureFramework\AbstractFixture
 * @uses \AKlump\Directio\IO\GetShortPath
 */
class AbstractDrupalReportsTest extends TestCase {

  private string $directory;

  protected function setUp(): void {
    $this->directory = sys_get_temp_dir() . '/directio_reports_' . uniqid();
    mkdir($this->directory);
  }

  protected function tearDown(): void {
    foreach (glob($this->directory . '/reports/*') ?: [] as $file) {
      unlink($file);
    }
    if (is_dir($this->directory . '/reports')) {
      rmdir($this->directory . '/reports');
    }
    rmdir($this->directory);
  }

  private function fixture(array $commands, BufferedOutput $output): AbstractDrupalReports {
    $fixture = new class($this->createMock(InputInterface::class), $output, $commands) extends AbstractDrupalReports {
      private array $commands;

      public function __construct($input, $output, array $commands) {
        parent::__construct($input, $output);
        $this->commands = $commands;
      }

      protected function getCommands(): array {
        return $this->commands;
      }

      protected function getUrls(): array {
        return [];
      }
    };
    $context = $this->createMock(RunContext::class);
    $context->method('require')->willReturn('session');
    $fixture->setRunContext($context);

    return $fixture;
  }

  public function testCommandsWriteSeparateReportsAndSummaries(): void {
    $first = $this->directory . '/reports/first.txt';
    $second = $this->directory . '/reports/second.txt';
    $output = new BufferedOutput();
    $fixture = $this->fixture(['printf first' => $first, 'printf second' => $second], $output);

    $fixture();

    $this->assertSame('first', file_get_contents($first));
    $this->assertSame('second', file_get_contents($second));
    $this->assertStringContainsString('in ', $output->fetch());
  }

  public function testFailedCommandDoesNotOverwriteReport(): void {
    mkdir($this->directory . '/reports');
    $file = $this->directory . '/reports/existing.txt';
    file_put_contents($file, 'existing');
    $fixture = $this->fixture(['exit 2' => $file], new BufferedOutput());

    try {
      $fixture();
      $this->fail('A failed command should raise an exception.');
    }
    catch (FixtureException $exception) {
      $this->assertStringContainsString('2', $exception->getMessage());
      $this->assertSame('existing', file_get_contents($file));
    }
  }
}