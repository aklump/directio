<?php

namespace AKlump\Directio\Traits;

use AKlump\Directio\Exception\AuthenticationRequiredException;
use AKlump\Directio\Helper\IsSameOrigin;
use AKlump\FixtureFramework\Exception\FixtureException;
use Symfony\Component\Stopwatch\Stopwatch;

/**
 * Trait for creating MHTML (MIME HTML) archives.
 */
trait MHTMLTrait {

  /**
   * Downloads a URL and its assets into a single MHTML archive.
   *
   * Scripts are left out, since browsers don't run them in an archive.
   *
   * @param string $url The URL of the page to download.
   * @param string $path The local path where the MHTML file should be saved.
   * @param array $headers An associative array of headers, e.g., ['Cookie' => '...'].
   *   They are sent only to the site $url is on, never to another site that
   *   hosts an asset or is redirected to.
   * @param string|null $cache_dir Optional. A local directory to cache discovered assets.
   *
   * @throws \AKlump\FixtureFramework\Exception\FixtureException
   */
  protected function downloadAsMhtml(string $url, string $path, array $headers = [], ?string $cache_dir = NULL): void {
    $directory = dirname($path);
    if (!is_dir($directory) && !mkdir($directory, 0777, TRUE) && !is_dir($directory)) {
      throw new FixtureException(sprintf('Directory "%s" was not created', $directory));
    }
    if ($cache_dir && !is_dir($cache_dir) && !mkdir($cache_dir, 0777, TRUE) && !is_dir($cache_dir)) {
      throw new FixtureException(sprintf('Cache directory "%s" was not created', $cache_dir));
    }

    $stopwatch = class_exists(Stopwatch::class) ? new Stopwatch() : NULL;
    if ($stopwatch) {
      $stopwatch->start('mhtml');
    }

    $main_response = $this->fetchUrlForMhtml($url, $headers);
    $this->validateMainResponseForMhtml($url, $main_response);
    $io = method_exists($this, 'io') ? $this->io() : NULL;

    $html = $main_response['body'];
    $content_type = $main_response['content_type'] ?: 'text/html';

    if (str_contains($content_type, 'text/html')) {
      $html = $this->makeHtmlAbsoluteForMhtml($this->removeScriptsForMhtml($html), $url);
    }

    $asset_urls = $this->extractAssetUrlsFromHtml($html, $url);
    $assets = [];
    if ($io && !empty($asset_urls)) {
      $io->progressStart(count($asset_urls));
    }
    foreach ($asset_urls as $asset_url) {
      $asset_cache_file = $cache_dir ? $cache_dir . '/' . md5($asset_url) . '.cache' : NULL;
      if ($asset_cache_file && file_exists($asset_cache_file)) {
        $assets[$asset_url] = unserialize(file_get_contents($asset_cache_file));
      }
      else {
        try {
          $asset_headers = (new IsSameOrigin())($url, $asset_url) ? $headers : [];
          $assets[$asset_url] = $this->fetchUrlForMhtml($asset_url, $asset_headers);
          if ($asset_cache_file) {
            file_put_contents($asset_cache_file, serialize($assets[$asset_url]));
          }
        }
        catch (AuthenticationRequiredException $exception) {
          if ($io) {
            $io->warning(sprintf('Could not include authenticated asset in MHTML: %s', $asset_url));
          }
        }
        catch (FixtureException $exception) {
          if ($io) {
            $io->warning(sprintf('Could not include asset in MHTML: %s', $asset_url));
          }
        }
      }
      if ($io && !empty($asset_urls)) {
        $io->progressAdvance();
      }
    }
    if ($io && !empty($asset_urls)) {
      $io->progressFinish();
    }

    $mhtml = $this->buildMhtmlArchive($url, $html, $content_type, $assets);

    if (file_put_contents($path, $mhtml) === FALSE) {
      throw new FixtureException(sprintf('Failed to write to %s', $path));
    }

    if ($stopwatch) {
      $event = $stopwatch->stop('mhtml');
      if ($io) {
        $display_path = method_exists($this, 'shortPath') ? $this->shortPath($path) : $path;
        $io->writeln(sprintf('Downloaded %s to %s in %dms', $url, $display_path, $event->getDuration()));
      }
    }
  }

