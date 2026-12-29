<?php

namespace Perfbase\Drupal\Buffer;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\ConditionInterface;

/**
 * One row per trace. Every step is a single statement: no transaction and no
 * lock is held while a trace is sent.
 *
 * On PostgreSQL Drupal puts a savepoint around each statement that runs inside
 * a transaction, so a failure here leaves the application's transaction usable.
 */
class DatabaseBuffer extends TraceBuffer {

  public const TABLE = 'perfbase_traces';

  /**
   * How much payload is fetched at once: MySQL holds a whole result in memory.
   */
  private const FETCH_BYTES = 2097152;

  private Connection $database;

  public function __construct(Connection $database) {
    $this->database = $database;
  }

  public function id(): string {
    return 'database';
  }

  public function write(array $header, string $payload): void {
    $this->database->insert(self::TABLE)->fields([
      'uuid' => $header['id'],
      'payload' => $payload,
      'extension_version' => $header['v'],
      'wire_version' => $header['w'],
      'created_at' => $header['t'],
      'size' => strlen($payload),
    ])->execute();
  }

  public function count(): int {
    $query = $this->database->select(self::TABLE, 't')->countQuery();

    return $this->number($query->execute()?->fetchField());
  }

  public function bytes(): int {
    $query = $this->database->select(self::TABLE, 't');
    $query->addExpression('SUM([t].[size])');

    return $this->number($query->execute()?->fetchField());
  }

  public function newest(): ?string {
    $payload = $this->database->select(self::TABLE, 't')
      ->fields('t', ['payload'])
      ->orderBy('t.created_at', 'DESC')
      ->orderBy('t.id', 'DESC')
      ->range(0, 1)
      ->execute()?->fetchField();

    return is_string($payload) && $payload !== '' ? $payload : NULL;
  }

  public function claim(string $token): ?array {
    $now = time();
    $query = $this->database->select(self::TABLE, 't')
      ->fields('t', ['id', 'size'])
      ->condition($this->free($now))
      ->orderBy('t.created_at')
      ->orderBy('t.id')
      ->range(0, self::BATCH_TRACES);
    $candidates = $query->execute()?->fetchAll() ?? [];

    if ($candidates === []) {
      return NULL;
    }

    $ids = [];
    $bytes = self::BODY_BYTES;
    $groups = [];
    $group = 0;
    $groupBytes = 0;
    foreach ($candidates as $row) {
      $size = (int) $row->size;
      $bytes += self::bytesInRequest($size);
      if ($ids !== [] && $bytes > self::BATCH_BYTES) {
        break;
      }

      if ($groupBytes > 0 && $groupBytes + $size > self::FETCH_BYTES) {
        $group++;
        $groupBytes = 0;
      }
      $groupBytes += $size;
      $ids[] = $groups[$group][] = (int) $row->id;
    }

    // The condition is checked again on each row, so another run cannot claim
    // it too.
    $this->database->update(self::TABLE)
      ->fields(['claim' => $token, 'claimed_until' => $now + self::CLAIM_SECONDS])
      ->condition('id', $ids, 'IN')
      ->condition($this->free($now))
      ->execute();

    $traces = [];
    $damaged = [];
    foreach ($groups as $group) {
      $rows = $this->database->select(self::TABLE, 't')
        ->fields('t')
        ->condition('t.id', $group, 'IN')
        ->condition('t.claim', $token)
        ->orderBy('t.created_at')
        ->orderBy('t.id')
        ->execute()?->fetchAll() ?? [];

      // Each row is let go once read.
      while (($row = array_shift($rows)) !== NULL) {
        $payload = (string) $row->payload;

        $trace = [
          'key' => (int) $row->id,
          'id' => (string) $row->uuid,
          'w' => (int) $row->wire_version,
          'v' => (string) $row->extension_version,
          't' => (string) $row->created_at,
          'payload' => $payload,
        ];

        if (
          $payload === ''
          || strlen($payload) !== (int) $row->size
          || $trace['id'] === ''
          || $trace['v'] === ''
          || $trace['w'] <= 0
          || self::header($trace) === NULL
        ) {
          $damaged[] = $trace['key'];
          continue;
        }

        $traces[] = $trace;
      }
    }

    $this->delete($damaged);

    return ['traces' => $traces, 'damaged' => count($damaged)];
  }

  public function release(string $token): void {
    $this->database->update(self::TABLE)
      ->fields(['claim' => NULL, 'claimed_until' => NULL])
      ->condition('claim', $token)
      ->execute();
  }

  public function delete(array $keys): void {
    if ($keys !== []) {
      $this->database->delete(self::TABLE)->condition('id', $keys, 'IN')->execute();
    }
  }

  public function expire(int $before): int {
    return (int) $this->database->delete(self::TABLE)
      ->condition($this->free(time()))
      ->condition('created_at', gmdate('Y-m-d\TH:i:s\Z', $before), '<')
      ->execute();
  }

  public function clear(): int {
    return (int) $this->database->delete(self::TABLE)->execute();
  }

  /**
   * A value from the database: a number, or NULL for a sum over nothing.
   */
  private function number(mixed $value): int {
    return is_numeric($value) ? (int) $value : 0;
  }

  /**
   * The condition for a row that no run holds.
   */
  private function free(int $now): ConditionInterface {
    return $this->database->condition('OR')
      ->isNull('claim')
      ->condition('claimed_until', $now, '<=');
  }

}
