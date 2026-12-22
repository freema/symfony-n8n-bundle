<?php

declare(strict_types=1);

namespace Freema\N8nBundle\Tests\Unit\Service;

use Freema\N8nBundle\Contract\N8nResponseHandlerInterface;
use Freema\N8nBundle\Controller\N8nCallbackController;
use Freema\N8nBundle\Domain\N8nRequest;
use Freema\N8nBundle\Domain\N8nResponse;
use Freema\N8nBundle\Enum\CommunicationMode;
use Freema\N8nBundle\Service\CallbackHandler;
use Freema\N8nBundle\Service\RequestTracker;
use Freema\N8nBundle\Service\ResponseHandlerRegistry;
use Freema\N8nBundle\Tests\Fixtures\TestPayload;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

#[CoversClass(CallbackHandler::class)]
#[CoversClass(N8nCallbackController::class)]
final class CallbackHandlerTest extends TestCase
{
    private const UUID = '0d2b4f6e-8a1c-4e3b-9f7d-5c6a8b9e0f12';

    public function testFailedHandlerLeavesTheRequestPendingSoTheCallbackCanBeRetried(): void
    {
        $handler = $this->flakyHandler(failures: 1);
        $tracker = $this->trackerWithPendingRequest($handler);
        $callbackHandler = new CallbackHandler($tracker, new EventDispatcher(), new NullLogger());
        $response = N8nResponse::fromWebhookPayload(['_n8n_bundle' => ['uuid' => self::UUID], 'ok' => true]);

        try {
            $callbackHandler->handle($response);
            $this->fail('A failing handler must not be reported as handled.');
        } catch (\RuntimeException $e) {
            $this->assertSame('database is down', $e->getMessage());
        }

        $this->assertFalse($tracker->isCompleted(self::UUID));

        $callbackHandler->handle($response);

        $this->assertSame(2, $handler->calls);
        $this->assertTrue($tracker->isCompleted(self::UUID));
    }

    public function testControllerAnswers500ThenAcceptsTheRetry(): void
    {
        $handler = $this->flakyHandler(failures: 1);
        $tracker = $this->trackerWithPendingRequest($handler);
        $controller = new N8nCallbackController(
            new CallbackHandler($tracker, new EventDispatcher(), new NullLogger()),
            new NullLogger(),
            null,
            $tracker,
            false,
        );

        $first = $controller->handleCallback($this->callbackRequest());
        $second = $controller->handleCallback($this->callbackRequest());
        $third = $controller->handleCallback($this->callbackRequest());

        $this->assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $first->getStatusCode());
        $this->assertSame(Response::HTTP_OK, $second->getStatusCode());
        $this->assertSame(Response::HTTP_CONFLICT, $third->getStatusCode());
    }

    /**
     * A tracker as the callback process sees it: the request is only in the
     * shared cache pool, and the handler is found through the registry.
     */
    private function trackerWithPendingRequest(N8nResponseHandlerInterface $handler): RequestTracker
    {
        $pool = new ArrayAdapter();

        (new RequestTracker($pool))->trackRequest(new N8nRequest(
            uuid: self::UUID,
            workflowId: 'workflow',
            payload: new TestPayload('hello'),
            mode: CommunicationMode::ASYNC_WITH_CALLBACK,
            clientId: 'client',
            createdAt: new \DateTimeImmutable(),
            responseHandler: $handler,
        ));

        return new RequestTracker($pool, new ResponseHandlerRegistry([$handler]));
    }

    private function callbackRequest(): Request
    {
        return Request::create('/n8n/callback', 'POST', [], [], [], [], (string) json_encode(['_n8n_bundle' => ['uuid' => self::UUID]]));
    }

    private function flakyHandler(int $failures): N8nResponseHandlerInterface
    {
        return new class($failures) implements N8nResponseHandlerInterface {
            public int $calls = 0;

            public function __construct(private int $failures)
            {
            }

            public function handleN8nResponse(array $responseData, string $requestUuid): void
            {
                ++$this->calls;
                if ($this->failures-- > 0) {
                    throw new \RuntimeException('database is down');
                }
            }

            public function getHandlerId(): string
            {
                return 'flaky';
            }
        };
    }
}
