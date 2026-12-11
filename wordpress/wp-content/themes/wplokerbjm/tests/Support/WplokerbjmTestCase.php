<?php

declare(strict_types=1);

namespace WPLokerBJM\Tests\Support;

use PHPUnit\Framework\TestCase;
use \DI\Container;
use Psr\Container\ContainerInterface;
use WPLokerBJM\Core\Container\Support\WPHooks\Indexers\EntriesIndexer;
use WPLokerBJM\Core\Container\Support\WPHooks\Janitor\QueuedHooksCleaner;
use WPLokerBJM\Core\Container\Support\WPHooks\Registry\{Resolver\InstanceRegistryRuntimeHookResolver, WPHooksContainerRegistry, WPHooksInstanceObjectCache, WPHooksInstanceRegistry};
use WPLokerBJM\Core\Container\Support\WPHooks\Registry\DeferredManager\{ContainerRegistryDeferredHookManager, InstanceRegistryDeferredHookManager};
use WPLokerBJM\Core\Container\Support\WPHooks\Registry\Resolver\ContainerRegistryHookTargetResolver;
use WPLokerBJM\Core\Container\Support\WPHooks\Provider\WPHookPlanProvider;
use WPLokerBJM\Core\Container\Support\WPHooks\Logger\{HookLoggerInterface, NullHookLogger};
use WPLokerBJM\Core\Container\Support\WPHooks\WPHooksScanner;

/**
 * @phpstan-type WPHookCallbackMeta array{
 *     hook: string,
 *     callable: callable,
 *     priority: int,
 *     acceptedArgs: int,
 *     sentinel: object|null
 * }
 */
abstract class WplokerbjmTestCase extends TestCase
{
    private static $mockCache = [];

    /**
     * When true the hook-inspection helpers flush queued once-hook removals
     * before reading WordPress state, so assertions observe the settled
     * (post-removal) registrations. Set to false to inspect the raw queue
     * while entries are still deferred — e.g. to assert the queued state and
     * then flush it explicitly with @see self::flushQueuedRemovals.
     */
    protected bool $flushQueuedRemovalsAfterDispatch = true;
    public protected(set) QueuedHooksCleaner|\WeakReference|null $queuedHooksCleaner = null {
        get {
            if (!($this->queuedHooksCleaner instanceof \WeakReference)) return $this->queuedHooksCleaner ??= new QueuedHooksCleaner();
            if ($this->queuedHooksCleaner->get() === null) return $this->queuedHooksCleaner = new QueuedHooksCleaner();
            return $this->queuedHooksCleaner->get();
        }
        set => $value instanceof \WeakReference ? $value : \WeakReference::create($value);
    }

    protected function setUp(): void
    {
        parent::setUp();

        ProxyContainer::boot();
        ProxyContainer::resetPerTest();

        // Reset mock cache per test
        self::$mockCache = [];

        // Initialize Brain Monkey
        \Brain\Monkey\setup();


        // Mock essential WordPress functions
        \Brain\Monkey\Functions\when('get_stylesheet_directory')->justReturn(dirname(__DIR__, 2));
        \Brain\Monkey\Functions\when('wp_remote_retrieve_response_code')->alias(function ($response) {
            return $response['response']['code'] ?? 200;
        });
        \Brain\Monkey\Functions\when('wp_remote_retrieve_body')->alias(function ($response) {
            return $response['body'] ?? '';
        });
        // Note: wp_remote_get and wp_remote_post are mocked per-test as needed to avoid conflicts
        \Brain\Monkey\Functions\when('register_rest_route')->justReturn(true);
        \Brain\Monkey\Functions\when('sanitize_text_field')->alias(function ($value) {
            return trim(strip_tags((string) $value));
        });
        \Brain\Monkey\Functions\when('wp_kses_post')->alias(function ($value) {
            return (string) $value;
        });
        \Brain\Monkey\Functions\when('get_stylesheet')->justReturn('wplokerbjm');
        \Brain\Monkey\Functions\when('is_admin')->justReturn(false);
        \Brain\Monkey\Functions\when('sanitize_email')->alias(function ($value) {
            return filter_var((string) $value, FILTER_SANITIZE_EMAIL);
        });
        \Brain\Monkey\Functions\when('esc_url_raw')->alias(function ($value) {
            return trim((string) $value);
        });
        \Brain\Monkey\Functions\when('wp_cache_get')->alias(function ($key, $group) {
            return self::$mockCache[$key] ?? false;
        });
        \Brain\Monkey\Functions\when('wp_cache_set')->alias(function ($key, $value, $group, $expiration) {
            self::$mockCache[$key] = $value;
            return true;
        });
        \Brain\Monkey\Functions\when('wp_cache_delete')->alias(function ($key, $group) {
            unset(self::$mockCache[$key]);
            return true;
        });

        $this->setupWordPressHookMocks();
    }

