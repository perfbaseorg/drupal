<?php

namespace Perfbase\Drupal\Tests\Bootstrap;

use Drupal\Core\Config\ConfigFactoryOverrideInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Form\FormState;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Queue\QueueWorkerInterface;
use Drupal\Core\Queue\QueueWorkerManagerInterface;
use Perfbase\Drupal\Runtime\PerfbaseFactoryInterface;
use Perfbase\SDK\Extension\ExtensionInterface;
use Perfbase\SDK\Http\HttpClientInterface;
use Perfbase\SDK\Perfbase;
use Perfbase\SDK\SubmitResult;

/**
 *
 */
class FakeConfig {
  /**
   * @var array<string, mixed> */
  private array $data;

  /**
   * @param array<string, mixed> $data
   */
  public function __construct(array $data = []) {
    $this->data = $data;
  }

  /**
   *
   */
  public function get(string $key) {
    return $this->data[$key] ?? NULL;
  }

  /**
   *
   */
  public function set(string $key, $value): self {
    $this->data[$key] = $value;

    return $this;
  }

  /**
   *
   */
  public function save(): self {
    return $this;
  }

}

/**
 *
 */
class ArrayConfigFactory implements ConfigFactoryInterface {
  /**
   * @var array<string, FakeConfig> */
  private array $configs = [];

  /**
   * @param array<string, array<string, mixed>> $data
   */
  public function __construct(array $data = []) {
    foreach ($data as $name => $values) {
      $this->configs[$name] = new FakeConfig($values);
    }
  }

  /**
   *
   */
  public function get($name) {
    if (!isset($this->configs[$name])) {
      $this->configs[$name] = new FakeConfig([]);
    }

    return $this->configs[$name];
  }

  /**
   *
   */
  public function getEditable($name) {
    return $this->get($name);
  }

  /**
   *
   */
  public function loadMultiple(array $names) {
    $configs = [];
    foreach ($names as $name) {
      $configs[$name] = $this->get($name);
    }

    return $configs;
  }

  /**
   *
   */
  public function reset($name = NULL) {
    if ($name === NULL) {
      $this->configs = [];
    }
    else {
      unset($this->configs[$name]);
    }

    return $this;
  }

  /**
   *
   */
  public function rename($old_name, $new_name) {
    if (isset($this->configs[$old_name])) {
      $this->configs[$new_name] = $this->configs[$old_name];
      unset($this->configs[$old_name]);
    }

    return $this;
  }

  /**
   *
   */
  public function getCacheKeys() {
    return ['test-config-factory'];
  }

  /**
   *
   */
  public function clearStaticCache() {
    return $this;
  }

  /**
   *
   */
  public function listAll($prefix = '') {
    $names = array_keys($this->configs);
    if ($prefix === '') {
      return $names;
    }

    return array_values(array_filter($names, static function (string $name) use ($prefix): bool {
        return strpos($name, $prefix) === 0;
    }));
  }

  /**
   *
   */
  public function addOverride(ConfigFactoryOverrideInterface $config_factory_override) {
  }

}

/**
 *
 */
class FakePerfbaseFactory implements PerfbaseFactoryInterface {
  private ?Perfbase $client;

  public function __construct(?Perfbase $client) {
    $this->client = $client;
  }

  /**
   *
   */
  public function getClient(): ?Perfbase {
    return $this->client;
  }

}

/**
 *
 */
class TestPerfbase extends Perfbase {
  /**
   * @var array<int, string> */
  public array $started = [];

  /**
   * @var array<int, string> */
  public array $stopped = [];

  /**
   * @var array<string, string> */
  public array $attributes = [];

  public bool $extensionAvailable = TRUE;

  public SubmitResult $submitResult;

  public int $submitCalls = 0;

  public int $resetCalls = 0;

  public ?\Throwable $submitException = NULL;

  public function __construct() {
    $this->submitResult = SubmitResult::success();
  }

  /**
   * @param array<string, string> $attributes
   */
  public function startTraceSpan(string $spanName, array $attributes = []): void {
    $this->started[] = $spanName;
  }

  /**
   *
   */
  public function stopTraceSpan(string $spanName): bool {
    $this->stopped[] = $spanName;

    return TRUE;
  }

  /**
   *
   */
  public function submitTrace(): SubmitResult {
    $this->submitCalls++;

    if ($this->submitException !== NULL) {
      throw $this->submitException;
    }

    return $this->submitResult;
  }

  /**
   *
   */
  public function setAttribute(string $key, string $value): void {
    $this->attributes[$key] = $value;
  }

  /**
   *
   */
  public function isExtensionAvailable(): bool {
    return $this->extensionAvailable;
  }

  /**
   *
   */
  public function reset(): void {
    $this->resetCalls++;
  }

}

