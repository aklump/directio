<?php

namespace AKlump\Directio\Helper;

use AKlump\Directio\Config\SpecialAttributes;
use AKlump\Directio\Model\DocumentInterface;
use AKlump\Directio\Model\Task;
use DateInterval;
use DateTimeInterface;

/**
 * Removes the tasks that are completed and not yet due again.
 *
 * The state only says when a task was last completed. How long it stays
 * hidden comes from the document, so a changed "redo" applies at once.
 */
final class ApplyStateToDocument {

  private DateTimeInterface $now;

  /**
   * @param \DateTimeInterface $now The moment to measure redo periods against.
   */
  public function __construct(DateTimeInterface $now) {
    $this->now = $now;
  }

  /**
   * @param \AKlump\Directio\Model\TaskStateInterface[] $state
   * @param \AKlump\Directio\Model\DocumentInterface $document A document that
   *   has passed ValidateTaskSyntax, so its redo periods are valid.
   *
   * @return \AKlump\Directio\Model\DocumentInterface A new document without
   *   the hidden tasks.
   */
  public function __invoke(array $state, DocumentInterface $document): DocumentInterface {
    $completed = [];
    foreach ($state as $task_state) {
      $completed[$task_state->getId()] = $task_state->getCompleted();
    }

    return $document->withoutTasksMatching(function (Task $task) use ($completed): bool {
      $attributes = $task->getAttributes();

      return $this->isHidden(
        $completed[SpecialAttributes::extractId($attributes)] ?? '',
        SpecialAttributes::extractExpires($attributes)
      );
    });
  }

  /**
   * @param string $completed When the task was last completed, or ''.
   * @param string|null $redo The document's redo period, or NULL for none.
   *
   * @return bool TRUE if the task should be left out of the document.
   */
  private function isHidden(string $completed, ?string $redo): bool {
    if ('' === $completed) {
      return FALSE;                                    // never done: keep
    }
    if (NULL === $redo) {
      return TRUE;                                      // done once, no redo: hidden for good
    }

    // Recurring: hidden until the period has passed.
    return date_create($completed)->add(new DateInterval($redo)) > $this->now;
  }

}
