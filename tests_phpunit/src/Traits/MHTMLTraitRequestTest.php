<?php
// SPDX-License-Identifier: BSD-3-Clause

declare(strict_types=1);

namespace AKlump\Directio\Tests\Traits;

use AKlump\Directio\Traits\MHTMLTrait;
use AKlump\FixtureFramework\Exception\FixtureException;
use PHPUnit\Framework\TestCase;

/**
 * Downloads from two real local servers, to see which one gets the headers.
 *
 * @covers \AKlump\Directio\Traits\MHTMLTrait
 * @uses \AKlump\Directio\Helper\IsSameOrigin
 */
class MHTMLTraitRequestTest extends TestCase {

  private static string $directory;

  private static string $site;

  private static string $other;

  /** @var resource[] */
  private static array $processes = [];

  public static function setUpBeforeClass(): void {
    self::$directory = sys_get_temp_dir() . '/directio_mhtml_' . uniqid();
    mkdir(self::$directory);
    file_put_contents(self::$directory . '/router.php', <<<'EOD'
<?php
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$other = getenv('OTHER');
file_put_contents(__DIR__ . '/requests.log', $_SERVER['HTTP_HOST'] . $path . ' ' . ($_SERVER['HTTP_COOKIE'] ?? 'none') . "\n", FILE_APPEND);
switch ($path) {
  case '/login':
    header('Location: /page', TRUE, 302);
    break;
  case '/away':
    header("Location: $other/landing", TRUE, 302);
    break;
  case '/loop':
    header('Location: /loop', TRUE, 302);
    break;
  case '/style.css':
    header('Content-Type: text/css');
    echo 'body { color: red; }';
    break;
  case '/logo.png':
    header('Content-Type: image/png');
    echo 'png';
    break;
  default:
    header('Content-Type: text/html; charset=UTF-8');
    echo '<html><head><link rel="stylesheet" href="/style.css"></head><body>Report<img src="' . $other . '/logo.png"></body></html>';
}
EOD);
    $ports = [self::getFreePort(), self::getFreePort()];
    self::$site = 'http://127.0.0.1:' . $ports[0];
    self::$other = 'http://127.0.0.1:' . $ports[1];
    foreach ($ports as $port) {
      self::$processes[] = proc_open(
        [PHP_BINARY, '-S', "127.0.0.1:$port", self::$directory . '/router.php'],
        [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']],
        $pipes,
        self::$directory,
        ['OTHER' => self::$other, 'XDEBUG_MODE' => 'off']
      );
      self::waitForPort($port);
    }
  }

  public static function tearDownAfterClass(): void {
    foreach (self::$processes as $process) {
      proc_terminate($process);
      proc_close($process);
    }
    self::$processes = [];
    array_map('unlink', glob(self::$directory . '/*'));
    rmdir(self::$directory);
  }

  protected function setUp(): void {
    file_put_contents(self::$directory . '/requests.log', '');
  }

  public function testHeadersGoToThePageSiteOnly(): void {
    $mhtml = $this->download(self::$site . '/login?destination=/page');

    $this->assertSame([
      self::$site . '/login SESS=secret',
      self::$site . '/page SESS=secret',
      self::$other . '/logo.png none',
      self::$site . '/style.css SESS=secret',
    ], $this->requests());
    $this->assertStringContainsString('Report', $mhtml);
    $this->assertStringContainsString('Content-Location: ' . self::$other . '/logo.png', $mhtml);
  }

  public function testHeadersAreDroppedWhenRedirectedToAnotherSite(): void {
    $this->download(self::$site . '/away');

    $this->assertSame([
      self::$site . '/away SESS=secret',
      self::$other . '/landing none',
    ], array_slice($this->requests(), 0, 2));
  }

  public function testEndlessRedirectFails(): void {
    $this->expectException(FixtureException::class);
    $this->expectExceptionMessage('Too many redirects');
    $this->download(self::$site . '/loop');
  }

  /**
   * @param string $url The page to download with a session cookie.
   *
   * @return string The archive.
   */
  private function download(string $url): string {
    $class = new class {
      use MHTMLTrait {
        downloadAsMhtml as public;
      }
    };
    $path = self::$directory . '/page.mhtml';
    $class->downloadAsMhtml($url, $path, ['Cookie' => 'SESS=secret']);

    return file_get_contents($path);
  }

  /**
   * @return string[] The requests received by both servers: URL and cookie.
   */
  private function requests(): array {
    return array_map(
      fn(string $line) => 'http://' . $line,
      file(self::$directory . '/requests.log', FILE_IGNORE_NEW_LINES)
    );
  }

  /**
   * @return int A port nothing is listening on.
   */
  private static function getFreePort(): int {
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $name = stream_socket_get_name($socket, FALSE);
    fclose($socket);

    return (int) substr(strrchr($name, ':'), 1);
  }

  /**
   * @param int $port The port to wait for, five seconds at most.
   *
   * @return void
   */
  private static function waitForPort(int $port): void {
    for ($i = 0; $i < 100; $i++) {
      $socket = @fsockopen('127.0.0.1', $port);
      if ($socket) {
        fclose($socket);

        return;
      }
      usleep(50000);
    }
    self::fail("The test server did not start on port $port.");
  }

}
