<?php

namespace AKlump\Directio\Fixture;

use AKlump\Directio\Exception\AuthenticationRequiredException;
use AKlump\Directio\FixtureFramework\AbstractFixture;
use AKlump\Directio\Helper\IsSameOrigin;
use AKlump\Directio\Traits\MHTMLTrait;
use AKlump\FixtureFramework\Exception\FixtureException;
use Symfony\Component\Stopwatch\Stopwatch;

/**
 * Base class for Drupal report fixtures.
 */
abstract class AbstractDrupalReports extends AbstractFixture {

  use MHTMLTrait;

  /**
   * @inheritDoc
   */
  public function __invoke(): void {
    $session_name = $this->context()->require('admin_session_cookie.name');
    $session_value = $this->context()->require('admin_session_cookie.value');

    $headers = [
      'Cookie' => "$session_name=$session_value",
    ];

    $commands = $this->getCommands();
    foreach ($commands as $command => $output_file) {
      $this->writeCommandReport($command, $output_file);
    }

    $urls = $this->getUrls();
    foreach ($urls as $url => $destination) {
      if (file_exists($destination) && filesize($destination) > 0) {
        if (!$this->io()
          ->confirm(sprintf('The file %s already exists. Overwrite?', $this->shortPath($destination)), FALSE)) {
          continue;
        }
      }

      try {
        // The session belongs to production; no other site may see it.
        $is_production = (new IsSameOrigin())($this->options()->require('base_url__prod'), $url);
        $this->downloadAsMhtml($url, $destination, $is_production ? $headers : [], $this->cacheDirectory() . '/www/');
      }
      catch (AuthenticationRequiredException $exception) {
        throw $this->createLoginFailure($exception);
      }
    }
  }

  /**
   * Explains a login failure, and offers to clear the saved session.
   *
   * The session is kept unless the person agrees, because it may be good and
   * the page at fault.
   *
   * @param \AKlump\Directio\Exception\AuthenticationRequiredException $exception
   *   What went wrong, and on which page.
   *
   * @return \AKlump\FixtureFramework\Exception\FixtureException
   *   The exception to throw.
   */
  private function createLoginFailure(AuthenticationRequiredException $exception): FixtureException {
    $problem = sprintf('Could not download %s with the saved admin session. %s', $exception->getUrl(), $exception->getReason());
    if ($this->io()->confirm($problem . ' Clear the saved session?', FALSE)) {
      $this->context()->remove('admin_session_cookie.name');
      $this->context()->remove('admin_session_cookie.value');
      $next_step = 'The session was cleared. To enter a new one, run `directio do admin_session_cookie`';
    }
    else {
      $next_step = 'The session was kept. To replace it, run `directio do admin_session_cookie --flush`';
    }

    return new FixtureException($problem . ' ' . $next_step, 0, $exception);
  }

  protected function writeCommandReport(string $command, string $path): void {
    $directory = dirname($path);
    if (!is_dir($directory) && !mkdir($directory, 0777, TRUE) && !is_dir($directory)) {
      throw new FixtureException(sprintf('Directory "%s" was not created', $directory));
    }

    $stopwatch = new Stopwatch();
    $stopwatch->start('command');
    $output = [];
    exec($command, $output, $exit_code);
    if ($exit_code !== 0) {
      throw new FixtureException(sprintf('Command failed with exit code %d: %s', $exit_code, $command));
    }
    if (file_put_contents($path, implode("\n", $output)) === FALSE) {
      throw new FixtureException(sprintf('Failed to write to %s', $path));
    }

    $event = $stopwatch->stop('command');
    $this->io()->writeln(sprintf('Executed %s to %s in %dms', $command, $this->shortPath($path), $event->getDuration()));
  }

  /**
   * Get the URLs to download and their destinations.
   *
   * @return array
   *   An associative array where keys are URLs and values are local file paths.
   */
  abstract protected function getUrls(): array;

  /**
   * Get an array of commands that generate file reports
   *
   * @return array
   *   An associative array where keys are CLI commands and values are local file paths.
   */
  abstract protected function getCommands(): array;

}