if (class_exists(FormState::class)) {

  /**
   *
   */
  class TestFormState extends FormState {

    /**
     * @param array<string, mixed> $values
     */
    public function __construct(array $values) {
      $this->setValues($values);
    }

  }
}
else {

  /**
   *
   */
  class TestFormState implements FormStateInterface {
    /**
     * @var array<string, mixed> */
    private array $values;

    /**
     * @param array<string, mixed> $values
     */
    public function __construct(array $values) {
      $this->values = $values;
    }

    /**
     *
     */
    public function getValue($key, $default = NULL) {
      return $this->values[$key] ?? $default;
    }

    /**
     *
     */
    public function setErrorByName($name, $message = '') {
      return $this;
    }

    /**
     *
     */
    public function clearErrors() {
      return $this;
    }

    /**
     *
     */
    public function getErrors() {
      return [];
    }

  }
}

/**
 *
 */
class DummyQueueWorker implements QueueWorkerInterface {
  /**
   * @var array<int, mixed> */
  public array $processed = [];

  /**
   *
   */
  public function getPluginId(): string {
    return 'dummy.worker';
  }

  /**
   * @return array<string, mixed>
   */
  public function getPluginDefinition(): array {
    return ['id' => 'dummy.worker'];
  }

  /**
   *
   */
  public function processItem($data): void {
    $this->processed[] = $data;
  }

}

/**
 *
 */
class ThrowingQueueWorker implements QueueWorkerInterface {

  /**
   *
   */
  public function getPluginId(): string {
    return 'throwing.worker';
  }

  /**
   * @return array<string, mixed>
   */
  public function getPluginDefinition(): array {
    return ['id' => 'throwing.worker'];
  }

  /**
   *
   */
  public function processItem($data): void {
    throw new \RuntimeException('queue failed');
  }

}

/**
 *
 */
class FakeQueueWorkerManager implements QueueWorkerManagerInterface {
  private QueueWorkerInterface $worker;

  public function __construct(QueueWorkerInterface $worker) {
    $this->worker = $worker;
  }

  /**
   * @param array<string, mixed> $configuration
   */
  public function createInstance($plugin_id, array $configuration = []) {
    return $this->worker;
  }

  /**
   * @return array<string, mixed>
   */
  public function getDefinitions(): array {
    return ['test_worker' => ['id' => 'test_worker']];
  }

  /**
   * @return array<string, mixed>
   */
  public function getDefinition($plugin_id, $exception_on_invalid = TRUE): array {
    return ['id' => $plugin_id];
  }

  /**
   *
   */
  public function hasDefinition($plugin_id): bool {
    return $plugin_id === 'test_worker';
  }

  /**
   *
   */
  public function getInstance(array $options) {
    return $options;
  }

}

/**
 * Collects calls and attributes until reset(), as the real extension does.
 */
class CollectingExtension implements ExtensionInterface {
  /**
   * @var array<int, string> */
  public array $calls = [];

  /**
   * @var array<string, string> */
  public array $attributes = [];

  public ?string $throwOnAttribute = NULL;

  /**
   *
   */
  public function call(string $name): void {
    $this->calls[] = $name;
  }

  /**
   *
   */
  public function isAvailable(): bool {
    return TRUE;
  }

  /**
   *
   */
  public function startSpan(string $spanName, int $flags, array $attributes = []): void {
  }

  /**
   *
   */
  public function stopSpan(string $spanName): void {
  }

  /**
   *
   */
  public function getSpanData(string $spanName = ''): string {
    return (string) json_encode(['calls' => $this->calls, 'attributes' => $this->attributes]);
  }

  /**
   *
   */
  public function getVersion(): string {
    return '0.1.0';
  }

  /**
   *
   */
  public function getWireVersion(): int {
    return 1;
  }

  /**
   *
   */
  public function getFlags(): int {
    return 0;
  }

  /**
   *
   */
  public function setAttribute(string $key, string $value): void {
    if ($key === $this->throwOnAttribute) {
      throw new \RuntimeException('attribute rejected');
    }

    $this->attributes[$key] = $value;
  }

  /**
   *
   */
  public function reset(): void {
    $this->calls = [];
    $this->attributes = [];
  }

}

/**
 * Answers with the scripted statuses or exceptions, then 202.
 */
class ScriptedHttpClient implements HttpClientInterface {
  /**
   * @var array<int, mixed> */
  public array $responses = [];

  /**
   * @var array<int, array{calls: array<int, string>, attributes: array<string, string>}> */
  public array $traces = [];

  /**
   * @param array<string, mixed> $options
   */
  public function post(string $uri, array $options = []): SubmitResult {
    $this->traces[] = json_decode((string) $options['body'], TRUE);
    $response = array_shift($this->responses) ?? 202;

    if ($response instanceof \Throwable) {
      throw $response;
    }

    return $response === 202
      ? SubmitResult::success($response)
      : SubmitResult::retryableFailure($response, 'refused');
  }

}
