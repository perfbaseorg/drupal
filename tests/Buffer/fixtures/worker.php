<?php

/**
 * @file
 * One run of the sender in a process of its own.
 */

use Drupal\Core\Site\Settings;
use GuzzleHttp\Client;
use Perfbase\Drupal\Buffer\Buffering;
use Perfbase\Drupal\Tests\Buffer\Services;

require __DIR__ . '/../../Bootstrap/autoload.php';

$run = json_decode((string) getenv('PERFBASE_WORKER'), TRUE);
new Settings(['file_private_path' => $run['directory'] . '/private']);
$resolver = Services::resolver($run['saved']);
$logger = Services::logger();
$buffering = new Buffering($resolver, Services::connect($run['database']), Services::cache(), $logger, $run['directory'] . '/web', 'sites/default');
$sender = Services::sender($buffering, $resolver, new Client(['verify' => $run['certificate']]));
$buffer = $buffering->buffer();

if ($run['gate'] !== '') {
  touch($run['gate'] . '-' . getmypid());
  while (!file_exists($run['gate'])) {
    usleep(5000);
    clearstatcache();
  }
}

if (function_exists('memory_reset_peak_usage')) {
  memory_reset_peak_usage();
}
$before = memory_get_usage();
$result = $sender->send($buffer);
echo 'sent=', $result['sent'], ' error=', $result['error'], ' peak=', memory_get_peak_usage() - $before, "\n";

exit($result['error'] === NULL ? 0 : 1);
