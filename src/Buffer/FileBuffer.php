<?php

namespace Perfbase\Drupal\Buffer;

/**
 * One file per trace: a JSON header line, then the payload.
 *
 * The name starts with the time in microseconds. A run claims a file by
 * renaming it to `<name>.claim-<until>-<token>`, which only one run can do.
 *
 * Plain PHP file functions, not Drupal's file system service: sending relies on
 * rename() being atomic, and the service copies when a rename fails.
 */
class FileBuffer extends TraceBuffer {

  private const NAME = '/^((\d{16})-[0-9a-f-]+\.trace)(?:\.claim-(\d+)-(\w+))?$/';

  /**
   * A file that is still being written: only names of ours are ever deleted.
   */
  private const TEMPORARY = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\.tmp$/';

  private const IGNORE = "*\n";

  private string $directory;

  public function __construct(string $directory) {
    $this->directory = rtrim($directory, '/');
  }

  public function id(): string {
    // Each server has its own files, so its own values in a shared cache.
    return 'file:' . gethostname() . ':' . $this->directory;
  }

  public function write(array $header, string $payload): void {
    $this->createDirectory();

    $data = json_encode($header + ['s' => strlen($payload)]) . "\n" . $payload;
    $temporary = $this->directory . '/' . $header['id'] . '.tmp';
    $name = number_format(microtime(TRUE), 6, '', '') . '-' . $header['id'] . '.trace';

    try {
      if (@file_put_contents($temporary, $data) !== strlen($data)) {
        throw new BufferException('Short write');
      }
      @chmod($temporary, 0600);
      if (!@rename($temporary, $this->directory . '/' . $name)) {
        throw new BufferException('Cannot rename the trace file');
      }
    }
    finally {
      // Still there only if something above failed.
      if (is_file($temporary)) {
        @unlink($temporary);
      }
    }
  }

  public function count(): int {
    return count($this->files());
  }

  public function bytes(): int {
    $bytes = 0;
    foreach (array_keys($this->files()) as $path) {
      // Another run may have taken it in the meantime.
      $bytes += (int) @filesize($path);
    }

    return $bytes;
  }

  public function newest(): ?string {
    $path = array_key_last($this->files());
    $content = $path === NULL ? FALSE : @file_get_contents($path);
    $header = $content === FALSE ? FALSE : strpos($content, "\n");

    return $content === FALSE || $header === FALSE ? NULL : substr($content, $header + 1);
  }

  public function claim(string $token): ?array {
    $now = time();
    $traces = [];
    $damaged = 0;
    $bytes = self::BODY_BYTES;
    $claimed = 0;

    foreach ($this->files() as $path => $file) {
      if ($file['token'] === $token || $file['until'] > $now) {
        continue;
      }

      // The file's size, a little more than its payload's.
      $bytes += self::bytesInRequest((int) @filesize($path));
      if ($claimed === self::BATCH_TRACES || ($claimed > 0 && $bytes > self::BATCH_BYTES)) {
        break;
      }

      $mine = $this->directory . '/' . $file['name'] . '.claim-' . ($now + self::CLAIM_SECONDS) . '-' . $token;
      if (!@rename($path, $mine)) {
        continue;
      }
      $claimed++;

      $handle = @fopen($mine, 'rb');
      if ($handle === FALSE) {
        // Unreadable is not damaged: leave it.
        continue;
      }

      // Read in two parts, so that the payload is in memory once.
      $header = json_decode((string) fgets($handle), TRUE);
      $payload = (string) stream_get_contents($handle);
      fclose($handle);

      if (
        !is_array($header)
        || !is_string($header['id'] ?? NULL)
        || !is_int($header['w'] ?? NULL)
        || !is_string($header['v'] ?? NULL)
        || !is_string($header['t'] ?? NULL)
        || $payload === ''
        || ($header['s'] ?? NULL) !== strlen($payload)
        || self::header(['id' => $header['id'], 'w' => $header['w'], 'v' => $header['v'], 't' => $header['t']]) === NULL
      ) {
        @unlink($mine);
        $damaged++;
        continue;
      }

      $traces[] = [
        'key' => $mine,
        'id' => $header['id'],
        'w' => $header['w'],
        'v' => $header['v'],
        't' => $header['t'],
        'payload' => $payload,
      ];
    }

    return $claimed === 0 ? NULL : ['traces' => $traces, 'damaged' => $damaged];
  }

  public function release(string $token): void {
    foreach ($this->files() as $path => $file) {
      if ($file['token'] === $token) {
        @rename($path, $this->directory . '/' . $file['name']);
      }
    }
  }

  public function delete(array $keys): void {
    foreach ($keys as $key) {
      @unlink((string) $key);
    }
  }

  public function expire(int $before): int {
    $expired = 0;
    foreach ($this->files() as $path => $file) {
      if ($file['until'] <= time() && $file['time'] < $before && @unlink($path)) {
        $expired++;
      }
    }

    // Left behind by a process that was killed while writing.
    foreach ($this->temporaryFiles() as $path) {
      if ((int) @filemtime($path) < time() - 3600) {
        @unlink($path);
      }
    }

    return $expired;
  }

  public function clear(): int {
    $cleared = 0;
    foreach (array_keys($this->files()) as $path) {
      $cleared += @unlink($path) ? 1 : 0;
    }
    $this->delete($this->temporaryFiles());

    return $cleared;
  }

  /**
   * Removes the traces and, when nothing else is in it, the folder.
   */
  public function remove(): void {
    if (!is_dir($this->directory)) {
      return;
    }

    $this->clear();
    // Only the one written here.
    if (@file_get_contents($this->directory . '/.gitignore') === self::IGNORE) {
      @unlink($this->directory . '/.gitignore');
    }
    @rmdir($this->directory);
  }

  private function createDirectory(): void {
    if (is_dir($this->directory)) {
      return;
    }

    // Another request may create it at the same moment.
    if (!@mkdir($this->directory, 0700, TRUE) && !is_dir($this->directory)) {
      throw new BufferException('Cannot create the trace folder');
    }

    @chmod($this->directory, 0700);
    @file_put_contents($this->directory . '/.gitignore', self::IGNORE);
  }

  /**
   * Waiting traces, oldest first, keyed by path.
   *
   * @return array<string, array{name: string, time: int, until: int, token: string}>
   */
  private function files(): array {
    if (!is_dir($this->directory)) {
      return [];
    }

    $names = @scandir($this->directory);
    if ($names === FALSE) {
      throw new BufferException('Cannot read the trace folder. Send as the user of your web server.');
    }

    $files = [];
    foreach ($names as $name) {
      if (preg_match(self::NAME, $name, $match) === 1) {
        $files[$this->directory . '/' . $name] = [
          'name' => $match[1],
          'time' => (int) substr($match[2], 0, -6),
          'until' => (int) ($match[3] ?? 0),
          'token' => $match[4] ?? '',
        ];
      }
    }

    return $files;
  }

  /**
   * @return array<int, string>
   */
  private function temporaryFiles(): array {
    $paths = glob($this->directory . '/*.tmp') ?: [];

    return array_values(array_filter($paths, static fn (string $path): bool => preg_match(self::TEMPORARY, basename($path)) === 1));
  }

}