    /**
     * Reset the real WordPress hook engine globals for the current test.
     *
     * The engine itself (`add_action` / `add_filter` / `do_action` /
     * `apply_filters` / `remove_action` / ... / WP_Hook) is loaded from
     * `wp-includes/plugin.php` in tests/bootstrap.php — no Brain Monkey
     * function mocks are used for hooks. Only its state needs resetting,
     * because PHPUnit runs every test in the same process.
     *
     * @return void
     */
    protected function setupWordPressHookMocks(): void
    {
        $GLOBALS['wp_filter'] = [];
        $GLOBALS['wp_actions'] = [];
        $GLOBALS['wp_filters'] = [];
        $GLOBALS['wp_current_filter'] = [];
    }

    /**
     * Return the hooks currently registered in WordPress, flattened across
     * every hook name and priority.
     *
     * Each entry exposes `hook`, `callable`, `priority` and `acceptedArgs`.
     * WordPress does not record whether a hook was registered via
     * `add_action` or `add_filter` (both use the same engine), so no `type`
     * key is provided.
     *
     * @return array<int,WPHookCallbackMeta>
     */
    protected function registeredHooks(): array
    {
        if ($this->flushQueuedRemovalsAfterDispatch) {
            ($this->flushQueuedRemovals)($this->queuedHooksCleaner);
        }

        $hooks = [];

        foreach ($GLOBALS['wp_filter'] ?? [] as $hookName => $wpHook) {
            if (!$wpHook instanceof \WP_Hook) {
                continue;
            }

            foreach ($wpHook->callbacks as $priority => $callbacks) {
                foreach ($callbacks as $callback) {
                    $hooks[] = [
                        'hook' => $hookName,
                        'callable' => $callback['function'],
                        'priority' => (int) $priority,
                        'acceptedArgs' => (int) ($callback['accepted_args'] ?? 1),
                        'sentinel' => $callback['wphooks_entry_sentinel'] ?? null
                    ];
                }
            }
        }

        return $hooks;
    }

    /**
     * Registered hooks minus the control-plane event bridges.
     *
     * Both registries expose their selector APIs through raw WordPress events. Those listeners
     * are infrastructure, not application registrations, so assertions about
     * "nothing was registered" should use this view.
     *
     * @return list<WPHookCallbackMeta>
     */
    protected function registeredApplicationHooks(): array
    {
        static $bridgeHooks = null;
        $bridgeHooks ??= [
            ...\array_keys(WPHooksContainerRegistry::EVENT_BRIDGE_HOOKS),
            ...\array_keys(WPHooksInstanceRegistry::EVENT_BRIDGE_HOOKS),
        ];

        return \array_values(\array_filter(
            $this->registeredHooks(),
            static fn(array $registered): bool => !\in_array($registered['hook'], $bridgeHooks, true),
        ));
    }

