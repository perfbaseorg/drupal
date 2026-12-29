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
   * The ingest refuses the whole request over a longer header.
   */
  private const HEADER_BYTES = 1024;

  /**
   * Around each payload: two lengths of 4 bytes and the header.
   */
  private const FRAME_BYTES = self::HEADER_BYTES + 8;

  /**
   * What a trace adds to the body of a request, at most.
   */
  protected static function bytesInRequest(int $payloadBytes): int {
    return $payloadBytes + self::FRAME_BYTES;
  }

  /**
   * The header of a trace in a request.
   *
   * @param array{id: string, w: int, v: string, t: string} $trace
   *
   * @return string|null
   *   NULL when the ingest could never read it.
   */
  public static function header(array $trace): ?string {
    $header = json_encode(['id' => $trace['id'], 'w' => $trace['w'], 'v' => $trace['v'], 't' => $trace['t']]);

    return $header === FALSE || strlen($header) > self::HEADER_BYTES ? NULL : $header;
  }

  /**
   * What may be said about a failure.
   *
   * A database error, for one, quotes the whole trace.
   */
  public static function reason(\Throwable $exception): string {
    return $exception instanceof BufferException ? $exception->getMessage() : get_class($exception);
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
   * The payload of the trace that came last, left where it is.
   */
  abstract public function newest(): ?string;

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
