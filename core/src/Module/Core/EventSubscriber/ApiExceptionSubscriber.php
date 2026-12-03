<?php

declare(strict_types=1);

namespace App\Module\Core\EventSubscriber;

use App\Module\Core\Application\ApiErrorResponseFactory;
use App\Module\Core\Application\TraceContext;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\KernelEvents;

final readonly class ApiExceptionSubscriber implements EventSubscriberInterface
{
    public function __construct(private ApiErrorResponseFactory $responseFactory, private TraceContext $traceContext, private LoggerInterface $logger)
    {
    }

    /** @return array{'kernel.exception': array{0: string, 1: int}} */
    #[\Override]
    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::EXCEPTION => ['onException', 0]];
    }

    public function onException(ExceptionEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $request = $event->getRequest();
        if (!str_starts_with($request->getPathInfo().'/', '/api/') && 'json' !== $request->getPreferredFormat()) {
            return;
        }
        $exception = $event->getThrowable();
        $response = $this->responseFactory->create($request, $exception);
        $context = [
            'request_id' => $this->traceContext->requestId($request),
            'correlation_id' => $this->traceContext->correlationId($request),
            'route' => $request->attributes->get('_route'),
            'status' => $response->getStatusCode(),
            'exception_class' => $exception::class,
        ];
        if ($response->isServerError()) {
            $this->logger->error('api.request_failed', $context + ['exception' => $exception]);
        } else {
            $this->logger->notice('api.request_rejected', $context);
        }
        $event->setResponse($response);
    }
}