    /**
     * Find the first registered callback for the given hook name.
     *
     * The `$type` parameter is kept for call-site compatibility; the real
     * WordPress engine does not distinguish actions from filters.
     *
     * @param string $type 'action' or 'filter' (ignored)
     * @param string $hook Hook name
     * @return ?WPHookCallbackMeta
     * }
     */
    protected function findRegisteredHook(string $type, string $hook): ?array
    {
        if ($this->flushQueuedRemovalsAfterDispatch) {
            ($this->flushQueuedRemovals)($this->queuedHooksCleaner);
        }

        foreach ($GLOBALS['wp_filter'][$hook]->callbacks ?? [] as $priority => $callbacks) {
            foreach ($callbacks as $callback) {
                return [
                    'hook' => $hook,
                    'callable' => $callback['function'],
                    'priority' => (int) $priority,
                    'acceptedArgs' => (int) ($callback['accepted_args'] ?? 1),
                    'sentinel' => $callback['wphooks_entry_sentinel'] ?? null
                ];
            }
        }

        return null;
    }

    private ?\Closure $flushQueuedRemovals = null {
        get {
            return $this->flushQueuedRemovals ??= \Closure::bind(static function (QueuedHooksCleaner $cleaner) {
                $queued = \count($cleaner->scheduler::$queuedRemovalEntry);
                if ($queued === 0) return;

                foreach ($cleaner->scheduler::$queuedRemovalEntry as $idx => $entry) {
                    $cleaner->scheduleCleanUpCallback($entry);
                }
                $cleaner->removeCleanerItsScheduler();
            }, null, $this->queuedHooksCleaner);
        }
    }

    protected function tearDown(): void
    {
        // Clean up Brain Monkey mocks
        \Brain\Monkey\tearDown();
        $dir = \dirname(__DIR__, 1);
        $cacheDir = $dir . '/cache';
        if (is_dir($cacheDir)) {
            $files = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($cacheDir, \RecursiveDirectoryIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST,
            );

            foreach ($files as $fileInfo) {
                $todo = $fileInfo->isDir() ? 'rmdir' : 'unlink';
                $todo($fileInfo->getRealPath());
            }

            rmdir($cacheDir);
        }
        parent::tearDown();
    }

    protected function container(): Container
    {
        return ProxyContainer::container();
    }

    /**
     * Scanner stub for tests that seed raw registrations directly.
     *
     * @param array<int, mixed> $registrations
     */
    protected function scannerReturning(array $registrations, ?WPHookPlanProvider $planProvider = null): WPHooksScanner
    {
        return new ArrayHookScanner(
            $registrations,
            $planProvider ?? new WPHookPlanProvider($this->container()),
        );
    }

    /**
     * Central factory for building the container-backed hook registry.
     *
     * Holds the full collaborator wiring (plan provider, deferred-hook
     * manager, hook-target resolver) so new constructor parameters only
     * ever need to be added here — not at every test construction site.
     */
    protected function createContainerRegistry(array $registrations, ?ContainerInterface $container = null, ?HookLoggerInterface $logger = null): WPHooksContainerRegistry
    {
        $container ??= $this->container();
        $logger ??= $this->container()->get(HookLoggerInterface::class);
        $planProvider = new WPHookPlanProvider($container ?? $this->container(), $logger);
        $resolver = new ContainerRegistryHookTargetResolver();
        $entriesIndexer = new EntriesIndexer();
        $queuedHooksCleaner = new QueuedHooksCleaner($logger);
        $this->queuedHooksCleaner = \WeakReference::create($queuedHooksCleaner);

        $registry = new WPHooksContainerRegistry(
            $container,
            $this->scannerReturning($registrations, $planProvider),
            $planProvider,
            new ContainerRegistryDeferredHookManager($planProvider, $resolver, $entriesIndexer, $logger),
            $resolver,
            $queuedHooksCleaner,
            $entriesIndexer,
            $logger
        );
        return $registry;
    }

    protected function createInstanceRegistry(?Container $container = null, ?HookLoggerInterface $logger = null): WPHooksInstanceRegistry
    {
        $container ??= $this->container();
        $cleaner = new QueuedHooksCleaner();
        $logger ??= new NullHookLogger();
        $provider = new WPHookPlanProvider($container, $logger);
        $this->queuedHooksCleaner = $cleaner;

        return new WPHooksInstanceRegistry(
            new InstanceRegistryDeferredHookManager($provider),
            $provider,
            $cleaner,
            new InstanceRegistryRuntimeHookResolver(),
            new WPHooksInstanceObjectCache(),
        );
    }
}
