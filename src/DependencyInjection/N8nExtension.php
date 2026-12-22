<?php

declare(strict_types=1);

namespace Freema\N8nBundle\DependencyInjection;

use Freema\N8nBundle\Contract\N8nClientInterface;
use Freema\N8nBundle\Contract\N8nResponseHandlerInterface;
use Freema\N8nBundle\Domain\N8nConfig;
use Freema\N8nBundle\Service\CircuitBreaker;
use Freema\N8nBundle\Service\RetryHandler;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Loader\YamlFileLoader;
use Symfony\Component\DependencyInjection\Reference;

final class N8nExtension extends Extension
{
    public function load(array $configs, ContainerBuilder $container): void
    {
        $configuration = new Configuration();
        $config = $this->processConfiguration($configuration, $configs);

        $loader = new YamlFileLoader($container, new FileLocator(__DIR__.'/../Resources/config'));
        $loader->load('services.yaml');

        $container->registerForAutoconfiguration(N8nResponseHandlerInterface::class)
            ->addTag('n8n.response_handler');

        $this->registerClients($config['clients'], $container);
        $this->registerCallbackConfiguration($config['callback'], $container);
        $this->registerTrackingConfiguration($config['tracking'], $container);
        $this->registerDebugConfiguration($config['debug'], $container);
    }

    private function registerClients(array $clients, ContainerBuilder $container): void
    {
        foreach ($clients as $name => $clientConfig) {
            $configId = \sprintf('n8n.config.%s', $name);
            $configDefinition = new Definition(N8nConfig::class, [
                $clientConfig['base_url'],
                $clientConfig['client_id'],
                $clientConfig['auth_token'],
                $clientConfig['timeout_seconds'],
                $clientConfig['retry_attempts'],
                $clientConfig['retry_delay_ms'],
                $clientConfig['enable_circuit_breaker'],
                $clientConfig['circuit_breaker_threshold'],
                $clientConfig['circuit_breaker_timeout_seconds'],
                $clientConfig['dry_run'],
                $clientConfig['default_headers'],
                $clientConfig['proxy'],
                $clientConfig['use_test_webhook'],
            ]);
            $container->setDefinition($configId, $configDefinition);

            $httpClientId = \sprintf('n8n.http_client.%s', $name);
            $httpClientDefinition = new Definition();
            $httpClientDefinition->setClass('Freema\N8nBundle\Http\N8nHttpClient');
            $httpClientDefinition->setArguments([
                new Reference($configId),
                null,
            ]);
            $container->setDefinition($httpClientId, $httpClientDefinition);

            // Reset per client: a client without retries or without a breaker
            // must not pick up the services of the client configured before it.
            $retryHandlerId = null;
            $circuitBreakerId = null;

            if ($clientConfig['retry_attempts'] > 0) {
                $retryHandlerId = \sprintf('n8n.retry_handler.%s', $name);
                $retryHandlerDefinition = new Definition(RetryHandler::class, [
                    new Reference('event_dispatcher'),
                    $clientConfig['retry_attempts'],
                    $clientConfig['retry_delay_ms'],
                ]);
                $container->setDefinition($retryHandlerId, $retryHandlerDefinition);
            }

            if ($clientConfig['enable_circuit_breaker']) {
                $circuitBreakerId = \sprintf('n8n.circuit_breaker.%s', $name);
                $circuitBreakerDefinition = new Definition(CircuitBreaker::class, [
                    $clientConfig['circuit_breaker_threshold'],
                    $clientConfig['circuit_breaker_timeout_seconds'],
                ]);
                $container->setDefinition($circuitBreakerId, $circuitBreakerDefinition);
            }

            $clientId = \sprintf('n8n.client.%s', $name);
            $clientDefinition = new Definition();
            $clientDefinition->setClass('Freema\N8nBundle\Service\N8nClient');
            $clientDefinition->setArguments([
                new Reference($configId),
                new Reference($httpClientId),
                new Reference('n8n.uuid_generator'),
                new Reference('n8n.request_tracker'),
                new Reference('router'),
                new Reference('n8n.response_mapper'),
                $retryHandlerId !== null ? new Reference($retryHandlerId) : null,
                $circuitBreakerId !== null ? new Reference($circuitBreakerId) : null,
                '%n8n.callback.route_name%',
                new Reference('n8n.callback_signer'),
                new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            ]);
            $container->setDefinition($clientId, $clientDefinition);

            // N8nClientInterface $billingClient autowires the "billing" client.
            $container->registerAliasForArgument($clientId, N8nClientInterface::class, $name.'_client');
        }

        // "n8n.client" (and with it N8nClientInterface) is the client named
        // "default", or the first one when none has that name.
        $defaultName = isset($clients['default']) ? 'default' : array_key_first($clients);
        if ($defaultName !== null) {
            $container->setAlias('n8n.client', \sprintf('n8n.client.%s', $defaultName));
        } else {
            $container->removeAlias(N8nClientInterface::class);
        }
    }

    private function registerCallbackConfiguration(array $callbackConfig, ContainerBuilder $container): void
    {
        $container->setParameter('n8n.callback.route_name', $callbackConfig['route_name']);
        $container->setParameter('n8n.callback.route_path', $callbackConfig['route_path']);
        $container->setParameter('n8n.callback.require_signature', $callbackConfig['require_signature']);

        // Null falls back to kernel.secret, read when a callback is signed.
        $container->getDefinition('n8n.callback_signer')
            ->setArgument(0, $callbackConfig['secret']);
    }

    private function registerTrackingConfiguration(array $trackingConfig, ContainerBuilder $container): void
    {
        $container->setParameter('n8n.tracking.cleanup_interval_seconds', $trackingConfig['cleanup_interval_seconds']);
        $container->setParameter('n8n.tracking.max_request_age_seconds', $trackingConfig['max_request_age_seconds']);

        $container->getDefinition('n8n.request_tracker')->setArguments([
            $trackingConfig['cache_pool'] !== null ? new Reference($trackingConfig['cache_pool']) : null,
            new Reference('n8n.response_handler_registry'),
            '%n8n.tracking.max_request_age_seconds%',
        ]);
    }

    private function registerDebugConfiguration(array $debugConfig, ContainerBuilder $container): void
    {
        // Auto-detect debug mode based on kernel.debug if not explicitly set
        $debugEnabled = $debugConfig['enabled'] ?? '%kernel.debug%';

        $container->setParameter('n8n.debug.enabled', $debugEnabled);
        $container->setParameter('n8n.debug.log_requests', $debugConfig['log_requests']);

        // Register data collector only when debug is enabled
        if ($debugEnabled === true || $debugEnabled === '%kernel.debug%') {
            $dataCollectorDefinition = new Definition('Freema\N8nBundle\Debug\N8nDataCollector');
            $dataCollectorDefinition->addTag('data_collector', [
                'template' => '@N8n/Collector/n8n.html.twig',
                'id' => 'n8n',
                'priority' => 250,
            ]);
            $container->setDefinition('n8n.data_collector', $dataCollectorDefinition);
        }
    }
}
