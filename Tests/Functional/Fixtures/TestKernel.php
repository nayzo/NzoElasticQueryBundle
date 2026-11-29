<?php

/*
 * This file is part of the NzoElasticQueryBundle package.
 *
 * (c) Ala Eddine Khefifi <alakfpro@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Nzo\ElasticQueryBundle\Tests\Functional\Fixtures;

use FOS\ElasticaBundle\FOSElasticaBundle;
use Nzo\ElasticQueryBundle\NzoElasticQueryBundle;
use Nzo\ElasticQueryBundle\Repository\SearchRepository;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

use Symfony\Component\HttpClient\Psr18Client;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

class TestKernel extends Kernel implements CompilerPassInterface
{
    use MicroKernelTrait;

    /**
     * @param array<string, mixed>       $searchConfig
     * @param list<array<string, mixed>> $searchOverrides
     */
    public function __construct(
        private readonly string $tempDir,
        private readonly array $searchConfig,
        private readonly bool $security,
        private readonly array $searchOverrides,
        private readonly bool $hydrate,
    ) {
        parent::__construct('test', false);
    }

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new FOSElasticaBundle();
        yield new NzoElasticQueryBundle();
        if ($this->security) {
            yield new SecurityBundle();
        }
    }

    public function getCacheDir(): string
    {
        return $this->tempDir . '/cache';
    }

    public function getLogDir(): string
    {
        return $this->tempDir . '/log';
    }

    public function process(ContainerBuilder $container): void
    {
        // Client-specific options would replace the in-memory HTTP transport.
        $client = $container->getDefinition('fos_elastica.client.default');
        $config = $client->getArgument('$config');
        $config['transport_config']['http_client_options'] = [];
        $client->replaceArgument('$config', $config);
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', [
            'secret' => 'test',
            'test' => true,
            'http_method_override' => false,
            'handle_all_throwables' => true,
        ]);
        if ($this->security) {
            $container->extension('security', [
                'providers' => ['users' => ['memory' => []]],
                'firewalls' => ['main' => ['provider' => 'users']],
            ]);
        }
        $container->extension('fos_elastica', [
            'clients' => ['default' => ['hosts' => ['http://localhost:9200'], 'http_client' => 'test.elastic_http_client']],
            'indexes' => [
                'public_catalog' => [
                    'index_name' => 'shop-products',
                    'properties' => [
                        'title' => ['type' => 'text', 'fields' => ['sort' => ['type' => 'keyword']]],
                        'status' => ['type' => 'keyword'],
                        'costPrice' => ['type' => 'float'],
                    ],
                    'persistence' => [
                        'driver' => 'orm',
                        'model' => Product::class,
                        'listener' => false,
                        'provider' => ['service' => UnusedProvider::class],
                        'elastica_to_model_transformer' => ['service' => ProductTransformer::class, 'hydrate' => $this->hydrate],
                        'repository' => SearchRepository::class,
                    ],
                ],
            ],
        ]);
        $container->extension('nzo_elastic_query', $this->searchConfig + ['allowed_fields' => ['public_catalog' => ['title', 'status']]]);
        foreach ($this->searchOverrides as $override) {
            $container->extension('nzo_elastic_query', $override);
        }

        $services = $container->services();
        $services->set('logger', NullLogger::class);
        $services->set(RecordingClient::class)->public();
        $services->set('test.elastic_http_client', Psr18Client::class)->factory([service(RecordingClient::class), 'create']);
        $services->set(ProductTransformer::class)->args([$this->hydrate]);
        $services->set(UnusedProvider::class);
        $services->set(SearchController::class)->autowire()->public();
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->add('search', '/products/search')->controller(SearchController::class)
            ->methods(['POST']);
    }
}
