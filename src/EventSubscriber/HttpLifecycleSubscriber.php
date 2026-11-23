<?php

namespace Perfbase\Drupal\EventSubscriber;

use Drupal\Core\Session\AccountInterface;
use Perfbase\Drupal\Config\ConfigResolver;
use Perfbase\Drupal\Lifecycle\HttpRequestLifecycle;
use Perfbase\Drupal\Runtime\ActiveLifecycleRegistry;
use Perfbase\Drupal\Runtime\PerfbaseFactoryInterface;
use Perfbase\Drupal\Support\ErrorHandler;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 *
 */
class HttpLifecycleSubscriber implements EventSubscriberInterface {
  private const KEY = 'http.main';

  private PerfbaseFactoryInterface $factory;

  private ConfigResolver $configResolver;

  private ErrorHandler $errorHandler;

  private ActiveLifecycleRegistry $registry;

  private ?AccountInterface $currentUser;

  public function __construct(
    PerfbaseFactoryInterface $factory,
    ConfigResolver $configResolver,
    ErrorHandler $errorHandler,
    ActiveLifecycleRegistry $registry,
    ?AccountInterface $currentUser = NULL,
  ) {
    $this->factory = $factory;
    $this->configResolver = $configResolver;
    $this->errorHandler = $errorHandler;
    $this->registry = $registry;
    $this->currentUser = $currentUser;
  }

  /**
   * @return array<string, array<int, mixed>|string>
   */
  public static function getSubscribedEvents(): array {
    return [
      KernelEvents::REQUEST => ['onRequest', 1000],
      KernelEvents::RESPONSE => ['onResponse', -1000],
      KernelEvents::EXCEPTION => ['onException', -1000],
      KernelEvents::TERMINATE => ['onTerminate', -1000],
    ];
  }

  /**
   *
   */
  public function onRequest(RequestEvent $event): void {
    if (!$event->isMainRequest()) {
      return;
    }

    $lifecycle = new HttpRequestLifecycle(
          $event->getRequest(),
          $this->factory,
          $this->configResolver,
          $this->errorHandler,
          $this->currentUser
      );

    $this->registry->put(self::KEY, $lifecycle);
    $lifecycle->startProfiling();
  }

  /**
   *
   */
  public function onResponse(ResponseEvent $event): void {
    $lifecycle = $this->registry->get(self::KEY);
    if ($lifecycle instanceof HttpRequestLifecycle) {
      $lifecycle->setResponse($event->getResponse());
    }
  }

  /**
   *
   */
  public function onException(ExceptionEvent $event): void {
    $lifecycle = $this->registry->get(self::KEY);
    if ($lifecycle instanceof HttpRequestLifecycle) {
      $lifecycle->setException($event->getThrowable()->getMessage());
    }
  }

  /**
   *
   */
  public function onTerminate(TerminateEvent $event): void {
    $lifecycle = $this->registry->pull(self::KEY);
    if ($lifecycle instanceof HttpRequestLifecycle) {
      $lifecycle->setResponse($event->getResponse());
      $lifecycle->stopProfiling();
    }
  }

}
