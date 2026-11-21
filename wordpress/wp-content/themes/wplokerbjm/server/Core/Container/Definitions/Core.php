<?php

declare(strict_types=1);

namespace WPLokerBJM\Core\Container\Definitions;

use DI\Container;
use Nette\Loaders\RobotLoader;
use Psr\Container\ContainerInterface;
use WPLokerBJM\Core\Container\Attributes\Injectable;
use WPLokerBJM\Core\Container\Support\InstanceDiscovery\DependencyAutowireScanner;
use WPLokerBJM\Core\Container\Support\WPHooks\Registry\{WPHooksContainerRegistry, WPHooksInstanceObjectCache, WPHooksInstanceRegistry};
use WPLokerBJM\Core\Container\Support\WPHooks\Registry\Resolver\{
    ContainerRegistryHookTargetResolver,
    InstanceRegistryRuntimeHookResolver,
};
use WPLokerBJM\Core\Container\Support\WPHooks\Registry\DeferredManager\{
    InstanceRegistryDeferredHookManager,
    ContainerRegistryDeferredHookManager
};
use WPLokerBJM\Core\Container\Support\WPHooks\Logger\{HookLoggerInterface, SharedLoggerAdapter};
use WPLokerBJM\Core\Container\Support\WPHooks\{Provider\WPHookPlanProvider, WPHooksScanner};
use WPLokerBJM\Core\Container\Support\WPHooks\Indexers\EntriesIndexer;
use WPLokerBJM\Core\Container\WPLokerBJMContainer;
use WPLokerBJM\Core\Container\Support\InstanceDiscovery\{DependencyInjector, PlanCache, PlanCompiler, ScopeAccessFactory};
use WPLokerBJM\Core\Container\Support\WPHooks\Janitor\QueuedHooksCleaner;

/**
 * Core container definitions for the wplokerbjm theme.
 *
 * ## Hook Registry & Init
 *
 * This class provides manual definitions for key services that require special handling,
 * such as the WPHooksContainerRegistry and Init services.
 *
 * How it works:
 * 1. WPhooksScanner scans the server/ directory for #[Action] and #[Filter] attributes.
 * 2. WPHooksContainerRegistry receives the scanner results and pre-builds HookInvoker instances
 *    (named invocable objects that defer container resolution to hook-fire time).
 * 3. Init delegates to WPHooksContainerRegistry::initialize() which registers hooks with WordPress
 *    via add_action/add_filter using the stored handler instances.
 *
 */
#[Injectable(skip: true)]
class Core implements DefinitionProviderInterface
{
    
    public function __construct(private RobotLoader $robotLoader, public protected(set) string $namespace = 'WPLokerBJM') {}

    public function getDefinitions(): array
    {
        $scanner = new DependencyAutowireScanner($this->robotLoader, excludedSubNamespaces: [
            $this->namespace . '\\Core\\Container\\Support\\',
            $this->namespace . '\\Tests\\',
        ]);
        $autoWiredDefinitions = $scanner->scanForAutowirableClasses();

        return \array_merge($autoWiredDefinitions, $this->wpHooksServices(), $this->dependencyService());
    }

