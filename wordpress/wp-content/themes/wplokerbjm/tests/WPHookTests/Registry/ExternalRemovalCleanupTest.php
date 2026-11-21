<?php

declare(strict_types=1);

namespace WPLokerBJM\Tests\WPHookTests\Registry;

use WPLokerBJM\Core\Container\Attributes\Action;
use WPLokerBJM\Core\Container\Support\WPHooks\Janitor\QueuedHooksCleaner;
use WPLokerBJM\Core\Container\Support\WPHooks\Provider\WPHookPlanProvider;
use WPLokerBJM\Core\Container\Support\WPHooks\Registry\DeferredManager\InstanceRegistryDeferredHookManager;
use WPLokerBJM\Core\Container\Support\WPHooks\Registry\Resolver\InstanceRegistryRuntimeHookResolver;
use WPLokerBJM\Core\Container\Support\WPHooks\Registry\{WPHooksContainerRegistry, WPHooksInstanceObjectCache, WPHooksInstanceRegistry};
use WPLokerBJM\Tests\Support\Fixtures\OnUnregisterLiveService;
use WPLokerBJM\Tests\Support\WplokerbjmTestCase;

/**
 * Pins the registry bookkeeping side of EXTERNAL WordPress removal.
 *
 * `remove_all_actions()` / `remove_all_filters()` drop the last strong
 * reference to the invoker; its destructor must run the registry cleanup
 * callback so the registry forgets the entry completely:
 *  - active `$handlers` / `$weakRegistry` records,
 *  - `$entriesByInvokers` weak maps,
 *  - `QueuedHooksCleaner` once-entry tracking,
 *  - `EntriesIndexer` hook/class/callable/namespace/tag buckets,
 *  - and the `onUnregisterDo` side effect.
 ** Note: No explicit \gc_collect_cycles() called otherwise circular reference may goes unnoticed.
 * 
 */
final class ExternalRemovalCleanupTest extends WplokerbjmTestCase
{
    public function testRemoveAllActionsCleansContainerRegistryBookkeeping(): void
    {
        $registry = $this->createContainerRegistry([
            $this->registration('external_hook', 'onAlpha', 10),
            $this->registration('external_hook', 'onBeta', 20),
            $this->registration('external_hook', 'onAlpha', 30, ['once' => true]),
        ]);
        $registry->initialize();

        $indexer = $this->privateValue($registry, 'entriesIndexer');

        self::assertCount(3, $this->privateValue($registry, 'handlers'));
        self::assertArrayHasKey('external_hook', $indexer->byHook);

        $hook = $this->findRegisteredHook('action', 'external_hook');
        self::assertNotNull($hook);
        $reference = \WeakReference::create($hook['callable']);
        unset($hook);

        \remove_all_actions('external_hook');

        self::assertNull($reference->get(), 'WordPress must be the sole strong owner of active invokers');
        self::assertSame([], $this->privateValue($registry, 'handlers'));
        self::assertCount(0, $this->privateValue($registry, 'entriesByInvokers'));
        self::assertSame([], $indexer->byHook);
        self::assertSame([], $indexer->byClass);
        self::assertSame([], $indexer->byCallable);
        self::assertSame([], $indexer->byNamespace);
        self::assertSame([], $indexer->byTag);

        // Selectors are idempotent no-ops once the bookkeeping is gone.
        $registry->unregisterByHook('external_hook');
        self::assertSame([], $this->privateValue($registry, 'handlers'));
    }

    public function testRemoveAllFiltersCleansContainerRegistryBookkeeping(): void
    {
        $registry = $this->createContainerRegistry([
            $this->registration('external_filter', 'onAlpha', 10, ['type' => 'filter']),
        ]);
        $registry->initialize();

        $indexer = $this->privateValue($registry, 'entriesIndexer');
        self::assertNotNull($this->findRegisteredHook('filter', 'external_filter'));
        self::assertArrayHasKey('external_filter', $indexer->byHook);

        \remove_all_filters('external_filter');

        self::assertNull($this->findRegisteredHook('filter', 'external_filter'));
        self::assertSame([], $this->privateValue($registry, 'handlers'));
        self::assertCount(0, $this->privateValue($registry, 'entriesByInvokers'));
        self::assertSame([], $indexer->byHook);
        self::assertSame([], $indexer->byClass);
        self::assertSame([], $indexer->byNamespace);
    }

