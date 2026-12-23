<?php

/**
 * NovaeZSEOBundle Configuration.
 *
 * @package   Novactive\Bundle\eZSEOBundle
 *
 * @author    Novactive <novaseobundle@novactive.com>
 * @copyright 2015 Novactive
 * @license   https://github.com/Novactive/NovaeZSEOBundle/blob/master/LICENSE MIT Licence
 */

namespace Novactive\Bundle\eZSEOBundle\DependencyInjection;

use Ibexa\Bundle\Core\DependencyInjection\Configuration\SiteAccessAware\Configuration as SAConfiguration;
use Symfony\Component\Config\Definition\Builder\NodeBuilder;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;

class Configuration extends SAConfiguration
{
    public function getConfigTreeBuilder(): TreeBuilder
    {
        $treeBuilder = new TreeBuilder('nova_ezseo');
        $rootNode = $treeBuilder->getRootNode();
        $systemNode = $this->generateScopeBaseNode($rootNode);
        $systemNode
            ->scalarNode('custom_fallback_service')->defaultValue('~')->end()
            ->scalarNode('google_verification')->defaultValue('~')->end()
            ->scalarNode('google_gatracker')->defaultValue('~')->end()
            ->scalarNode('google_anonymizeIp')->defaultValue('~')->end()
            ->scalarNode('bing_verification')->defaultValue('~')->end()
            ->booleanNode('limit_to_rootlocation')->defaultValue('~')->end()
            ->booleanNode('display_images_in_sitemap')->defaultValue('~')->end()
            ->scalarNode('fieldtype_metas_identifier')->defaultValue('metas')->end()
            ->arrayNode('fieldtype_metas')
                ->isRequired()
                ->prototype('array')
                    ->children()
                        ->scalarNode('label')->isRequired()->end()
                        ->enumNode('type')->values(['boolean', 'text', 'select', 'jsonld'])->defaultValue('text')->end()
                        ->arrayNode('params')
                            ->prototype('variable')->end()
                        ->end()
                        ->scalarNode('default_pattern')->end()
                        ->scalarNode('icon')->end()
                        ->scalarNode('required')->end()
                        ->scalarNode('minLength')->end()
                        ->scalarNode('maxLength')->end()
                    ->end()
                ->end()
            ->end()
            ->arrayNode('default_metas')
                ->isRequired()
                ->prototype('scalar')->end()
            ->end()
            ->arrayNode('sitemap_excludes')
                ->children()
                    ->arrayNode('locations')
                        ->prototype('variable')->end()
                    ->end()
                    ->arrayNode('subtrees')
                        ->prototype('variable')->end()
                    ->end()
                    ->arrayNode('contentTypeIdentifiers')
                        ->prototype('variable')->end()
                    ->end()
                    ->arrayNode('object_states')
                        ->prototype('variable')->end()
                    ->end()
                ->end()
            ->end()
            ->arrayNode('sitemap_includes')
                ->children()
                    ->arrayNode('locations')
                        ->prototype('variable')->end()
                    ->end()
                    ->arrayNode('subtrees')
                        ->prototype('variable')->end()
                    ->end()
                    ->arrayNode('contentTypeIdentifiers')
                        ->prototype('variable')->end()
                    ->end()
                    ->arrayNode('object_states')
                        ->prototype('variable')->end()
                    ->end()
                ->end()
            ->end()
            ->arrayNode('default_links')
                ->prototype('array')
                    ->children()
                        ->arrayNode('href')->isRequired()
                            ->children()
                                ->integerNode('location_id')->end()
                                ->arrayNode('asset')
                                    ->beforeNormalization()
                                    ->ifString()
                                    ->then(
                                        function ($value) {
                                            return ['path' => $value];
                                        }
                                    )->end()
                                    ->children()
                                        ->scalarNode('path')->isRequired()->end()
                                        ->scalarNode('package')->end()
                                    ->end()
                                ->end()
                                ->scalarNode('legacy_uri')->end()
                                ->scalarNode('route')->end()
                            ->end()
                        ->end()
                        ->scalarNode('title')->end()
                        ->scalarNode('type')->end()
                    ->end()
                ->end()
            ->end()
            ->arrayNode('robots')
                ->children()
                    ->arrayNode('sitemap')
                        ->prototype('array')
                            ->children()
                                ->scalarNode('url')->end()
                                ->scalarNode('route')->end()
                            ->end()
                        ->end()
                    ->end()
                    ->arrayNode('allow')
                        ->prototype('scalar')->end()
                    ->end()
                    ->arrayNode('disallow')
                        ->prototype('scalar')->end()
                    ->end()
                    ->arrayNode('rules')
                        ->prototype('array')
                            ->children()
                                ->arrayNode('user_agents')
                                    ->prototype('scalar')->end()
                                    ->defaultValue(['*'])
                                ->end()
                                ->arrayNode('allow')
                                    ->prototype('scalar')->end()
                                ->end()
                                ->arrayNode('disallow')
                                    ->prototype('scalar')->end()
                                ->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
            ->end()
            ->arrayNode('robots_disallow')
                ->prototype('scalar')->end()
            ->end();

        $this->addBulkEditNode($systemNode);

        return $treeBuilder;
    }

    private function addBulkEditNode(NodeBuilder $systemNode): void
    {
        $systemNode
            ->arrayNode('bulk_edit')
                ->children()
                    ->integerNode('max_rows')->min(1)->end()
                    ->scalarNode('max_file_size')
                        ->validate()
                            ->ifTrue(
                                static function ($value): bool {
                                    return !is_string($value) || !preg_match('/^\d+([kmg]i?)?$/i', $value);
                                }
                            )
                            ->thenInvalid('Invalid size %s, expected a Symfony-style size such as 512k, 10M or 1G.')
                        ->end()
                    ->end()
                    ->integerNode('history_size')->min(1)->end()
                    ->integerNode('expire_after_days')->min(1)->end()
                    ->integerNode('batch_size')->min(1)->end()
                    ->integerNode('stalled_after_minutes')->min(1)->end()
                ->end()
            ->end();
    }
}