  /**
   * Fetches a URL, following up to five redirects.
   *
   * Redirects are followed here because PHP would send the headers on to
   * whatever site it is redirected to.
   *
   * @param string $url The URL to fetch.
   * @param array $headers Request headers, sent only to the site $url is on.
   *
   * @return array{body: string, content_type: string, headers: string[], status_code: ?int, final_url: string}
   *
   * @throws \AKlump\FixtureFramework\Exception\FixtureException
   */
  protected function fetchUrlForMhtml(string $url, array $headers): array {
    $request_url = $url;
    $response_headers = [];
    for ($redirects = 0; $redirects <= 5; $redirects++) {
      $response = $this->requestUrlForMhtml($request_url, (new IsSameOrigin())($url, $request_url) ? $headers : []);
      $response_headers = array_merge($response_headers, $response['headers']);
      $is_redirect = in_array($response['status_code'], [301, 302, 303, 307, 308], TRUE)
        && preg_grep('/^Location:/i', $response['headers']);
      if (!$is_redirect) {
        return ['headers' => $response_headers] + $response;
      }
      $request_url = $response['final_url'];
    }

    throw new FixtureException(sprintf('Too many redirects while requesting %s', $url));
  }

  /**
   * Makes a single request, without following a redirect.
   *
   * @param string $url The URL to request.
   * @param array $headers The request headers to send.
   *
   * @return array{body: string, content_type: string, headers: string[], status_code: ?int, final_url: string}
   *   `final_url` is the redirect target, if there is one.
   *
   * @throws \AKlump\FixtureFramework\Exception\FixtureException
   */
  private function requestUrlForMhtml(string $url, array $headers): array {
    $allow_insecure_ssl = FALSE;
    if (method_exists($this, 'options')) {
      $allow_insecure_ssl = $this->options()->get('allow_insecure_ssl', FALSE);
    }

    $header_string = '';
    foreach ($headers as $name => $value) {
      $header_string .= "$name: $value\r\n";
    }

    $opts = [
      'http' => [
        'method' => 'GET',
        'header' => $header_string,
        'follow_location' => 0,
        'ignore_errors' => TRUE,
      ],
      'ssl' => [
        'verify_peer' => !$allow_insecure_ssl,
        'verify_peer_name' => !$allow_insecure_ssl,
      ],
    ];

    $context = stream_context_create($opts);
    $body = @file_get_contents($url, FALSE, $context);

    if ($body === FALSE) {
      $error = error_get_last();
      throw new FixtureException(sprintf('Failed to download %s: %s', $url, $error['message'] ?? 'Unknown error'));
    }

    $headers = $http_response_header ?? [];
    $metadata = $this->parseMhtmlResponseMetadata($headers, $url);

    return [
      'body' => $body,
      'content_type' => $metadata['content_type'],
      'headers' => $headers,
      'status_code' => $metadata['status_code'],
      'final_url' => $metadata['final_url'],
    ];
  }

  /**
   * Parses response headers to extract metadata.
   *
   * @param array $headers The raw response headers.
   * @param string $requested_url The original requested URL.
   *
   * @return array{content_type: string, status_code: ?int, final_url: string}
   */
  private function parseMhtmlResponseMetadata(array $headers, string $requested_url): array {
    $content_type = 'application/octet-stream';
    $status_code = NULL;
    $final_url = $requested_url;

    foreach ($headers as $header) {
      if (preg_match('#^HTTP/\d+(?:\.\d+)?\s+(\d+)#', $header, $matches)) {
        $status_code = (int) $matches[1];
      }
      if (stripos($header, 'Content-Type:') === 0) {
        $content_type = trim(substr($header, strlen('Content-Type:')));
      }
      if (stripos($header, 'Location:') === 0) {
        $location = trim(substr($header, strlen('Location:')));
        $final_url = $this->makeAbsoluteUrlForMhtml($location, $final_url) ?: $location;
      }
    }

    return [
      'content_type' => $content_type,
      'status_code' => $status_code,
      'final_url' => $final_url,
    ];
  }

