<?php
// SPDX-License-Identifier: BSD-3-Clause

declare(strict_types=1);

namespace AKlump\Directio\Helper;

/**
 * Decides whether credentials for one site may be sent to a URL.
 *
 * The scheme, host and port must all match. The one exception is a site on
 * http moving to https on the same host, both on their default ports.
 */
final class IsSameOrigin {

  private const DEFAULT_PORTS = ['http' => 80, 'https' => 443];

  /**
   * @param string $trusted_url Any URL on the site the credentials belong to.
   * @param string $url The URL about to be requested.
   *
   * @return bool TRUE if $url is on the same site.
   */
  public function __invoke(string $trusted_url, string $url): bool {
    $trusted = $this->getOrigin($trusted_url);
    $origin = $this->getOrigin($url);
    if (NULL === $trusted || NULL === $origin) {
      return FALSE;
    }
    if ($trusted === $origin) {
      return TRUE;
    }

    return $trusted === ['http', $origin[1], 80] && $origin === ['https', $trusted[1], 443];
  }

  /**
   * @param string $url
   *
   * @return array{0: string, 1: string, 2: int}|null The scheme, host and
   *   port, or NULL if $url is not an absolute http(s) URL.
   */
  private function getOrigin(string $url): ?array {
    $parts = parse_url($url);
    $scheme = strtolower($parts['scheme'] ?? '');
    if (empty($parts['host']) || !isset(self::DEFAULT_PORTS[$scheme])) {
      return NULL;
    }

    return [$scheme, strtolower($parts['host']), $parts['port'] ?? self::DEFAULT_PORTS[$scheme]];
  }

}
