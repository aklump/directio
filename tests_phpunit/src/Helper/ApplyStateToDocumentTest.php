<?php

namespace AKlump\Directio\Tests\Helper;

use AKlump\Directio\Helper\ApplyStateToDocument;
use AKlump\Directio\Model\Document;
use AKlump\Directio\Model\TaskState;
use DateTimeInterface;
use PHPUnit\Framework\TestCase;

/**
 * @covers \AKlump\Directio\Helper\ApplyStateToDocument
 * @uses \AKlump\Directio\Config\SpecialAttributes
 * @uses \AKlump\Directio\Model\Document
 * @uses \AKlump\Directio\Model\Task
 * @uses \AKlump\Directio\Model\TaskState
 * @uses \AKlump\Directio\TextProcessor\ParseAttributes
 * @uses \AKlump\Directio\TextProcessor\ParseTasks
 * @uses \AKlump\Directio\Model\Heading
 * @uses \AKlump\Directio\TextProcessor\ScanHeadings
 * @uses \AKlump\Directio\TextProcessor\ScanLines
 */
class ApplyStateToDocumentTest extends TestCase {

  const CONTENT = "## Foo {#foo redo=P1D}\n\nfoobar\n";

  public static function dataForInvokeProvider(): array {
    $tests = [];

    // The task was completed and it's not yet time to redo it.
    $tests[] = [
      date_create('2025-01-01T10:55:53-08:00'),
      [
        [
          'id' => 'foo',
          'completed' => '2025-01-01T06:55:53-08:00',
        ],
      ],
      '',
    ];

    // The task is completed, but it's time to redo it.
    $tests[] = [
      date_create('2025-01-23T15:23:37Z'),
      [
        [
          'id' => 'foo',
          'completed' => '2025-01-01T06:55:53-08:00',
        ],
      ],
      self::CONTENT,
    ];


    // The task was never completed.
    $tests[] = [
      date_create('2025-01-23T15:23:37Z'),
      [],
      self::CONTENT,
    ];

    // The task is completed and recurring; its period has just passed,
    // so it reappears.
    $tests[] = [
      date_create('2025-01-02T06:55:54-08:00'),
      [
        [
          'id' => 'foo',
          'completed' => '2025-01-01T06:55:53-08:00',
        ],
      ],
      self::CONTENT,
    ];

    return $tests;
  }

  /**
   * @dataProvider dataForInvokeProvider
   */
  public function testInvoke(DateTimeInterface $now, array $state_array, string $expected) {
    $state = $this->createStateFromArray($state_array);
    $document = new Document();
    $document->setContent(self::CONTENT);
    $result = (new ApplyStateToDocument($now))($state, $document);
    $this->assertSame($expected, $result->getContent());
  }

  public static function dataForDocumentPeriodDecidesProvider(): array {
    return [
      'shorter period: reappears once it has passed' => [
        '2025-01-01T06:57:00-08:00',
        "## Foo {#foo redo=PT1M}\n\nfoobar\n",
        TRUE,
      ],
      'longer period: stays hidden until it has passed' => [
        '2025-02-01T06:55:53-08:00',
        "## Foo {#foo redo=P6M}\n\nfoobar\n",
        FALSE,
      ],
      'no redo: hidden for good' => [
        '2099-01-23T15:23:37Z',
        "## Foo {#foo}\n\nfoobar\n",
        FALSE,
      ],
      'exactly at the end of the period: reappears' => [
        '2025-01-02T06:55:53-08:00',
        "## Foo {#foo redo=P1D}\n\nfoobar\n",
        TRUE,
      ],
    ];
  }

  /**
   * The same completion is hidden or shown by the document's redo period.
   *
   * @dataProvider dataForDocumentPeriodDecidesProvider
   */
  public function testDocumentPeriodDecides(string $now, string $content, bool $is_shown) {
    $state = $this->createStateFromArray([
      [
        'id' => 'foo',
        'completed' => '2025-01-01T06:55:53-08:00',
      ],
    ]);
    $document = (new Document())->setContent($content);
    $result = (new ApplyStateToDocument(date_create($now)))($state, $document);
    $this->assertSame($is_shown ? $content : '', $result->getContent());
  }

  public function testOnlyHiddenTasksAreRemovedFromDocumentWithSeveral() {
    $state = $this->createStateFromArray([
      ['id' => 'a', 'completed' => '2025-01-01T00:00:00Z'],
      ['id' => 'c', 'completed' => '2025-01-01T00:00:00Z'],
      ['id' => 'd', 'completed' => ''],
      ['id' => 'absent', 'completed' => '2025-01-01T00:00:00Z'],
    ]);
    $document = (new Document())->setContent("## A {#a}\n\na\n\n## B {#b}\n\nb\n\n## C {#c redo=P1Y}\n\nc\n\n## D {#d}\n\nd\n");
    $result = (new ApplyStateToDocument(date_create('2025-01-02T00:00:00Z')))($state, $document);
    $this->assertSame("## B {#b}\n\nb\n\n## D {#d}\n\nd\n", $result->getContent());
  }

  /**
   * @param array $state_array
   *
   * @return \AKlump\Directio\Model\TaskStateInterface[]
   */
  private function createStateFromArray(array $state_array): array {
    $state = [];
    foreach ($state_array as $data) {
      $item = new TaskState();
      $item->setId($data['id']);
      $item->setCompleted($data['completed']);
      $state[] = $item;
    }

    return $state;
  }


}
