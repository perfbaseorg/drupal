<?php

namespace Perfbase\Drupal\Buffer;

use Drupal\Core\State\StateInterface;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Psr7\Stream;
use GuzzleHttp\Psr7\Utils;
use Perfbase\Drupal\Config\ConfigResolver;
use Perfbase\SDK\Config;
use Perfbase\SDK\Exception\PerfbaseInvalidConfigException;

/**
 * Sends the waiting traces to Perfbase in bulk, for Drush and for cron.
 */
class Sender {

  private const RUN_SECONDS = 50;

  /**
   * Cron has other work to do.
   */
  private const CRON_SECONDS = 30;

  /**
   * A request holds up to 16 MB. With the run above it stays within the claim.
   */
  private const UPLOAD_SECONDS = 60;

  /**
   * The ingest will never take such a trace, so it is not kept.
   */
  private const REFUSED = [400, 413, 415, 422];

  private Buffering $buffering;

  private ConfigResolver $configResolver;

  private ClientInterface $httpClient;

  private StateInterface $state;

  public function __construct(
    Buffering $buffering,
    ConfigResolver $configResolver,
    ClientInterface $httpClient,
    StateInterface $state,
  ) {
    $this->buffering = $buffering;
    $this->configResolver = $configResolver;
    $this->httpClient = $httpClient;
    $this->state = $state;
  }

  /**
   * Sends what is waiting when `sending.every_minutes` have passed.
   */
  public function cron(): void {
    $minutes = $this->configResolver->getConfig()['sending']['every_minutes'];
    $buffer = $this->buffering->buffer();

    if ($buffer === NULL || $minutes <= 0) {
      return;
    }

    // Each server has its own files, so its own time of the last run.
    $key = 'perfbase.last_send.' . hash('sha256', $buffer->id());
    $now = time();
    // Half a minute early counts: cron does not start on the second.
    $last = $this->state->get($key);
    if ($now - (is_int($last) ? $last : 0) < $minutes * 60 - 30) {
      return;
    }
    $this->state->set($key, $now);

    $this->send($buffer, self::CRON_SECONDS);
  }

  /**
   * Sends batches, oldest first. Failures are logged here.
   *
   * @return array{sent: int, error: string|null}
   *   How many traces the ingest accepted, and why the run stopped early.
   */
  public function send(TraceBuffer $buffer, int $seconds = self::RUN_SECONDS): array {
    $sent = 0;

    try {
      $error = $this->run($buffer, $seconds, $sent);
    }
    catch (\Throwable $exception) {
      $error = sprintf('sending failed (%s), the traces are kept.', get_class($exception));
    }

    if ($error !== NULL) {
      $this->buffering->log($error);
    }

    return ['sent' => $sent, 'error' => $error];
  }

  /**
   * @return string|null
   *   Why the run stopped early.
   */
  private function run(TraceBuffer $buffer, int $seconds, int &$sent): ?string {
    $started = time();
    $token = bin2hex(random_bytes(16));
    $maxAge = (int) ($this->configResolver->getConfig()['sending']['max_age_hours'] * 3600);

    $expired = $buffer->expire($started - $maxAge);
    if ($expired > 0) {
      $this->buffering->log(sprintf('deleted %d traces that were too old to send.', $expired));
    }

    $options = $this->configResolver->getSdkConfig();
    if ($options['api_key'] === '') {
      return 'no API key is set, the traces are kept.';
    }
    try {
      // The same checks as for a trace sent at once, such as HTTPS only.
      $config = Config::fromArray($options);
    }
    catch (PerfbaseInvalidConfigException $exception) {
      return $exception->getMessage() . '. The traces are kept.';
    }

    try {
      while (time() - $started < $seconds && ($batch = $buffer->claim($token)) !== NULL) {
        if ($batch['damaged'] > 0) {
          $this->buffering->log(sprintf('removed %d damaged traces.', $batch['damaged']));
        }

        // Move, do not copy: sendBatch() frees each payload as it goes.
        $traces = $batch['traces'];
        unset($batch);

        if ($traces === []) {
          continue;
        }

        $error = $this->sendBatch($buffer, $config, $traces, $sent);
        if ($error !== NULL) {
          return $error;
        }
      }
    }
    finally {
      // What was not accepted waits for the next run.
      $buffer->release($token);
      $this->buffering->renewCachedBytes($buffer);
    }

    return NULL;
  }

