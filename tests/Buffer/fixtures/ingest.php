<?php

/**
 * @file
 * A small ingest over TLS: php ingest.php <port> <folder> <certificate> <key>.
 *
 * Writes what each request held to <folder> and accepts every trace. A file
 * `delay` holds the milliseconds to wait before answering.
 */

[, $port, $folder, $certificate, $key] = $argv;

$context = stream_context_create(['ssl' => ['local_cert' => $certificate, 'local_pk' => $key]]);
$server = stream_socket_server("tls://127.0.0.1:$port", $errno, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
if ($server === FALSE) {
  exit("Cannot listen: $error\n");
}
echo "listening on $port\n";

while (TRUE) {
  $client = @stream_socket_accept($server, 3600);
  if ($client === FALSE) {
    continue;
  }

  $head = [];
  $line = rtrim((string) fgets($client));
  while (($header = rtrim((string) fgets($client))) !== '') {
    [$name, $value] = explode(':', $header, 2);
    $head[strtolower($name)] = trim($value);
  }
  if (strtolower($head['expect'] ?? '') === '100-continue') {
    fwrite($client, "HTTP/1.1 100 Continue\r\n\r\n");
  }

  $length = (int) ($head['content-length'] ?? 0);
  $body = $length > 0 ? (string) stream_get_contents($client, $length) : '';

  $offset = 4;
  $next = static function () use ($body, &$offset): string {
    $size = (int) unpack('N', substr($body, $offset, 4))[1];
    $part = substr($body, $offset + 4, $size);
    $offset += 4 + $size;

    return $part;
  };
  $traces = [];
  $results = [];
  while ($offset < strlen($body)) {
    $header = json_decode($next(), TRUE);
    $payload = $next();
    $traces[] = ['header' => $header, 'sha1' => sha1($payload), 'bytes' => strlen($payload)];
    $results[] = ['id' => $header['id'], 'status' => 202];
  }

  $name = $folder . '/request-' . hrtime(TRUE);
  file_put_contents($name . '.part', json_encode([
    'line' => $line,
    'authorization' => $head['authorization'] ?? '',
    'type' => $head['content-type'] ?? '',
    'magic' => substr($body, 0, 4),
    'traces' => $traces,
  ]));
  rename($name . '.part', $name . '.json');

  clearstatcache();
  if (is_file($folder . '/delay')) {
    usleep((int) file_get_contents($folder . '/delay') * 1000);
  }

  $answer = (string) json_encode(['results' => $results]);
  @fwrite($client, "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: " . strlen($answer) . "\r\nConnection: close\r\n\r\n" . $answer);
  fclose($client);
}
