<?php

declare(strict_types=1);

namespace WPLokerBJM\Tests\WPHookTests\Registry;

use Psr\Container\ContainerInterface;
use WPLokerBJM\Core\Container\Support\WPHooks\Registrations\HookRegistration;
use WPLokerBJM\Tests\Support\WplokerbjmTestCase;

/**
 * ContainerRegistry registrations share the scanner/provider lifecycle. These
 * tests pin the explicit per-registration fork contract even when multiple
 * HookRegistration objects reuse the same template closure.
 */
final class ContainerClosureIsolationTest extends WplokerbjmTestCase
{
    public function testExecuteIfStaticStateIsIsolatedForRegistrationsSharingTemplate(): void
    {
        $executeIf = static function (): bool {
            static $calls = 0;
            return ++$calls === 1;
        };

        $host = new ContainerForkHost();
        $registry = $this->createContainerRegistry(
            [
                $this->registration('first', 'container_fork_execute_a', $executeIf),
                $this->registration('second', 'container_fork_execute_b', $executeIf),
            ],
            $this->containerFor($host),
        );

        $registry->initialize();

        do_action('container_fork_execute_a');
        do_action('container_fork_execute_b');

        self::assertSame(['first', 'second'], $host->captured);
    }

    public function testRegisterIfStaticStateIsIsolatedForRegistrationsSharingTemplate(): void
    {
        $registerIf = static function (): bool {
            static $calls = 0;
            return ++$calls === 1;
        };

        $host = new ContainerForkHost();
        $registry = $this->createContainerRegistry(
            [
                $this->registration('first', 'container_fork_register_a', registerIf: $registerIf),
                $this->registration('second', 'container_fork_register_b', registerIf: $registerIf),
            ],
            $this->containerFor($host),
        );

        $registry->initialize();

        $registrations = array_values(array_filter(
            $this->registeredHooks(),
            static fn(array $registered): bool => str_starts_with($registered['hook'], 'container_fork_register_'),
        ));

        self::assertCount(2, $registrations, 'Each registration must evaluate the shared registerIf template independently.');
    }

    public function testDynamicHookClosureStaticStateIsIsolatedForRegistrationsSharingTemplate(): void
    {
        $hook = static function (): string {
            static $calls = 0;
            return 'container_fork_dynamic_' . ++$calls;
        };

        $host = new ContainerForkHost();
        $registry = $this->createContainerRegistry(
            [
                $this->registration('first', $hook),
                $this->registration('second', $hook),
            ],
            $this->containerFor($host),
        );

        $registry->initialize();

        $firstHook = array_filter(
            $this->registeredHooks(),
            static fn(array $registered): bool => $registered['hook'] === 'container_fork_dynamic_1',
        );
        $secondHook = array_filter(
            $this->registeredHooks(),
            static fn(array $registered): bool => $registered['hook'] === 'container_fork_dynamic_2',
        );

        self::assertCount(2, $firstHook, 'Both registrations must resolve the shared hook template independently.');
        self::assertCount(0, $secondHook, 'A sibling registration must not inherit the template closure counter.');

        do_action('container_fork_dynamic_1');

        self::assertSame(['first', 'second'], $host->captured);
    }

    public function testDeferRegisterUntilHookStaticStateIsIsolatedForRegistrationsSharingTemplate(): void
    {
        $trigger = static function (): string {
            static $calls = 0;
            return 'container_fork_trigger_' . ++$calls;
        };

        $host = new ContainerForkHost();
        $registry = $this->createContainerRegistry(
            [
                $this->registration('first', 'container_fork_deferred_a', deferRegisterUntilHook: $trigger),
                $this->registration('second', 'container_fork_deferred_b', deferRegisterUntilHook: $trigger),
            ],
            $this->containerFor($host),
        );

        $registry->initialize();

        self::assertCount(0, array_filter(
            $this->registeredHooks(),
            static fn(array $registered): bool => str_starts_with($registered['hook'], 'container_fork_deferred_'),
        ));

        do_action('container_fork_trigger_1');

        self::assertCount(2, array_filter(
            $this->registeredHooks(),
            static fn(array $registered): bool => str_starts_with($registered['hook'], 'container_fork_deferred_'),
        ), 'Both deferred registrations must resolve the shared trigger template independently.');
    }

    private function registration(
        string $method,
        string|\Closure $hook,
        ?\Closure $executeIf = null,
        ?\Closure $registerIf = null,
        ?\Closure $deferRegisterUntilHook = null,
    ): HookRegistration {
        return new HookRegistration(
            class: ContainerForkHost::class,
            method: $method,
            type: 'action',
            hook: $hook,
            executeIf: $executeIf,
            registerIf: $registerIf,
            deferRegisterUntilHook: $deferRegisterUntilHook,
        );
    }

    private function containerFor(ContainerForkHost $host): ContainerInterface
    {
        $container = $this->createStub(ContainerInterface::class);
        $container->method('has')
            ->willReturnCallback(static fn(string $class): bool => $class === ContainerForkHost::class);
        $container->method('get')
            ->willReturnCallback(static fn(string $class): object => $host);

        return $container;
    }
}

final class ContainerForkHost
{
    /** @var list<string> */
    public array $captured = [];

    public function first(): void
    {
        $this->captured[] = 'first';
    }

    public function second(): void
    {
        $this->captured[] = 'second';
    }
}
