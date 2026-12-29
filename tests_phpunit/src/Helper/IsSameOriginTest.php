<?php
// SPDX-License-Identifier: BSD-3-Clause

declare(strict_types=1);

namespace AKlump\Directio\Tests\Helper;

use AKlump\Directio\Helper\IsSameOrigin;
use PHPUnit\Framework\TestCase;

/**
 * @covers \AKlump\Directio\Helper\IsSameOrigin
 */
class IsSameOriginTest extends TestCase {

  public static function dataForInvokeProvider(): array {
    return [
      'same host' => ['https://a.com', 'https://a.com/admin?b=c', TRUE],
      'host case is ignored' => ['https://a.com', 'https://A.com/', TRUE],
      'explicit default port' => ['https://a.com', 'https://a.com:443/', TRUE],
      'http upgraded to https' => ['http://a.com', 'https://a.com/', TRUE],
      'https downgraded to http' => ['https://a.com', 'http://a.com/', FALSE],
      'other host' => ['https://a.com', 'https://www.drupal.org/', FALSE],
      'subdomain' => ['https://a.com', 'https://www.a.com/', FALSE],
      'host as a prefix' => ['https://a.com', 'https://a.com.evil.org/', FALSE],
      'host as user info' => ['https://a.com', 'https://a.com@evil.org/', FALSE],
      'other port' => ['http://a.com:8001', 'http://a.com:8002/', FALSE],
      'http upgraded to an unusual port' => ['http://a.com', 'https://a.com:8443/', FALSE],
      'no host' => ['https://a.com', '/admin', FALSE],
      'both invalid' => ['', '', FALSE],
    ];
  }

  /**
   * @dataProvider dataForInvokeProvider
   */
  public function testInvoke(string $trusted, string $url, bool $expected): void {
    $this->assertSame($expected, (new IsSameOrigin())($trusted, $url));
  }

}
