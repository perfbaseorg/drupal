<?php

namespace Drupal\Core\Config;

if (!class_exists(Config::class)) {
    class Config
    {
        /** @var array<string, mixed> */
        private array $data;

        /**
         * @param array<string, mixed> $data
         */
        public function __construct(array $data = [])
        {
            $this->data = $data;
        }

        public function get(string $key)
        {
            return $this->data[$key] ?? null;
        }

        public function set(string $key, $value): self
        {
            $this->data[$key] = $value;

            return $this;
        }

        public function save(): self
        {
            return $this;
        }
    }
}

if (!interface_exists(ConfigFactoryInterface::class)) {
    interface ConfigFactoryInterface
    {
        public function get($name);

        public function getEditable($name);
    }
}

if (!interface_exists(TypedConfigManagerInterface::class)) {
    interface TypedConfigManagerInterface
    {
    }
}

namespace Drupal\Core\Form;

use Drupal\Core\Config\Config;
use Drupal\Core\Config\ConfigFactoryInterface;

if (!interface_exists(FormStateInterface::class)) {
    interface FormStateInterface
    {
        public function getValue($key, $default = null);
    }
}

if (!class_exists(ConfigFormBase::class)) {
    abstract class ConfigFormBase
    {
        protected ConfigFactoryInterface $configFactory;

        public function __construct(ConfigFactoryInterface $configFactory, $typedConfigManager = null)
        {
            $this->configFactory = $configFactory;
        }

        abstract public function getFormId(): string;

        /**
         * @return array<int, string>
         */
        abstract protected function getEditableConfigNames(): array;

        /**
         * @param array<string, mixed> $form
         * @return array<string, mixed>
         */
        public function buildForm(array $form, FormStateInterface $form_state): array
        {
            return $form;
        }

        /**
         * @param array<string, mixed> $form
         */
        public function submitForm(array &$form, FormStateInterface $form_state): void
        {
        }

        protected function config(string $name): Config
        {
            return $this->configFactory->getEditable($name);
        }

        /**
         * @param array<string, string> $args
         */
        protected function t(string $string, array $args = []): string
        {
            foreach ($args as $key => $value) {
                $string = str_replace($key, $value, $string);
            }

            return $string;
        }
    }
}

namespace Drupal\Core\Site;

if (!class_exists(Settings::class)) {
    class Settings
    {
        /** @var array<string, mixed> */
        private static array $settings = [];

        public static function get(string $name, $default = null)
        {
            return self::$settings[$name] ?? $default;
        }

        /**
         * @param array<string, mixed> $settings
         */
        public static function initialize(array $settings): void
        {
            self::$settings = $settings;
        }
    }
}

namespace Drupal\Core;

if (!interface_exists(CronInterface::class)) {
    interface CronInterface
    {
        public function run();
    }
}

namespace Drupal\Core\Queue;

if (!interface_exists(QueueWorkerInterface::class)) {
    interface QueueWorkerInterface
    {
        public function processItem($data): void;
    }
}

if (!interface_exists(QueueWorkerManagerInterface::class)) {
    interface QueueWorkerManagerInterface
    {
        public function createInstance($plugin_id, array $configuration = []);

        public function getDefinitions(): array;

        public function getDefinition($plugin_id, $exception_on_invalid = true): array;

        public function hasDefinition($plugin_id): bool;
    }
}

namespace Symfony\Component\EventDispatcher;

if (!interface_exists(EventSubscriberInterface::class)) {
    interface EventSubscriberInterface
    {
        public static function getSubscribedEvents(): array;
    }
}

namespace Symfony\Component\DependencyInjection;

if (!interface_exists(ContainerInterface::class)) {
    interface ContainerInterface
    {
        public function get(string $id);
    }
}

namespace Symfony\Component\HttpFoundation;

if (!class_exists(ParameterBag::class)) {
    class ParameterBag
    {
        /** @var array<string, mixed> */
        private array $parameters;

        /**
         * @param array<string, mixed> $parameters
         */
        public function __construct(array $parameters = [])
        {
            $this->parameters = $parameters;
        }

        public function get(string $key, $default = null)
        {
            return $this->parameters[$key] ?? $default;
        }

        public function set(string $key, $value): void
        {
            $this->parameters[$key] = $value;
        }
    }
}

if (!class_exists(Request::class)) {
    class Request
    {
        public ParameterBag $attributes;

        private string $method;

        private string $pathInfo;

        private string $schemeHost;

        /**
         * @param array<string, mixed> $attributes
         */
        public function __construct(string $method = 'GET', string $pathInfo = '/', string $schemeHost = 'https://example.test', array $attributes = [])
        {
            $this->method = $method;
            $this->pathInfo = $pathInfo;
            $this->schemeHost = $schemeHost;
            $this->attributes = new ParameterBag($attributes);
        }

        public function getMethod(): string
        {
            return $this->method;
        }

        public function getPathInfo(): string
        {
            return $this->pathInfo;
        }

        public function getSchemeAndHttpHost(): string
        {
            return $this->schemeHost;
        }
    }
}