  /**
   * @param array<int, array{key: int|string, id: string, w: int, v: string, t: string, payload?: string}> $traces
   *
   * @return string|null
   *   Why the run has to stop.
   */
  private function sendBatch(TraceBuffer $buffer, Config $config, array &$traces, int &$sent): ?string {
    $options = [
      'headers' => [
        'Authorization' => 'Bearer ' . $config->getApiKey(),
        'Content-Type' => 'application/vnd.perfbase.batch',
      ],
      'body' => $this->body($traces),
      'allow_redirects' => FALSE,
      'http_errors' => FALSE,
      // The configured timeout is made for one trace: here it bounds the
      // connecting only.
      'connect_timeout' => $config->getTimeout(),
      'timeout' => self::UPLOAD_SECONDS,
    ];
    // Without one of its own, the site's proxy setting applies.
    if ($config->getProxy() !== NULL) {
      $options['proxy'] = $config->getProxy();
    }

    try {
      $response = $this->httpClient->request('POST', rtrim($config->getApiUrl(), '/') . '/v1/submit', $options);
    }
    catch (\Throwable $exception) {
      return 'no answer from the ingest, the traces are kept.';
    }

    $status = $response->getStatusCode();
    $answer = $status === 200 ? json_decode((string) $response->getBody(), TRUE) : NULL;
    $results = is_array($answer) ? ($answer['results'] ?? NULL) : NULL;

    // A trace too large even on its own can never be sent, and would block the
    // rest.
    if ($status === 413 && count($traces) === 1) {
      $results = [['id' => reset($traces)['id'], 'status' => 413]];
    }

    if (!is_array($results)) {
      return sprintf('the ingest answered %d, the traces are kept.', $status);
    }

    $statuses = array_column($results, 'status', 'id');
    $accepted = [];
    $refused = [];

    foreach ($traces as $trace) {
      $code = $statuses[$trace['id']] ?? NULL;

      if ($code === 202) {
        $accepted[] = $trace['key'];
      }
      elseif (is_int($code) && in_array($code, self::REFUSED, TRUE)) {
        $refused[] = $trace['key'];
        $this->buffering->log(sprintf('the ingest refused trace %s (%d), it is deleted.', $trace['id'], $code));
      }
    }

    $buffer->delete(array_merge($accepted, $refused));
    $sent += count($accepted);

    // Nothing got through: more requests would only get the same answer.
    if ($accepted === [] && $refused === []) {
      return 'the ingest took no trace, they are kept.';
    }

    return NULL;
  }

  /**
   * The request body, in a stream that goes to disk beyond 2 MB.
   *
   * Each payload is let go once written, so it is never held twice.
   *
   * @param array<int, array{key: int|string, id: string, w: int, v: string, t: string, payload?: string}> $traces
   */
  private function body(array &$traces): Stream {
    $body = new Stream(Utils::tryFopen('php://temp', 'w+b'));
    $write = static function (string $bytes) use ($body): void {
      if ($body->write($bytes) !== strlen($bytes)) {
        throw new \RuntimeException('No room to build the request');
      }
    };

    $write('PBB1');
    foreach (array_keys($traces) as $i) {
      $payload = $traces[$i]['payload'] ?? '';
      unset($traces[$i]['payload']);
      $header = (string) json_encode([
        'id' => $traces[$i]['id'],
        'w' => $traces[$i]['w'],
        'v' => $traces[$i]['v'],
        't' => $traces[$i]['t'],
      ]);
      $write(pack('N', strlen($header)) . $header . pack('N', strlen($payload)));
      $write($payload);
      unset($payload);
    }
    $body->rewind();

    return $body;
  }

}
