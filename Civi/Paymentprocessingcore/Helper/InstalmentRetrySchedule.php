<?php

namespace Civi\Paymentprocessingcore\Helper;

/**
 * Works out when an instalment that failed is tried again.
 *
 * With the days 3, 5 and 7, the first retry is 3 days after the first try, the second one is
 * 5 days after that, and the third one is 7 days after that.
 *
 * Nothing is stored for this: the dates of the first and the last try tell how many retries have
 * been made. So every instalment has its own schedule, whatever happens to the others on its plan.
 * Only the days count and not the time, so that a job that runs once a day doesn't miss a day.
 */
final class InstalmentRetrySchedule {

  /**
   * Days after which a retry that was not made is left out.
   *
   * It covers a job that was off for a while, and stops old failures from being charged out of the blue.
   */
  private const GRACE_DAYS = 7;

  /**
   * Constructor.
   *
   * @param array<int> $days
   *   Days to wait before each retry. No days means no retries.
   *
   * @throws \InvalidArgumentException If a wait is shorter than one day.
   */
  public function __construct(private readonly array $days) {
    foreach ($days as $wait) {
      if ($wait < 1) {
        throw new \InvalidArgumentException('The days between tries must be whole numbers of 1 or more');
      }
    }
  }

  /**
   * Gets the number of the next retry.
   *
   * @param string $firstTry
   *   Date of the first try.
   * @param string $lastTry
   *   Date of the last try.
   *
   * @return int|null
   *   1 for the first retry, or NULL if all the retries have been made.
   */
  public function getNextRetryNumber(string $firstTry, string $lastTry): ?int {
    $daysSinceFirstTry = (int) $this->toDay($firstTry)->diff($this->toDay($lastTry))->format('%r%a');
    $retryDay = 0;
    foreach (array_values($this->days) as $index => $wait) {
      $retryDay += $wait;
      if ($daysSinceFirstTry < $retryDay) {
        return $index + 1;
      }
    }

    return NULL;
  }

  /**
   * Gets the day of the next retry.
   *
   * @param string $firstTry
   *   Date of the first try.
   * @param string $lastTry
   *   Date of the last try.
   *
   * @return string|null
   *   Date as Y-m-d, or NULL if all the retries have been made.
   */
  public function getNextRetryDate(string $firstTry, string $lastTry): ?string {
    $retryNumber = $this->getNextRetryNumber($firstTry, $lastTry);
    if ($retryNumber === NULL) {
      return NULL;
    }

    $wait = array_values($this->days)[$retryNumber - 1];

    return $this->toDay($lastTry)->modify("+{$wait} days")->format('Y-m-d');
  }

  /**
   * Whether the next retry has to be made today.
   *
   * @param string $firstTry
   *   Date of the first try.
   * @param string $lastTry
   *   Date of the last try.
   *
   * @return bool
   *   FALSE if it is too early, too late, or if all the retries have been made.
   */
  public function isRetryDue(string $firstTry, string $lastTry): bool {
    $retryDate = $this->getNextRetryDate($firstTry, $lastTry);

    return $retryDate !== NULL
      && $retryDate <= $this->toDay('now')->format('Y-m-d')
      && $retryDate >= $this->toDay('now')->modify('-' . self::GRACE_DAYS . ' days')->format('Y-m-d');
  }

  /**
   * Gets the oldest day a last try can have for its retry to be due today.
   *
   * @return string|null
   *   Date as Y-m-d, or NULL if there are no retries.
   */
  public function getOldestLastTry(): ?string {
    if ($this->days === []) {
      return NULL;
    }

    $days = max($this->days) + self::GRACE_DAYS;

    return $this->toDay('now')->modify("-{$days} days")->format('Y-m-d');
  }

  /**
   * Gets a date without its time.
   */
  private function toDay(string $date): \DateTimeImmutable {
    return (new \DateTimeImmutable($date))->setTime(0, 0);
  }

}