if (!class_exists(Response::class)) {
    class Response
    {
        private int $statusCode;

        public function __construct(int $statusCode = 200)
        {
            $this->statusCode = $statusCode;
        }

        public function getStatusCode(): int
        {
            return $this->statusCode;
        }
    }
}

namespace Symfony\Component\HttpKernel;

if (!class_exists(KernelEvents::class)) {
    final class KernelEvents
    {
        public const REQUEST = 'kernel.request';
        public const RESPONSE = 'kernel.response';
        public const EXCEPTION = 'kernel.exception';
        public const TERMINATE = 'kernel.terminate';
    }
}

namespace Symfony\Component\HttpKernel\Event;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

if (!class_exists(RequestEvent::class)) {
    class RequestEvent
    {
        private Request $request;

        private bool $mainRequest;

        public function __construct(Request $request, bool $mainRequest = true)
        {
            $this->request = $request;
            $this->mainRequest = $mainRequest;
        }

        public function getRequest(): Request
        {
            return $this->request;
        }

        public function isMainRequest(): bool
        {
            return $this->mainRequest;
        }
    }
}

if (!class_exists(ResponseEvent::class)) {
    class ResponseEvent extends RequestEvent
    {
        private Response $response;

        public function __construct(Request $request, Response $response, bool $mainRequest = true)
        {
            parent::__construct($request, $mainRequest);
            $this->response = $response;
        }

        public function getResponse(): Response
        {
            return $this->response;
        }
    }
}

if (!class_exists(ExceptionEvent::class)) {
    class ExceptionEvent extends RequestEvent
    {
        private \Throwable $throwable;

        public function __construct(Request $request, \Throwable $throwable, bool $mainRequest = true)
        {
            parent::__construct($request, $mainRequest);
            $this->throwable = $throwable;
        }

        public function getThrowable(): \Throwable
        {
            return $this->throwable;
        }
    }
}

if (!class_exists(TerminateEvent::class)) {
    class TerminateEvent extends ResponseEvent
    {
    }
}

namespace Symfony\Component\Console;

if (!class_exists(ConsoleEvents::class)) {
    final class ConsoleEvents
    {
        public const COMMAND = 'console.command';
        public const ERROR = 'console.error';
        public const TERMINATE = 'console.terminate';
    }
}

namespace Symfony\Component\Console\Command;

if (!class_exists(Command::class)) {
    class Command
    {
        private ?string $name;

        public function __construct(?string $name = null)
        {
            $this->name = $name;
        }

        public function getName(): ?string
        {
            return $this->name;
        }
    }
}

namespace Symfony\Component\Console\Input;

if (!interface_exists(InputInterface::class)) {
    interface InputInterface
    {
        public function getFirstArgument();
    }
}

if (!class_exists(ArrayInput::class)) {
    class ArrayInput implements InputInterface
    {
        /** @var array<int, mixed> */
        private array $arguments;

        /**
         * @param array<int, mixed> $arguments
         */
        public function __construct(array $arguments = [])
        {
            $this->arguments = $arguments;
        }

        public function getFirstArgument()
        {
            return $this->arguments[0] ?? null;
        }
    }
}

namespace Symfony\Component\Console\Event;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;

if (!class_exists(ConsoleCommandEvent::class)) {
    class ConsoleCommandEvent
    {
        private ?Command $command;

        private InputInterface $input;

        public function __construct(?Command $command, InputInterface $input)
        {
            $this->command = $command;
            $this->input = $input;
        }

        public function getCommand(): ?Command
        {
            return $this->command;
        }

        public function getInput(): InputInterface
        {
            return $this->input;
        }
    }
}

if (!class_exists(ConsoleErrorEvent::class)) {
    class ConsoleErrorEvent extends ConsoleCommandEvent
    {
        private \Throwable $error;

        public function __construct(?Command $command, InputInterface $input, \Throwable $error)
        {
            parent::__construct($command, $input);
            $this->error = $error;
        }

        public function getError(): \Throwable
        {
            return $this->error;
        }
    }
}

if (!class_exists(ConsoleTerminateEvent::class)) {
    class ConsoleTerminateEvent extends ConsoleCommandEvent
    {
        private int $exitCode;

        public function __construct(?Command $command, InputInterface $input, int $exitCode)
        {
            parent::__construct($command, $input);
            $this->exitCode = $exitCode;
        }

        public function getExitCode(): int
        {
            return $this->exitCode;
        }
    }
}
