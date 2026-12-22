<?php

declare(strict_types=1);

namespace Freema\N8nBundle\Service;

use Freema\N8nBundle\Domain\N8nResponse;
use Freema\N8nBundle\Event\N8nResponseReceivedEvent;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

final class CallbackHandler
{
    public function __construct(
        private readonly RequestTracker $requestTracker,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @throws \Throwable what the response handler threw; the request then
     *                    stays pending so the callback can be retried
     */
    public function handle(N8nResponse $response): void
    {
        $this->logger->info('Processing N8n callback response', [
            'uuid' => $response->uuid,
            'handler_id' => $response->handlerId,
        ]);

        $this->eventDispatcher->dispatch(
            new N8nResponseReceivedEvent($response),
            N8nResponseReceivedEvent::NAME,
        );

        $responseHandler = $this->requestTracker->getResponseHandler($response->uuid);

        if ($responseHandler === null) {
            // Either the request is unknown (expired, or the cache pool was
            // cleared) or its handler is not a service and so cannot be found
            // outside the process that sent it.
            $this->logger->warning('No response handler found for N8n callback', [
                'uuid' => $response->uuid,
                'handler_id' => $response->handlerId,
            ]);
            $this->requestTracker->completeRequest($response->uuid);

            return;
        }

        try {
            $responseHandler->handleN8nResponse($response->data, $response->uuid);
        } catch (\Throwable $e) {
            $this->logger->error('N8n response handler failed', [
                'uuid' => $response->uuid,
                'handler_id' => $responseHandler->getHandlerId(),
                'error' => $e->getMessage(),
            ]);

            $this->eventDispatcher->dispatch(
                new N8nResponseReceivedEvent($response, $e),
                N8nResponseReceivedEvent::NAME,
            );

            // The request stays pending and the caller answers n8n with an
            // error, so n8n can deliver the callback again.
            throw $e;
        }

        $this->requestTracker->completeRequest($response->uuid);

        $this->logger->info('N8n response handled successfully', [
            'uuid' => $response->uuid,
            'handler_id' => $responseHandler->getHandlerId(),
        ]);
    }
}
