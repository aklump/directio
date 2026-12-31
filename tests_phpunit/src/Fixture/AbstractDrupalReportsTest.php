<?php

namespace AKlump\Directio\Tests\Fixture;

use AKlump\Directio\Exception\AuthenticationRequiredException;
use AKlump\Directio\Fixture\AbstractDrupalReports;
use AKlump\FixtureFramework\Exception\FixtureException;
use AKlump\FixtureFramework\Runtime\RunContext;
use AKlump\FixtureFramework\Runtime\RunOptions;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * @covers \AKlump\Directio\Fixture\AbstractDrupalReports
 * @uses \AKlump\Directio\Exception\AuthenticationRequiredException
 * @uses \AKlump\Directio\FixtureFramework\AbstractFixture
 * @uses \AKlump\Directio\Helper\IsSameOrigin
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

  public function testSessionCookieIsSentToProductionSiteOnly(): void {
    $fixture = new class($this->createMock(InputInterface::class), new BufferedOutput()) extends AbstractDrupalReports {

      public array $sent = [];

      protected function getCommands(): array {
        return [];
      }

      protected function getUrls(): array {
        return [
          'https://www.drupal.org/project/drupal/releases/9.5.11' => '/no/such/release.mhtml',
          'https://prod.example.com/admin/reports/status' => '/no/such/status.mhtml',
        ];
      }

      protected function downloadAsMhtml(string $url, string $path, array $headers = [], ?string $cache_dir = NULL): void {
        $this->sent[$url] = $headers;
      }
    };
    $context = $this->createMock(RunContext::class);
    $context->method('require')->willReturn('session');
    $fixture->setRunContext($context);
    $fixture->setRunOptions(new RunOptions([
      'directio_directory' => $this->directory,
      'cache_directory' => $this->directory,
      'base_url__prod' => 'https://prod.example.com',
    ]));

    $fixture();

    $this->assertSame([
      'https://www.drupal.org/project/drupal/releases/9.5.11' => [],
      'https://prod.example.com/admin/reports/status' => ['Cookie' => 'session=session'],
    ], $fixture->sent);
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

  /**
   * A login failure says which page and why, and only clears when told to.
   *
   * @dataProvider dataForTestLoginFailure
   */
  public function testLoginFailureNamesPageAndReason(bool $clear, array $expected_removed, string $expected_command): void {
    $fixture = new class($this->createMock(InputInterface::class), new BufferedOutput(), $clear) extends AbstractDrupalReports {

      public array $questions = [];

      private bool $clear;

      public function __construct($input, $output, bool $clear) {
        parent::__construct($input, $output);
        $this->clear = $clear;
      }

      public function io(): SymfonyStyle {
        return new class($this) extends SymfonyStyle {

          private $fixture;

          public function __construct($fixture) {
            parent::__construct(new ArrayInput([]), new BufferedOutput());
            $this->fixture = $fixture;
          }

          public function confirm(string $question, bool $default = TRUE): bool {
            return $this->fixture->answer($question, $default);
          }

        };
      }

      public function answer(string $question, bool $default): bool {
        $this->questions[$question] = $default;

        return $this->clear;
      }

      protected function getCommands(): array {
        return [];
      }

      protected function getUrls(): array {
        return ['https://prod.example.com/admin/reports/updates' => '/no/such/updates.mhtml'];
      }

      protected function downloadAsMhtml(string $url, string $path, array $headers = [], ?string $cache_dir = NULL): void {
        throw new AuthenticationRequiredException($url, $url, 200, 'The login page was returned.');
      }

    };
    $removed = [];
    $context = $this->createMock(RunContext::class);
    $context->method('require')->willReturn('secret');
    $context->method('remove')->willReturnCallback(function (string $key) use (&$removed) {
      $removed[] = $key;
    });
    $fixture->setRunContext($context);
    $fixture->setRunOptions(new RunOptions([
      'directio_directory' => $this->directory,
      'cache_directory' => $this->directory,
      'base_url__prod' => 'https://prod.example.com',
    ]));

    try {
      $fixture();
      $this->fail('A login failure should raise an exception.');
    }
    catch (FixtureException $exception) {
      $message = $exception->getMessage();
      $this->assertStringContainsString('https://prod.example.com/admin/reports/updates', $message);
      $this->assertStringContainsString('The login page was returned.', $message);
      $this->assertStringContainsString($expected_command, $message);
      $this->assertStringNotContainsString('secret', $message);
      $this->assertInstanceOf(AuthenticationRequiredException::class, $exception->getPrevious());
    }
    $this->assertSame($expected_removed, $removed);
    $this->assertSame([FALSE], array_values($fixture->questions), 'Keeping the cookie is the default.');
  }

  /**
   * Provides both answers to the question about clearing the cookie.
   *
   * @return array
   *   The answer, the context keys removed and the command to suggest.
   */
  public function dataForTestLoginFailure(): array {
    return [
      'clear' => [TRUE, ['admin_session_cookie.name', 'admin_session_cookie.value'], '`directio do admin_session_cookie`'],
      'keep' => [FALSE, [], '`directio do admin_session_cookie --flush`'],
    ];
  }

}