    private function wpHooksServices(): array
    {
        $sharedRegistryDeps = [
            QueuedHooksCleaner::class => \DI\autowire(QueuedHooksCleaner::class)->constructor(
                \DI\get(HookLoggerInterface::class),
            ),
            SharedLoggerAdapter::class => \DI\autowire(SharedLoggerAdapter::class),
            HookLoggerInterface::class => \DI\get(SharedLoggerAdapter::class),
            WPHookPlanProvider::class => \DI\autowire(WPHookPlanProvider::class)->constructor(
                \DI\get(ContainerInterface::class),
                \DI\get(HookLoggerInterface::class),
            ),
        ];

        $containerRegistryDeps = [
            ContainerRegistryHookTargetResolver::class => \DI\autowire(ContainerRegistryHookTargetResolver::class)->constructor(
                \DI\get(HookLoggerInterface::class),
            ),
            WPHooksScanner::class => \DI\autowire(WPHooksScanner::class)->constructor(
                static fn(Container $c) => static fn() => array_values(
                    array_filter(
                        array_unique(
                            array_merge(
                                array_keys($c->get(RobotLoader::class)->getIndexedClasses()),
                                $c->getKnownEntryNames(),
                            )
                        ),
                        $c->has(...),
                    )
                ),
                \DI\get(WPHookPlanProvider::class),
                $this->namespace,
                static fn() => \defined('WPLOKERBJM_TEST_ENV') ? get_stylesheet_directory() . "/tests/cache" : get_stylesheet_directory() . "/cache",
                \DI\get(HookLoggerInterface::class),
            ),
            ContainerRegistryDeferredHookManager::class => \DI\autowire(ContainerRegistryDeferredHookManager::class)->constructor(
                \DI\get(WPHookPlanProvider::class),
                \DI\get(ContainerRegistryHookTargetResolver::class),
                static fn() => new EntriesIndexer(),
                \DI\get(HookLoggerInterface::class),
            ),
            WPHooksContainerRegistry::class => \DI\autowire(WPHooksContainerRegistry::class)->constructor(
                \DI\get(ContainerInterface::class),
                \DI\get(WPHooksScanner::class),
                \DI\get(WPHookPlanProvider::class),
                \DI\get(ContainerRegistryDeferredHookManager::class),
                \DI\get(ContainerRegistryHookTargetResolver::class),
                \DI\get(QueuedHooksCleaner::class),
                static fn() => new EntriesIndexer(),
                \DI\get(HookLoggerInterface::class),
            ),
        ];

        $instanceRegistryDeps = [
            InstanceRegistryRuntimeHookResolver::class => \DI\autowire(InstanceRegistryRuntimeHookResolver::class)->constructor(
                \DI\get(HookLoggerInterface::class),
            ),
            WPHooksInstanceObjectCache::class => \DI\autowire(WPHooksInstanceObjectCache::class)->constructor(
                static fn(): string => \defined('WPLOKERBJM_TEST_ENV') ? get_stylesheet_directory() . "/tests/cache/WPHooksInstanceObjectCache.php" : get_stylesheet_directory() . '/cache/WPHooksInstanceObjectCache.php',
                \DI\get(HookLoggerInterface::class),
            ),
            InstanceRegistryDeferredHookManager::class => \DI\autowire(InstanceRegistryDeferredHookManager::class)->constructor(
                \DI\get(WPHookPlanProvider::class),
                \DI\get(InstanceRegistryRuntimeHookResolver::class),
                \DI\get(HookLoggerInterface::class),
            ),
            WPHooksInstanceRegistry::class => \DI\autowire(WPHooksInstanceRegistry::class)->constructor(
                \DI\get(InstanceRegistryDeferredHookManager::class),
                \DI\get(WPHookPlanProvider::class),
                \DI\get(QueuedHooksCleaner::class),
                \DI\get(InstanceRegistryRuntimeHookResolver::class),
                \DI\get(WPHooksInstanceObjectCache::class),
                \DI\get(HookLoggerInterface::class),
            ),
        ];

        return [
            ...$sharedRegistryDeps,
            ...$containerRegistryDeps,
            ...$instanceRegistryDeps,
        ];
    }

    private function dependencyService(): array
    {
        $dependencyInjector = [
            PlanCompiler::class => \DI\autowire(PlanCompiler::class),
            ScopeAccessFactory::class => \DI\autowire(ScopeAccessFactory::class),
            PlanCache::class => \DI\autowire(PlanCache::class)->constructor(
                static fn(): string => \defined('WPLOKERBJM_TEST_ENV') ? get_stylesheet_directory() . "/tests/cache/DependencyInjectorCache.php" : get_stylesheet_directory() . "/cache/DependencyInjectorCache.php"
            ),
            DependencyInjector::class => \DI\autowire(DependencyInjector::class)->constructor(
                \DI\get(ContainerInterface::class),
                \DI\get(ScopeAccessFactory::class),
                \DI\get(PlanCache::class),
                \DI\get(PlanCompiler::class),
            ),
        ];
        return $dependencyInjector;
    }
}