  /**
   * Validates the main response to ensure it's not a login redirect or error.
   *
   * @param string $url The requested URL.
   * @param array $main_response The response metadata from fetchUrlForMhtml.
   *
   * @throws \AKlump\Directio\Exception\AuthenticationRequiredException
   * @throws \AKlump\FixtureFramework\Exception\FixtureException
   */
  protected function validateMainResponseForMhtml(string $url, array $main_response): void {
    $status_code = $main_response['status_code'];
    $final_url = $main_response['final_url'];
    $body = $main_response['body'] ?? '';

    if ($status_code === 401) {
      throw new AuthenticationRequiredException($url, $final_url, $status_code, 'The server returned HTTP 401.');
    }

    $is_login_page = $this->mhtmlResponseLooksLikeLoginPage($body);

    if ($status_code === 403) {
      if ($is_login_page) {
        throw new AuthenticationRequiredException($url, $final_url, $status_code, 'Access denied (403) and the response looks like a login page.');
      }
      throw new FixtureException(sprintf('Access denied (403) for %s', $url));
    }

    $is_login_url = str_contains($final_url, '/user/login');
    $was_login_request = str_contains($url, '/user/login');

    if ($is_login_url && !$was_login_request) {
      throw new AuthenticationRequiredException($url, $final_url, $status_code, 'The request was redirected to the login page.');
    }

    if ($was_login_request && str_contains($url, 'destination=') && $is_login_page) {
      throw new AuthenticationRequiredException($url, $final_url, $status_code, 'The login page was returned instead of the requested destination.');
    }

    if ($status_code >= 400) {
      throw new FixtureException(sprintf('HTTP %d while requesting %s', $status_code, $url));
    }
  }

  /**
   * Detects whether a response appears to be an authentication/login page.
   *
   * This is intentionally heuristic. The MHTML downloader only needs to decide
   * whether the main document failed because authentication is required. Keep
   * the checks conservative so ordinary 403/500 responses do not accidentally
   * invalidate a cached session.
   *
   * @param string $body
   *
   * @return bool
   */
  private function mhtmlResponseLooksLikeLoginPage(string $body): bool {
    $markers = [
      'user-login-form',
      'name="name"',
      'name="pass"',
      'name="form_id" value="user_login_form"',
    ];
    foreach ($markers as $marker) {
      if (str_contains($body, $marker)) {
        return TRUE;
      }
    }

    return FALSE;
  }

  /**
   * Removes every script element.
   *
   * @param string $html
   *
   * @return string The HTML without scripts.
   */
  private function removeScriptsForMhtml(string $html): string {
    if ('' === $html) {
      return $html;
    }
    $dom = new \DOMDocument();
    $previous = libxml_use_internal_errors(TRUE);
    // Use a hack to preserve UTF-8
    @$dom->loadHTML('<?xml encoding="utf-8" ?>' . $html);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);

    // The node list is live, so copy it before removing from it.
    foreach (iterator_to_array($dom->getElementsByTagName('script')) as $element) {
      $element->parentNode->removeChild($element);
    }

