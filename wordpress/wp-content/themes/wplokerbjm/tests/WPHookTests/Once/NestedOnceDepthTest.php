<?php

declare(strict_types=1);

namespace WPLokerBJM\Tests\WPHookTests\Once;

use WPLokerBJM\Core\Container\Support\WPHooks\Registry\WPHooksContainerRegistry;
use WPLokerBJM\Tests\Support\WplokerbjmTestCase;

/**
 * Regression guard for deep nested `once` hooks.
 *
 * An outer once-hook dispatches a mid hook, which dispatches an inner hook —
 * and the inner handler re-enters the OUTER hook while the whole ancestry is
 * still on the dispatch stack.
 *
 * Pinned invariants:
 *  - every once-handler runs EXACTLY once (the nested re-entry is swallowed by
 *    the consumed guard, not re-dispatched);
 *  - the invocation order is outer → mid → inner;
 *  - each inner invocation immediately cleans the queued OUTER once-entries,
 *    so none of the three hooks survive in `$wp_filter` once the chain unwinds;
 *  - removing/consuming an earlier priority of `nested_outer` from inside the
 *    nested chain does NOT skip subsequent priorities (`20`, `30`) of `nested_outer`.
 */
final class NestedOnceDepthTest extends WplokerbjmTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->nestedOnceService = null;
        $this->container()->set(NestedOnceService::class, $this->nestedOnceService);
        $this->flushQueuedRemovalsAfterDispatch = false;
    }

    private ?NestedOnceService $nestedOnceService {
        get {
            return $this->nestedOnceService ??= new class() {
                public function __construct()
                {
                    !\class_exists(NestedOnceService::class) && \class_alias(__CLASS__, NestedOnceService::class);
                }

                public array $log = [];

                public int $outerRuns = 0;

                public int $outerNextPriorityRuns = 0;

                public int $outerAfterCleanupRuns = 0;

                public int $midRuns = 0;

                public int $innerRuns = 0;
                private bool $alreadyRun = false;

                public function outer(array $assertCallback): void
                {
                    if ($this->alreadyRun) {
                        $assertCallback[2](); // shouldnt run
                    }
                    $this->outerRuns++;
                    $this->log[] = 'outer';
                    \do_action('nested_mid', $assertCallback);
                    \do_action('nested_outer', $assertCallback);
                }

                public function outerNextPriority(array $assertCallback): void
                {
                    $this->outerNextPriorityRuns++;
                    $this->log[] = 'outer:20';
                }

                public function outerAfterCleanup(array $assertCallback): void
                {
                    $this->outerAfterCleanupRuns++;
                    $this->log[] = 'outer:30';
                }

                public function mid(array $assertCallback): void
                {
                    $assertCallback[0]();
                    $this->midRuns++;
                    $this->log[] = 'mid';
                    \do_action('nested_inner', $assertCallback);
                    \do_action('nested_outer', $assertCallback);
                }

                public function inner(array $assertCallback): void
                {
                    $assertCallback[1]();
                    $this->innerRuns++;
                    $this->log[] = 'inner';
                    $this->alreadyRun = true;

                    // Re-enter the outer hook while every ancestor is still on the stack.
                    \do_action('nested_outer', $assertCallback);
                    \do_action('nested_mid', $assertCallback);
                }
            };
        }
    }

    public function testNestedOnceChainRunsEachHandlerExactlyOnceAndCleansOuterEntriesImmediately(): void
    {
        $registry = $this->createContainerRegistry($this->nestedRegistrations());
        $registry->initialize();

        $this->assertNotNull($this->findRegisteredHook('action', 'nested_outer'));
        $this->assertNull($this->findRegisteredHook('action', 'nested_inner'));

        $assertCallback = [
            function () {
                $outerPriorities = \array_column(
                    \array_values(\array_filter(
                        $this->registeredHooks(),
                        static fn(array $row): bool => $row['hook'] === 'nested_outer',
                    )),
                    'priority',
                );
                $this->assertSame([20, 30], $outerPriorities);
            },
            fn() => $this->assertNull($this->findRegisteredHook('action', 'nested_mid')),
            $this->never(...),
        ];
        \do_action('nested_outer', $assertCallback);
        $this->assertNull($this->findRegisteredHook('action', 'nested_inner'));

        // Each once-handler ran exactly once — including subsequent priorities on nested_outer.
        $this->assertSame(1, $this->nestedOnceService->outerRuns);
        $this->assertSame(1, $this->nestedOnceService->outerNextPriorityRuns);
        $this->assertSame(1, $this->nestedOnceService->outerAfterCleanupRuns);
        $this->assertSame(1, $this->nestedOnceService->midRuns);
        $this->assertSame(1, $this->nestedOnceService->innerRuns);
        $this->assertSame(
            ['outer', 'mid', 'inner', 'outer:20', 'outer:30'],
            $this->nestedOnceService->log
        );

        // Once queued removals flush, none of the once handlers remain registered.
        $this->flushQueuedRemovalsAfterDispatch = true;
        $this->assertNull($this->findRegisteredHook('action', 'nested_outer'));
        $this->assertNull($this->findRegisteredHook('action', 'nested_mid'));
        $this->assertNull($this->findRegisteredHook('action', 'nested_inner'));
    }

    /**
     * @return list<array<string,mixed>>
     */
    private function nestedRegistrations(): array
    {
        return [
            [
                'class' => NestedOnceService::class,
                'method' => 'outer',
                'type' => 'action',
                'hook' => 'nested_outer',
                'priority' => 10,
                'acceptedArgs' => 1,
                'once' => true,
                'deferRegister' => false,
                'executeIf' => null,
                'executeIfParams' => [],
            ],
            [
                'class' => NestedOnceService::class,
                'method' => 'outerNextPriority',
                'type' => 'action',
                'hook' => 'nested_outer',
                'priority' => 20,
                'acceptedArgs' => 1,
                'once' => true,
                'deferRegister' => false,
                'executeIf' => null,
                'executeIfParams' => [],
            ],
            [
                'class' => NestedOnceService::class,
                'method' => 'outerAfterCleanup',
                'type' => 'action',
                'hook' => 'nested_outer',
                'priority' => 30,
                'acceptedArgs' => 1,
                'once' => true,
                'deferRegister' => false,
                'executeIf' => null,
                'executeIfParams' => [],
            ],
            [
                'class' => NestedOnceService::class,
                'method' => 'mid',
                'type' => 'action',
                'hook' => 'nested_mid',
                'priority' => 10,
                'acceptedArgs' => 1,
                'once' => true,
                'deferRegister' => true,
                'deferRegisterUntilHook' => 'nested_outer',
                'executeIf' => null,
                'executeIfParams' => [],
            ],
            [
                'class' => NestedOnceService::class,
                'method' => 'inner',
                'type' => 'action',
                'hook' => 'nested_inner',
                'priority' => 10,
                'acceptedArgs' => 1,
                'once' => true,
                'deferRegister' => true,
                'deferRegisterUntilHook' => 'nested_mid',
                'executeIf' => null,
                'executeIfParams' => [],
            ],
        ];
    }
}