    public function testRemoveAllActionsRunsOnUnregisterDoCleanup(): void
    {
        $cleanups = 0;

        $registry = $this->createContainerRegistry([
            $this->registration('external_cleanup', 'onAlpha', 10, [
                'onUnregisterDo' => static function () use (&$cleanups): void {
                    $cleanups++;
                },
            ]),
        ]);
        $registry->initialize();

        \remove_all_actions('external_cleanup');

        self::assertSame(1, $cleanups, 'external removal must run the cleanup exactly once');
    }

    public function testUnsetContainerRegistryRemoveWordpressBookkeeping(): void
    {
        $count = 0;
        $registry = $this->createContainerRegistry([
            $this->registration('external_cleanup', 'onAlpha', 10, ['onUnregisterDo' => static function () use (&$count) {
                $count++;
            }])
        ]);
        $registerRef = \WeakReference::create($registry);
        $registry->initialize();
        self::assertNotNull($this->findRegisteredHook('action', 'external_cleanup'), 'the registry must register all hook when initialized');
        unset($registry);
        self::assertNull($registerRef->get(), 'the registry reference must be null');
        self::assertNull($this->findRegisteredHook('action', 'external_cleanup'), 'the registry must unregister all hooks when unset');
        self::assertSame(1, $count, 'external removal must run the cleanup exactly once');
    }
    public function testUnsetInstanceRegistryRemoveWordpressBookkeeping(): void
    {
        $service = new class {
            public int $runs = 0;
            public int $unregisterRuns = 0;

            #[Action('external_instance_hook', 10)]
            #[Action('external_instance_hook', 20, onUnregisterDo: static function (?self $self) {
                $self->unregisterRuns++;
            })]
            public function onHook(): void
            {
                $this->runs++;
            }
        };

        $registry = $this->createInstanceRegistry();
        $registerRef = \WeakReference::create($registry);
        $registry->registerHooksOn($service);
        self::assertNotNull($this->findRegisteredHook('action', 'external_instance_hook'), 'the registry must register all hook in instance');
        unset($registry);
        self::assertNull($registerRef->get(), 'the registry reference must be null');
        self::assertNull($this->findRegisteredHook('action', 'external_instance_hook'), 'the registry must unregister all hooks when unset');
        self::assertSame(0, $service->runs, 'the hook must not be run');
        self::assertSame(1, $service->unregisterRuns, 'external removal must run the cleanup exactly once');
    }
    public function testTransientContainerRegistryFromContainerCleansOnRelease(): void
    {
        for ($iteration = 0; $iteration < 50; ++$iteration) {
            $hook = "external_transient_container_hook_{$iteration}";

            $registry = $this->container()->make(WPHooksContainerRegistry::class, [
                'scanner' => $this->scannerReturning([
                    $this->registration($hook, 'onAlpha', 10),
                ]),
            ]);

            $registryRef = \WeakReference::create($registry);

            $registry->initialize();

            self::assertNotNull(
                $this->findRegisteredHook('action', $hook),
                "transient registry must register hooks in lifecycle {$iteration}"
            );

            unset($registry);

            self::assertNull(
                $registryRef->get(),
                "transient registry must be released in lifecycle {$iteration}"
            );

            self::assertNull(
                $this->findRegisteredHook('action', $hook),
                "releasing transient registry must unregister hooks in lifecycle {$iteration}"
            );
        }
    }

    public function testTransientInstanceRegistryFromContainerCleansOnRelease(): void
    {
        for ($iteration = 0; $iteration < 50; ++$iteration) {
            $hook = "external_transient_instance_hook_{$iteration}";

            $service = new class($hook) {
                public function __construct(
                    private readonly string $hook
                ) {}

                #[Action(static function (?self $self): string {
                    return $self?->hook;
                }, 10)]
                public function onHook(): void {}
            };

            $registry = $this->container()->make(WPHooksInstanceRegistry::class);
            $registryRef = \WeakReference::create($registry);

            $registry->registerHooksOn($service);

            self::assertNotNull(
                $this->findRegisteredHook('action', $hook),
                "transient registry must register hooks in lifecycle {$iteration}"
            );

            unset($registry);

            self::assertNull(
                $registryRef->get(),
                "transient registry must be released in lifecycle {$iteration}"
            );

            self::assertNull(
                $this->findRegisteredHook('action', $hook),
                "releasing transient registry must unregister hooks in lifecycle {$iteration}"
            );

            unset($service);
        }
    }

    public function testScopedContainerRegistryReleaseAllBookkeepingRemovesHooks(): void
    {
        $registry = $this->createContainerRegistry([
            $this->registration('external_scoped_container_hook', 'onAlpha', 10),
        ]);

        for ($iteration = 0; $iteration < 50; ++$iteration) {
            $registry->initialize();

            self::assertNotNull(
                $this->findRegisteredHook('action', 'external_scoped_container_hook'),
                "hook must be registered in lifecycle {$iteration}"
            );

            $registry->releaseAllBookkeeping();

            self::assertNull(
                $this->findRegisteredHook('action', 'external_scoped_container_hook'),
                "scoped teardown must unregister hooks in lifecycle {$iteration}"
            );

            self::assertEmpty(
                $this->privateValue($registry, 'handlers'),
                "handler bookkeeping must be empty after lifecycle {$iteration}"
            );

            self::assertEmpty(
                $this->privateValue($registry, 'entriesByInvokers'),
                "invoker bookkeeping must be empty after lifecycle {$iteration}"
            );
        }
    }

    public function testScopedInstanceRegistryReleaseAllBookkeepingRemovesHooks(): void
    {
        $registry = $this->createInstanceRegistry();

        for ($iteration = 0; $iteration < 50; ++$iteration) {
            $service = new class {
                #[Action('external_scoped_instance_hook', 10)]
                public function onHook(): void {}
            };

            $registry->registerHooksOn($service);

            self::assertNotNull(
                $this->findRegisteredHook('action', 'external_scoped_instance_hook'),
                "owner hooks must be registered in lifecycle {$iteration}"
            );

            $registry->releaseAllBookkeeping();

            self::assertNull(
                $this->findRegisteredHook('action', 'external_scoped_instance_hook'),
                "scoped teardown must unregister owner hooks in lifecycle {$iteration}"
            );

            self::assertEmpty(
                $this->privateValue($registry, 'weakRegistry'),
                "owner registry must be empty after lifecycle {$iteration}"
            );

            self::assertEmpty(
                $this->privateValue($registry, 'entriesByInvokers'),
                "invoker registry must be empty after lifecycle {$iteration}"
            );

            unset($service);
        }
    }

    public function testRemoveAllActionsCleansInstanceRegistryBookkeeping(): void
    {
        $service = new class {
            public int $runs = 0;

            #[Action('external_instance_hook', 10)]
            #[Action('external_instance_hook', 20)]
            public function onHook(): void
            {
                $this->runs++;
            }
        };

        $registry = $this->createInstanceRegistry();
        $registry->registerHooksOn($service);

        self::assertCount(2, $this->privateValue($registry, 'weakRegistry')[$service] ?? []);
        self::assertCount(2, $this->privateValue($registry, 'entriesByInvokers'));

        $hook = $this->findRegisteredHook('action', 'external_instance_hook');
        self::assertNotNull($hook);
        $reference = \WeakReference::create($hook['callable']);
        unset($hook);

        \remove_all_actions('external_instance_hook');

        self::assertNull($reference->get());
        self::assertSame([], $this->privateValue($registry, 'weakRegistry')[$service] ?? []);
        self::assertCount(0, $this->privateValue($registry, 'entriesByInvokers'));

        // Idempotent: the owner has no records left to release.
        $registry->unregisterHooksOn($service);
    }

    public function testRemoveAllActionsCleansPropertyHookBookkeeping(): void
    {
        $service = new class {
            public int $runs = 0;

            #[Action('external_property_hook', 10)]
            public \Closure $handler {
                get => $this->handler ??= function (): void {
                    $this->runs++;
                };
            }
        };

        $registry = $this->createInstanceRegistry();
        $registry->registerHooksOn($service);

        $handlers = $this->privateValue($registry, 'weakRegistry')[$service] ?? [];
        self::assertCount(1, $handlers);

        \remove_all_actions('external_property_hook');

        self::assertSame([], $this->privateValue($registry, 'weakRegistry')[$service] ?? []);
        self::assertCount(0, $this->privateValue($registry, 'entriesByInvokers'));
    }

    public function testReconcileBookkeepingFullPoolCheckCleansContainerRegistryWhenInvokerRetained(): void
    {
        $cleanups = 0;

        $registry = $this->createContainerRegistry([
            $this->registration('reconcile_container_hook', 'onAlpha', 10, [
                'onUnregisterDo' => static function () use (&$cleanups): void {
                    $cleanups++;
                },
            ]),
        ]);
        $registry->initialize();

        $hook = $this->findRegisteredHook('action', 'reconcile_container_hook');
        self::assertNotNull($hook);

        // Hold a strong reference so __destruct() is not triggered on removal,
        // and keep the named hook key in $GLOBALS['wp_filter'] so count($wp_filter) does not change.
        $retainedCallable = $hook['callable'];
        \add_action('reconcile_container_hook', static fn(): null => null, 99);
        \remove_action('reconcile_container_hook', $retainedCallable, 10);

        $indexer = $this->privateValue($registry, 'entriesIndexer');
        self::assertCount(1, $this->privateValue($registry, 'handlers'));
        self::assertCount(1, $this->privateValue($registry, 'entriesByInvokers'));
        self::assertArrayHasKey('reconcile_container_hook', $indexer->byHook);

        $result = $registry->reconcileBookkeeping(true);

        self::assertSame(1, $result->liveRegistration);
        self::assertSame(0, $result->deferredRegistrationScheduler);
        self::assertSame(1, $cleanups);
        self::assertSame([], $this->privateValue($registry, 'handlers'));
        self::assertCount(0, $this->privateValue($registry, 'entriesByInvokers'));
        self::assertSame([], $indexer->byHook);

        // Subsequent forced full check is a no-op once reconciled.
        $secondResult = $registry->reconcileBookkeeping(true);
        self::assertSame(0, $secondResult->liveRegistration);

        unset($retainedCallable);
    }

    public function testReconcileBookkeepingFullPoolCheckCleansInstanceRegistryWhenInvokerRetained(): void
    {
        $cleanups = 0;
        $service = new class($cleanups) {
            public function __construct(
                private int &$cleanups
            ) {}

            #[Action('reconcile_instance_hook', 10, onUnregisterDo: static function (?self $self): void {
                $self->cleanups++;
            })]
            public function onHook(): void {}
        };

        $registry = $this->createInstanceRegistry();
        $registry->registerHooksOn($service);

        $hook = $this->findRegisteredHook('action', 'reconcile_instance_hook');
        self::assertNotNull($hook);

        // Retain strong reference so the invoker stays alive after external removal.
        $retainedCallable = $hook['callable'];
        \add_action('reconcile_instance_hook', static fn(): null => null, 99);
        \remove_action('reconcile_instance_hook', $retainedCallable, 10);

        self::assertCount(1, $this->privateValue($registry, 'weakRegistry')[$service] ?? []);
        self::assertCount(1, $this->privateValue($registry, 'entriesByInvokers'));

        $result = $registry->reconcileBookkeeping(true);

        self::assertSame(1, $result->liveRegistration);
        self::assertSame(0, $result->deferredRegistrationScheduler);
        self::assertSame(1, $cleanups);
        self::assertSame([], $this->privateValue($registry, 'weakRegistry')[$service] ?? []);
        self::assertCount(0, $this->privateValue($registry, 'entriesByInvokers'));

        // Subsequent forced full check finds no remaining orphaned entries.
        $secondResult = $registry->reconcileBookkeeping(true);
        self::assertSame(0, $secondResult->liveRegistration);

        unset($retainedCallable);
    }

    public function testWPHookDestructTriggersReconciliationOnContainerRegistryWhenInvokerRetained(): void
    {
        $cleanups = 0;

        $registry = $this->createContainerRegistry([
            $this->registration('wp_hook_gc_container_action', 'onAlpha', 10, [
                'onUnregisterDo' => static function () use (&$cleanups): void {
                    $cleanups++;
                },
            ]),
        ]);
        $registry->initialize();

        $hook = $this->findRegisteredHook('action', 'wp_hook_gc_container_action');
        self::assertNotNull($hook);

        // Hold a strong reference to the invoker so its own __destruct() does not fire.
        $retainedCallable = $hook['callable'];
        $wpHookRef = \WeakReference::create($GLOBALS['wp_filter']['wp_hook_gc_container_action']);
        unset($hook);

        \remove_all_actions('wp_hook_gc_container_action');

        self::assertNull($wpHookRef->get(), 'WP_Hook must be collected to trigger wpHookDestructCommand');

        $indexer = $this->privateValue($registry, 'entriesIndexer');
        self::assertSame(1, $cleanups);
        self::assertSame([], $this->privateValue($registry, 'handlers'));
        self::assertCount(0, $this->privateValue($registry, 'entriesByInvokers'));
        self::assertSame([], $indexer->byHook);

        unset($retainedCallable);
    }

    public function testWPHookDestructTriggersReconciliationOnInstanceRegistryWhenInvokerRetained(): void
    {
        $cleanups = 0;
        $service = new class($cleanups) {
            public function __construct(
                private int &$cleanups
            ) {}

            #[Action('wp_hook_gc_instance_action', 10, onUnregisterDo: static function (?self $self): void {
                $self->cleanups++;
            })]
            public function onHook(): void {}
        };

        $registry = $this->createInstanceRegistry();
        $registry->registerHooksOn($service);

        $hook = $this->findRegisteredHook('action', 'wp_hook_gc_instance_action');
        self::assertNotNull($hook);

        // Hold a strong reference to the invoker so its own __destruct() does not fire.
        $retainedCallable = $hook['callable'];
        $wpHookRef = \WeakReference::create($GLOBALS['wp_filter']['wp_hook_gc_instance_action']);
        unset($hook);

        \remove_all_actions('wp_hook_gc_instance_action');

        self::assertNull($wpHookRef->get(), 'WP_Hook must be collected to trigger wpHookDestructCommand');

        self::assertSame(1, $cleanups);
        self::assertSame([], $this->privateValue($registry, 'weakRegistry')[$service] ?? []);
        self::assertCount(0, $this->privateValue($registry, 'entriesByInvokers'));

        unset($retainedCallable);
    }
    public function testRemoveAllActionsWithPriorityTripsSentinelOnContainerRegistryWhenInvokerRetained(): void
    {
        $removedCleanups = 0;
        $keptCleanups = 0;

        $registry = $this->createContainerRegistry([
            $this->registration('external_prio_action', 'onAlpha', 10, [
                'onUnregisterDo' => static function () use (&$removedCleanups): void {
                    $removedCleanups++;
                },
            ]),
            $this->registration('external_prio_action', 'onBeta', 20, [
                'onUnregisterDo' => static function () use (&$keptCleanups): void {
                    $keptCleanups++;
                },
            ]),
        ]);
        $registry->initialize();

        $wpHookRef = \WeakReference::create($GLOBALS['wp_filter']['external_prio_action']);

        $removedHook = $this->findRegisteredHook('action', 'external_prio_action');
        self::assertNotNull($removedHook);
        self::assertIsObject($removedHook['sentinel']);
        $retainedCallable = $removedHook['callable'];
        $removedSentinelRef = \WeakReference::create($removedHook['sentinel']);
        unset($removedHook);

        \remove_all_actions('external_prio_action', 10);

        self::assertNotNull($wpHookRef->get(), 'WP_Hook must stay alive when only priority 10 is removed');
        self::assertNull($removedSentinelRef->get(), 'priority 10 sentinel must be collected even while invoker is retained');
        self::assertSame(1, $removedCleanups);
        self::assertSame(0, $keptCleanups);

        $handlers = $this->privateValue($registry, 'handlers');
        self::assertCount(1, $handlers);
        self::assertSame(20, reset($handlers)->priority);
        self::assertCount(1, $this->privateValue($registry, 'entriesByInvokers'));

        unset($retainedCallable);
    }

    public function testRemoveAllFiltersWithPriorityTripsSentinelOnContainerRegistryWhenInvokerRetained(): void
    {
        $removedCleanups = 0;

        $registry = $this->createContainerRegistry([
            $this->registration('external_prio_filter', 'onAlpha', 10, [
                'type' => 'filter',
                'onUnregisterDo' => static function () use (&$removedCleanups): void {
                    $removedCleanups++;
                },
            ]),
            $this->registration('external_prio_filter', 'onBeta', 20, [
                'type' => 'filter',
            ]),
        ]);
        $registry->initialize();

        $wpHookRef = \WeakReference::create($GLOBALS['wp_filter']['external_prio_filter']);

        $removedHook = $this->findRegisteredHook('filter', 'external_prio_filter');
        self::assertNotNull($removedHook);
        self::assertIsObject($removedHook['sentinel']);
        $retainedCallable = $removedHook['callable'];
        $removedSentinelRef = \WeakReference::create($removedHook['sentinel']);
        unset($removedHook);

        \remove_all_filters('external_prio_filter', 10);

        self::assertNotNull($wpHookRef->get(), 'WP_Hook must stay alive when only priority 10 is removed');
        self::assertNull($removedSentinelRef->get(), 'priority 10 sentinel must be collected even while invoker is retained');
        self::assertSame(1, $removedCleanups);

        $handlers = $this->privateValue($registry, 'handlers');
        self::assertCount(1, $handlers);
        self::assertSame(20, reset($handlers)->priority);
        self::assertCount(1, $this->privateValue($registry, 'entriesByInvokers'));

        unset($retainedCallable);
    }

    public function testRemoveAllActionsWithPriorityTripsSentinelOnInstanceRegistryWhenInvokerRetained(): void
    {
        $removedCleanups = 0;
        $keptCleanups = 0;

        $service = new class($removedCleanups, $keptCleanups) {
            public function __construct(
                private int &$removedCleanups,
                private int &$keptCleanups,
            ) {}

            #[Action('external_prio_instance_hook', 10, onUnregisterDo: static function (?self $self): void {
                $self->removedCleanups++;
            })]
            #[Action('external_prio_instance_hook', 20, onUnregisterDo: static function (?self $self): void {
                $self->keptCleanups++;
            })]
            public function onHook(): void {}
        };

        $registry = $this->createInstanceRegistry();
        $registry->registerHooksOn($service);

        $wpHookRef = \WeakReference::create($GLOBALS['wp_filter']['external_prio_instance_hook']);

        $removedHook = $this->findRegisteredHook('action', 'external_prio_instance_hook');
        self::assertNotNull($removedHook);
        self::assertIsObject($removedHook['sentinel']);
        $retainedCallable = $removedHook['callable'];
        $removedSentinelRef = \WeakReference::create($removedHook['sentinel']);
        unset($removedHook);

        \remove_all_actions('external_prio_instance_hook', 10);

        self::assertNotNull($wpHookRef->get(), 'WP_Hook must stay alive when only priority 10 is removed');
        self::assertNull($removedSentinelRef->get(), 'priority 10 sentinel must be collected even while invoker is retained');
        self::assertSame(1, $removedCleanups);
        self::assertSame(0, $keptCleanups);

        $remaining = $this->privateValue($registry, 'weakRegistry')[$service] ?? [];
        self::assertCount(1, $remaining);
        self::assertSame(20, $remaining[array_key_first($remaining)]->priority);
        self::assertCount(1, $this->privateValue($registry, 'entriesByInvokers'));

        unset($retainedCallable);
    }

    public function testOwnerGoneCleanInstanceRegistryBookkeeping(): void
    { {
            $service = new class {
                public int $runs = 0;

                #[Action('external_instance_hook', 10)]
                #[Action('external_instance_hook', 20)]
                public function onHook(): void
                {
                    $this->runs++;
                }
                #[Action('external_instance_hook_1', 10)]
                #[Action('external_instance_hook_1', 20)]
                public function onHook1(): void
                {
                    $this->runs++;
                }
            };

            $registry = $this->createInstanceRegistry();
            $registry->registerHooksOn($service);

            self::assertCount(4, $this->privateValue($registry, 'weakRegistry')[$service] ?? []);
            self::assertCount(4, $this->privateValue($registry, 'entriesByInvokers'));

            self::assertNotNull($this->findRegisteredHook('action', 'external_instance_hook'));

            unset($service);

            self::assertNull($this->findRegisteredHook('action', 'external_instance_hook'));
            self::assertCount(0, $this->privateValue($registry, 'weakRegistry'));
            self::assertCount(0, $this->privateValue($registry, 'entriesByInvokers'));
        }
    }

    // ── helpers ─────────────────────────────────────────────────────

    /**
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private function registration(string $hook, string $method, int $priority, array $extra = []): array
    {
        return [
            'class' => OnUnregisterLiveService::class,
            'method' => $method,
            'type' => 'action',
            'hook' => $hook,
            'priority' => $priority,
            'acceptedArgs' => 1,
            ...$extra,
        ];
    }

    private function privateValue(object $object, string $property): mixed
    {
        return (new \ReflectionProperty($object, $property))->getValue($object);
    }
}