    return str_replace('<?xml encoding="utf-8" ?>', '', $dom->saveHTML());
  }

  private function makeHtmlAbsoluteForMhtml(string $html, string $base_url): string {
    if (empty($html)) {
      return $html;
    }
    $dom = new \DOMDocument();
    $previous = libxml_use_internal_errors(TRUE);
    // Use a hack to preserve UTF-8
    @$dom->loadHTML('<?xml encoding="utf-8" ?>' . $html);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);

    $attributes = [
      'img' => 'src',
      'script' => 'src',
      'link' => 'href',
      'source' => 'src',
      'video' => 'poster',
      'a' => 'href',
      'form' => 'action',
      'area' => 'href',
      'iframe' => 'src',
      'embed' => 'src',
      'object' => 'data',
    ];

    foreach ($attributes as $tag => $attribute) {
      foreach ($dom->getElementsByTagName($tag) as $element) {
        if ($element->hasAttribute($attribute)) {
          $url = trim($element->getAttribute($attribute));
          if ($url !== '' && !str_starts_with($url, 'data:') && !str_starts_with($url, 'mailto:') && !str_starts_with($url, '#')) {
            $absolute_url = $this->makeAbsoluteUrlForMhtml($url, $base_url);
            if ($absolute_url) {
              $element->setAttribute($attribute, $absolute_url);
            }
          }
        }
      }
    }

    foreach ($dom->getElementsByTagName('*') as $element) {
      if ($element->hasAttribute('style')) {
        $style = $element->getAttribute('style');
        $new_style = preg_replace_callback('/url\((["\']?)([^)"\']+)\1\)/i', function ($matches) use ($base_url) {
          $quote = $matches[1];
          $url = trim($matches[2]);
          if ($url === '' || str_starts_with($url, 'data:')) {
            return $matches[0];
          }
          $absolute_url = $this->makeAbsoluteUrlForMhtml($url, $base_url);

          return "url($quote$absolute_url$quote)";
        }, $style);
        if ($new_style !== $style) {
          $element->setAttribute('style', $new_style);
        }
      }
    }

    foreach ($dom->getElementsByTagName('style') as $element) {
      $css = $element->textContent;
      $new_css = preg_replace_callback('/url\((["\']?)([^)"\']+)\1\)/i', function ($matches) use ($base_url) {
        $quote = $matches[1];
        $url = trim($matches[2]);
        if ($url === '' || str_starts_with($url, 'data:')) {
          return $matches[0];
        }
        $absolute_url = $this->makeAbsoluteUrlForMhtml($url, $base_url);

        return "url($quote$absolute_url$quote)";
      }, $css);
      if ($new_css !== $css) {
        $element->textContent = $new_css;
      }
    }

    $html = $dom->saveHTML();

    return str_replace('<?xml encoding="utf-8" ?>', '', $html);
  }

  /**
   * Finds the files a page needs to look right: styles, icons and media.
   *
   * @param string $html
   * @param string $base_url The URL that relative URLs are relative to.
   *
   * @return string[] Absolute URLs, without duplicates.
   */
  private function extractAssetUrlsFromHtml(string $html, string $base_url): array {
    $urls = [];

    $dom = new \DOMDocument();
    $previous = libxml_use_internal_errors(TRUE);
    @$dom->loadHTML($html);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);

    $attributes = [
      'img' => 'src',
      'link' => 'href',
      'source' => 'src',
      'video' => 'poster',
    ];

    foreach ($attributes as $tag => $attribute) {
      foreach ($dom->getElementsByTagName($tag) as $element) {
        if (!$element->hasAttribute($attribute)) {
          continue;
        }

        // Other links (canonical, shortlink, …) point to whole pages.
        $rel = preg_split('/\s+/', strtolower($element->getAttribute('rel')));
        if ('link' === $tag && !array_intersect(['stylesheet', 'icon'], $rel)) {
          continue;
        }

        $asset_url = trim($element->getAttribute($attribute));
        if ($asset_url === '' || str_starts_with($asset_url, 'data:') || str_starts_with($asset_url, 'mailto:')) {
          continue;
        }

        $absolute_url = $this->makeAbsoluteUrlForMhtml($asset_url, $base_url);
        if ($absolute_url !== NULL) {
          $urls[$absolute_url] = $absolute_url;
        }
      }
    }

    if (preg_match_all('/url\((["\']?)([^)"\']+)\1\)/i', $html, $matches)) {
      foreach ($matches[2] as $asset_url) {
        $asset_url = trim($asset_url);
        if ($asset_url === '' || str_starts_with($asset_url, 'data:')) {
          continue;
        }

        $absolute_url = $this->makeAbsoluteUrlForMhtml($asset_url, $base_url);
        if ($absolute_url !== NULL) {
          $urls[$absolute_url] = $absolute_url;
        }
      }
    }

    return array_values($urls);
  }

  private function makeAbsoluteUrlForMhtml(string $url, string $base_url): ?string {
    if (preg_match('/^https?:\/\//i', $url)) {
      return $url;
    }

    if (str_starts_with($url, '//')) {
      $scheme = parse_url($base_url, PHP_URL_SCHEME) ?: 'https';

      return $scheme . ':' . $url;
    }

    $base_parts = parse_url($base_url);
    if (empty($base_parts['scheme']) || empty($base_parts['host'])) {
      return NULL;
    }

    $origin = $base_parts['scheme'] . '://' . $base_parts['host'];
    if (!empty($base_parts['port'])) {
      $origin .= ':' . $base_parts['port'];
    }

    if (str_starts_with($url, '/')) {
      return $origin . $url;
    }

    $base_path = $base_parts['path'] ?? '/';
    $directory = rtrim(dirname($base_path), '/');
    $absolute_path = $directory . '/' . $url;

    return $origin . $this->normalizePathForMhtml($absolute_path);
  }

  private function normalizePathForMhtml(string $path): string {
    $parts = [];
    foreach (explode('/', $path) as $part) {
      if ($part === '' || $part === '.') {
        continue;
      }

      if ($part === '..') {
        array_pop($parts);
        continue;
      }

      $parts[] = $part;
    }

    return '/' . implode('/', $parts);
  }

  private function buildMhtmlArchive(string $page_url, string $html, string $content_type, array $assets): string {
    $boundary = '----=_NextPart_' . bin2hex(random_bytes(16));
    $date = gmdate('D, d M Y H:i:s') . ' GMT';

    $lines = [
      'From: <Saved by Directio>',
      'Snapshot-Content-Location: ' . $page_url,
      'Subject: ' . $page_url,
      'Date: ' . $date,
      'MIME-Version: 1.0',
      sprintf('Content-Type: multipart/related; type="text/html"; boundary="%s"', $boundary),
      '',
      'This is a multi-part message in MIME format.',
      '',
    ];

    $lines[] = '--' . $boundary;
    $html_content_type = $this->ensureCharsetForMhtml($content_type);
    $lines[] = 'Content-Type: ' . $html_content_type;
    $lines[] = 'Content-Transfer-Encoding: quoted-printable';
    $lines[] = 'Content-Location: ' . $page_url;
    $lines[] = '';
    $lines[] = quoted_printable_encode($html);
    $lines[] = '';

    foreach ($assets as $asset_url => $asset) {
      $lines[] = '--' . $boundary;
      $asset_content_type = $asset['content_type'] ?: 'application/octet-stream';
      $asset_content_type = $this->ensureCharsetForMhtml($asset_content_type);
      $lines[] = 'Content-Type: ' . $asset_content_type;

      if ($this->shouldUseQuotedPrintableForMhtml($asset_content_type)) {
        $lines[] = 'Content-Transfer-Encoding: quoted-printable';
        $lines[] = 'Content-Location: ' . $asset_url;
        $lines[] = '';
        $lines[] = quoted_printable_encode($asset['body']);
      }
      else {
        $lines[] = 'Content-Transfer-Encoding: base64';
        $lines[] = 'Content-Location: ' . $asset_url;
        $lines[] = '';
        $lines[] = rtrim(chunk_split(base64_encode($asset['body'])));
      }
      $lines[] = '';
    }

    $lines[] = '--' . $boundary . '--';
    $lines[] = '';

    return implode("\r\n", $lines);
  }

  private function ensureCharsetForMhtml(string $content_type): string {
    if (stripos($content_type, 'charset=') !== FALSE) {
      return $content_type;
    }
    $text_types = [
      'text/html',
      'text/css',
      'text/plain',
      'application/javascript',
      'application/x-javascript',
      'image/svg+xml',
    ];
    foreach ($text_types as $type) {
      if (stripos($content_type, $type) !== FALSE) {
        return $content_type . '; charset=UTF-8';
      }
    }

    return $content_type;
  }

  /**
   * Determines if a content type should use quoted-printable encoding.
   *
   * @param string $content_type
   *
   * @return bool
   */
  private function shouldUseQuotedPrintableForMhtml(string $content_type): bool {
    $types = [
      'text/html',
      'text/css',
      'text/plain',
      'application/javascript',
      'application/x-javascript',
      'image/svg+xml',
    ];
    foreach ($types as $type) {
      if (stripos($content_type, $type) !== FALSE) {
        return TRUE;
      }
    }

    return FALSE;
  }

}
