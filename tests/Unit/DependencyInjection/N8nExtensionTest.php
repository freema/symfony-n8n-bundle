<?php

declare(strict_types=1);

namespace Freema\N8nBundle\Tests\Unit\DependencyInjection;

use Freema\N8nBundle\Contract\N8nClientInterface;
use Freema\N8nBundle\DependencyInjection\N8nExtension;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

#[CoversClass(N8nExtension::class)]
final class N8nExtensionTest extends TestCase
{
    public function testClientWithoutRetryAndBreakerDoesNotInheritThemFromThePreviousClient(): void
    {
        $container = $this->load([
            'first' => ['base_url' => 'https://a.example', 'client_id' => 'a', 'retry_attempts' => 3, 'enable_circuit_breaker' => true],
            'second' => ['base_url' => 'https://b.example', 'client_id' => 'b', 'retry_attempts' => 0, 'enable_circuit_breaker' => false],
        ]);

        $first = $container->getDefinition('n8n.client.first');
        $this->assertEquals(new Reference('n8n.retry_handler.first'), $first->getArgument(6));
        $this->assertEquals(new Reference('n8n.circuit_breaker.first'), $first->getArgument(7));

        $second = $container->getDefinition('n8n.client.second');
        $this->assertNull($second->getArgument(6));
        $this->assertNull($second->getArgument(7));
        $this->assertFalse($container->hasDefinition('n8n.retry_handler.second'));
        $this->assertFalse($container->hasDefinition('n8n.circuit_breaker.second'));
    }

    public function testEachClientGetsItsOwnRetryHandlerAndBreaker(): void
    {
        $container = $this->load([
            'first' => ['base_url' => 'https://a.example', 'client_id' => 'a'],
            'second' => ['base_url' => 'https://b.example', 'client_id' => 'b'],
        ]);

        $second = $container->getDefinition('n8n.client.second');
        $this->assertEquals(new Reference('n8n.retry_handler.second'), $second->getArgument(6));
        $this->assertEquals(new Reference('n8n.circuit_breaker.second'), $second->getArgument(7));
    }

    public function testDefaultClientBacksTheInterfaceAlias(): void
    {
        $container = $this->load([
            'other' => ['base_url' => 'https://a.example', 'client_id' => 'a'],
            'default' => ['base_url' => 'https://b.example', 'client_id' => 'b'],
        ]);

        $this->assertSame('n8n.client.default', (string) $container->getAlias('n8n.client'));
        $this->assertSame('n8n.client', (string) $container->getAlias(N8nClientInterface::class));
    }

    public function testWithoutDefaultClientTheFirstOneBacksTheInterfaceAlias(): void
    {
        $container = $this->load([
            'billing' => ['base_url' => 'https://a.example', 'client_id' => 'a'],
            'crm' => ['base_url' => 'https://b.example', 'client_id' => 'b'],
        ]);

        $this->assertTrue($container->hasAlias('n8n.client'));
        $this->assertSame('n8n.client.billing', (string) $container->getAlias('n8n.client'));
    }

    public function testNamedClientsCanBeAutowiredByArgumentName(): void
    {
        $container = $this->load([
            'billing' => ['base_url' => 'https://a.example', 'client_id' => 'a'],
            'crm' => ['base_url' => 'https://b.example', 'client_id' => 'b'],
        ]);

        $this->assertSame('n8n.client.billing', (string) $container->getAlias(N8nClientInterface::class.' $billingClient'));
        $this->assertSame('n8n.client.crm', (string) $container->getAlias(N8nClientInterface::class.' $crmClient'));
    }

    public function testWithoutAnyClientTheInterfaceAliasIsNotLeftDangling(): void
    {
        $container = $this->load([]);

        $this->assertFalse($container->hasAlias('n8n.client'));
        $this->assertFalse($container->hasAlias(N8nClientInterface::class));
    }

    /**
     * @param array<string, array<string, mixed>> $clients
     */
    private function load(array $clients): ContainerBuilder
    {
        $container = new ContainerBuilder();
        (new N8nExtension())->load([['clients' => $clients]], $container);

        return $container;
    }
}
