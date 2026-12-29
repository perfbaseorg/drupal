<?php

namespace Perfbase\Drupal\Buffer;

/**
 * Finished traces that wait to be sent.
 *
 * A claimed trace is an array with `key` (how the store finds it again), `id`,
 * `w` (wire version), `v` (extension version), `t` (created at) and `payload`.
 */
abstract class TraceBuffer {

  /**
   * A claim that is not finished within this time is free again.
   */
  public const CLAIM_SECONDS = 120;

  public const BATCH_TRACES = 100;

  /**
   * The ingest's limit on the whole body of a request.
   */
  public const BATCH_BYTES = 16777216;

  /**
   * `PBB1`, before the first trace.
   */
  protected const BODY_BYTES = 4;

  /**
   * Around each payload: two lengths, and a header of 1024 bytes at most.
   */
  private const FRAME_BYTES = 1032;

  /**
   * What a trace adds to the body of a request, at most.
   */
  protected static function bytesInRequest(int $payloadBytes): int {
    return $payloadBytes + self::FRAME_BYTES;
  }

  /**
   * Which buffer this is, for values kept in a cache that servers share.
   */
  abstract public function id(): string;

  /**
   * @param array{id: string, w: int, v: string, t: string} $header
   */
  abstract public function write(array $header, string $payload): void;

  abstract public function count(): int;

  abstract public function bytes(): int;

  /**
   * Claims the oldest free traces for one request. Damaged ones are removed.
   *
   * @return array{traces: array<int, array{key: int|string, id: string, w: int, v: string, t: string, payload: string}>, damaged: int}|null
   *   NULL when nothing is free.
   */
  abstract public function claim(string $token): ?array;

  /**
   * Frees again whatever is still claimed with this token.
   */
  abstract public function release(string $token): void;

  /**
   * @param array<int, int|string> $keys
   */
  abstract public function delete(array $keys): void;

  /**
   * Deletes unclaimed traces older than the given time, returns how many.
   */
  abstract public function expire(int $before): int;

  abstract public function clear(): int;

}
