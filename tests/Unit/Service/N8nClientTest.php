<?php

declare(strict_types=1);

namespace Freema\N8nBundle\Tests\Unit\Service;

use Freema\N8nBundle\Domain\N8nConfig;
use Freema\N8nBundle\Exception\N8nCommunicationException;
use Freema\N8nBundle\Http\N8nHttpClient;
use Freema\N8nBundle\Service\CircuitBreaker;
use Freema\N8nBundle\Service\N8nClient;
use Freema\N8nBundle\Service\RequestTracker;
use Freema\N8nBundle\Service\ResponseMapper;
use Freema\N8nBundle\Service\UuidGenerator;
use Freema\N8nBundle\Tests\Fixtures\TestPayload;
use Freema\N8nBundle\Tests\Fixtures\TestResponse;
use Freema\N8nBundle\Tests\Fixtures\TestResponseWithDefaults;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

#[CoversClass(N8nClient::class)]
final class N8nClientTest extends TestCase
{
    private RequestTracker $tracker;

    /** @var list<array{string, string, array<mixed>}> */
    private array $logs = [];

    protected function setUp(): void
    {
        $this->tracker = new RequestTracker();
        $this->logs = [];
    }

    public function testSendUsesDefaultsOfOptionalConstructorParameters(): void
    {
        $client = $this->client([new MockResponse('{"status":"ok"}')]);

        $response = $client->send(new TestPayload('hi', TestResponseWithDefaults::class), 'workflow');

        $mapped = $response->getMappedResponse();
        $this->assertInstanceOf(TestResponseWithDefaults::class, $mapped);
        $this->assertSame('ok', $mapped->status);
        $this->assertSame(50, $mapped->score);
    }

    public function testSendKeepsRawResponseAndLogsWhenMappingFailsWithATypeError(): void
    {
        // "timestamp" is an int in TestResponse: a string cannot be mapped.
        $client = $this->client([new MockResponse('{"status":"ok","message":"m","timestamp":"yesterday"}')]);

        $response = $client->send(new TestPayload('hi', TestResponse::class), 'workflow');

        $this->assertNull($response->getMappedResponse());
        $this->assertSame('ok', $response->getResponse()['status']);
        $this->assertCount(1, $this->logs);
        $this->assertSame('warning', $this->logs[0][0]);
        $this->assertSame(TestResponse::class, $this->logs[0][2]['class']);
        $this->assertSame(0, $this->tracker->getPendingRequestsCount());
    }

    public function testSendSyncMapsTheResponseLikeSend(): void
    {
        $client = $this->client([new MockResponse('{"status":"ok","message":"m","timestamp":123}')]);

        $response = $client->sendSync(new TestPayload('hi', TestResponse::class), 'workflow');

        $mapped = $response->getMappedResponse();
        $this->assertInstanceOf(TestResponse::class, $mapped);
        $this->assertSame(123, $mapped->timestamp);
    }

    public function testSendSyncKeepsRawResponseWhenMappingFails(): void
    {
        $client = $this->client([new MockResponse('{"status":"ok"}')]);

        $response = $client->sendSync(new TestPayload('hi', TestResponse::class), 'workflow');

        $this->assertNull($response->getMappedResponse());
        $this->assertSame(['status' => 'ok'], $response->getResponse());
        $this->assertCount(1, $this->logs);
    }

    #[DataProvider('clientErrorStatusCodes')]
    public function testClientErrorsOfOneWorkflowDoNotOpenTheBreaker(int $statusCode): void
    {
        $breaker = new CircuitBreaker(2, 60);
        $client = $this->client(
            [new MockResponse('nope', ['http_code' => $statusCode]), new MockResponse('nope', ['http_code' => $statusCode]), new MockResponse('nope', ['http_code' => $statusCode]), new MockResponse('{"status":"ok"}')],
            $breaker,
        );

        for ($i = 0; $i < 3; ++$i) {
            try {
                $client->send(new TestPayload('hi'), 'misspelled-workflow');
                $this->fail('A 4xx response must still be reported.');
            } catch (N8nCommunicationException $e) {
                $this->assertSame($statusCode, $e->getCode());
            }
        }

        $this->assertFalse($breaker->isOpen());
        $this->assertSame(200, $client->send(new TestPayload('hi'), 'other-workflow')->getStatusCode());
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function clientErrorStatusCodes(): iterable
    {
        yield 'bad request' => [400];
        yield 'unauthorized' => [401];
        yield 'not found' => [404];
        yield 'unprocessable' => [422];
    }

    #[DataProvider('outageStatusCodes')]
    public function testOutagesStillOpenTheBreaker(int $statusCode): void
    {
        $breaker = new CircuitBreaker(2, 60);
        $client = $this->client(
            [new MockResponse('down', ['http_code' => $statusCode]), new MockResponse('down', ['http_code' => $statusCode])],
            $breaker,
        );

        for ($i = 0; $i < 2; ++$i) {
            try {
                $client->send(new TestPayload('hi'), 'workflow');
            } catch (N8nCommunicationException) {
            }
        }

        $this->assertTrue($breaker->isOpen());
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function outageStatusCodes(): iterable
    {
        yield 'server error' => [500];
        yield 'bad gateway' => [502];
        yield 'request timeout' => [408];
        yield 'too many requests' => [429];
    }

    public function testRequestsRefusedByAnOpenBreakerAreNotKeptInMemory(): void
    {
        $breaker = new CircuitBreaker(1, 60);
        $breaker->recordFailure();
        $client = $this->client([], $breaker);

        for ($i = 0; $i < 100; ++$i) {
            try {
                $client->send(new TestPayload('hi'), 'workflow');
                $this->fail('An open breaker must refuse the request.');
            } catch (N8nCommunicationException $e) {
                $this->assertStringContainsString('Circuit breaker is open', $e->getMessage());
            }
        }

        $this->assertSame(0, $this->tracker->getPendingRequestsCount());
    }

    /**
     * @param list<MockResponse> $responses
     */
    private function client(array $responses, ?CircuitBreaker $breaker = null): N8nClient
    {
        $config = new N8nConfig('https://n8n.example', 'client');
        $logs = &$this->logs;
        $logger = new class($logs) extends AbstractLogger {
            /**
             * @param list<array{string, string, array<mixed>}> $logs
             */
            public function __construct(private array &$logs)
            {
            }

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->logs[] = [(string) $level, (string) $message, $context];
            }
        };

        return new N8nClient(
            $config,
            new N8nHttpClient($config, new MockHttpClient($responses)),
            new UuidGenerator(),
            $this->tracker,
            $this->createStub(UrlGeneratorInterface::class),
            new ResponseMapper(),
            null,
            $breaker,
            'n8n_callback',
            null,
            $logger,
        );
    }
}
