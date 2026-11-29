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

namespace Nzo\ElasticQueryBundle;

use Nzo\ElasticQueryBundle\Manager\SearchManager;
use Nzo\ElasticQueryBundle\Query\ElasticQuerySearch;
use Nzo\ElasticQueryBundle\Security\SearchAccessChecker;
use Nzo\ElasticQueryBundle\Service\IndexTools;
use Nzo\ElasticQueryBundle\Validator\SchemaValidator;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

class NzoElasticQueryBundle extends AbstractBundle
{
    public function getPath(): string
    {
        return __DIR__;
    }

    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()
            ->children()
                ->arrayNode('allowed_fields')
                    ->normalizeKeys(false)
                    ->useAttributeAsKey('index')
                    ->arrayPrototype()
                        ->performNoDeepMerging()
                        ->scalarPrototype()
                            ->validate()
                                ->ifTrue(static fn (mixed $field): bool => !\is_string($field) || '' === trim($field))
                                ->thenInvalid('Expected a non-empty field name.')
                            ->end()
                        ->end()
                    ->end()
                ->end()
                ->integerNode('default_page_number')->min(1)->defaultValue(1)->end()
                ->integerNode('limit_per_page')->min(1)->defaultValue(100)->end()
                ->integerNode('items_max_limit')->min(1)->defaultValue(1000)->end()
                ->integerNode('max_result_window')->min(1)->max(2147483647)->defaultValue(10000)->end()
                ->integerNode('max_query_bytes')->min(1)->defaultValue(16384)->end()
                ->booleanNode('show_score')->defaultFalse()->end()
                ->booleanNode('allow_leading_wildcards')->defaultFalse()->end()
            ->end()
            ->validate()
                ->ifTrue(static fn (array $config): bool => $config['limit_per_page'] > $config['items_max_limit'] || $config['items_max_limit'] > $config['max_result_window'])
                ->thenInvalid('Expected limit_per_page <= items_max_limit <= max_result_window.')
            ->end()
            ->validate()
                ->ifTrue(self::defaultPageOutsideWindow(...))
                ->thenInvalid('The default page must start inside max_result_window.')
            ->end();
    }

    /** @param array<string, mixed> $config */
    public function loadExtension(array $config, ContainerConfigurator $configurator, ContainerBuilder $container): void
    {
        $services = $configurator->services();
        $services->set(IndexTools::class)->args([service('fos_elastica.config_manager'), $config['allowed_fields']]);
        $services->set(SchemaValidator::class)->args([$config['max_query_bytes']]);
        $services->set(SearchManager::class)->args([service(IndexTools::class), service(SchemaValidator::class), $config['allow_leading_wildcards']]);
        $services->set(SearchAccessChecker::class)->args([service('security.authorization_checker')->nullOnInvalid()]);
        $services->set('nzo.elastic_query.search', ElasticQuerySearch::class)->args([
            service(SearchAccessChecker::class),
            service(SchemaValidator::class),
            service(SearchManager::class),
            service(IndexTools::class),
            service('fos_elastica.repository_manager'),
            service('event_dispatcher'),
            $config['default_page_number'],
            $config['limit_per_page'],
            $config['items_max_limit'],
            $config['max_result_window'],
            $config['show_score'],
        ]);
        $services->alias(ElasticQuerySearch::class, 'nzo.elastic_query.search');
    }

    /** @param array{default_page_number: int, max_result_window: int, limit_per_page: int} $config */
    private static function defaultPageOutsideWindow(array $config): bool
    {
        return $config['default_page_number'] - 1 > intdiv($config['max_result_window'] - 1, $config['limit_per_page']);
    }
}
