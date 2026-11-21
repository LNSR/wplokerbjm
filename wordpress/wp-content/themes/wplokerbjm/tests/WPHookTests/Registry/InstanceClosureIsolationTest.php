<?php

declare(strict_types=1);

namespace WPLokerBJM\Tests\WPHookTests\Registry;

use WPLokerBJM\Core\Container\Attributes\{Action, Filter};
use WPLokerBJM\Core\Container\Support\WPHooks\Janitor\QueuedHooksCleaner;
use WPLokerBJM\Core\Container\Support\WPHooks\Registry\{WPHooksInstanceObjectCache, WPHooksInstanceRegistry};
use WPLokerBJM\Tests\Support\WplokerbjmTestCase;

/**
 * Attribute closures are shared as templates by cached instance metadata.
 * Each live registration must receive its own fork so closure-local static
 * variables cannot leak between sibling instances of the same class.
 */
final class InstanceClosureIsolationTest extends WplokerbjmTestCase
{
    private WPHooksInstanceObjectCache $cache;
    private WPHooksInstanceRegistry $registry;

    protected function setUp(): void
    {
        parent::setUp();

        $this->cache = new WPHooksInstanceObjectCache();
        $this->registry = $this->container()->make(WPHooksInstanceRegistry::class, [
            'cache' => $this->cache,
            'queuedHooksCleaner' => new QueuedHooksCleaner(),
        ]);
    }

    public function testExecuteIfStaticStateIsIsolatedForCachedSiblingInstances(): void
    {
        $first = new StaticExecuteIfHost('first');
        $second = new StaticExecuteIfHost('second');

        $this->registry->registerHooksOn($first);
        self::assertNotNull(
            $this->cache->getNamedClass(StaticExecuteIfHost::class),
            'The first registration must populate the named-class metadata cache.',
        );

        $this->registry->registerHooksOn($second);

        apply_filters('rt_static_execute_if_isolation', 'value');

        self::assertSame(['first:value'], $first->captured);
        self::assertSame(['second:value'], $second->captured);
    }

    public function testRegisterIfStaticStateIsIsolatedForCachedSiblingInstances(): void
    {
        $first = new StaticRegisterIfHost();
        $second = new StaticRegisterIfHost();

        $this->registry->registerHooksOn($first);
        self::assertNotNull($this->cache->getNamedClass(StaticRegisterIfHost::class));

        $this->registry->registerHooksOn($second);

        $registrations = array_values(array_filter(
            $this->registeredHooks(),
            static fn(array $registered): bool => $registered['hook'] === 'rt_static_register_if_isolation',
        ));

        self::assertCount(2, $registrations, 'Each instance must pass its own registration gate.');
    }

    public function testDynamicHookClosureStaticStateIsIsolatedForCachedSiblingInstances(): void
    {
        $first = new StaticHookNameHost('first');
        $second = new StaticHookNameHost('second');

        $this->registry->registerHooksOn($first);
        self::assertNotNull($this->cache->getNamedClass(StaticHookNameHost::class));

        $this->registry->registerHooksOn($second);

        $firstHookRegistrations = array_filter(
            $this->registeredHooks(),
            static fn(array $registered): bool => $registered['hook'] === 'rt_static_dynamic_hook_1',
        );
        $secondHookRegistrations = array_filter(
            $this->registeredHooks(),
            static fn(array $registered): bool => $registered['hook'] === 'rt_static_dynamic_hook_2',
        );

        self::assertCount(2, $firstHookRegistrations, 'Both instances must resolve the template hook name independently.');
        self::assertCount(0, $secondHookRegistrations, 'The sibling instance must not inherit the template closure counter.');

        do_action('rt_static_dynamic_hook_1');

        self::assertSame(['first'], $first->captured);
        self::assertSame(['second'], $second->captured);
    }
}

final class StaticExecuteIfHost
{
    /** @var list<string> */
    public array $captured = [];

    public function __construct(private readonly string $id) {}

    #[Filter(
        hook: 'rt_static_execute_if_isolation',
        acceptedArgs: 1,
        executeIf: static function (): bool {
            static $calls = 0;
            return ++$calls === 1;
        },
    )]
    public function filter(string $value): string
    {
        $this->captured[] = $this->id . ':' . $value;
        return $value;
    }
}

final class StaticRegisterIfHost
{
    #[Action(
        hook: 'rt_static_register_if_isolation',
        registerIf: static function (): bool {
            static $calls = 0;
            return ++$calls === 1;
        },
    )]
    public function onAction(): void {}
}

final class StaticHookNameHost
{
    /** @var list<string> */
    public array $captured = [];

    public function __construct(private readonly string $id) {}

    #[Action(hook: static function (): string {
        static $calls = 0;
        return 'rt_static_dynamic_hook_' . ++$calls;
    })]
    public function onAction(): void
    {
        $this->captured[] = $this->id;
    }
}
