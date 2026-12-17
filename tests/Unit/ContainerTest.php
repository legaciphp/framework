<?php

namespace Tests\Unit;

use Legaci\Container\BindingResolutionException;
use Legaci\Container\Container;
use PHPUnit\Framework\TestCase;

interface Clock
{
    public function now(): string;
}

class FixedClock implements Clock
{
    public function now(): string
    {
        return '2026-01-01';
    }
}

class Mailer
{
    public function __construct(public Clock $clock, public string $from = 'noreply@example.com')
    {
    }
}

class Newsletter
{
    public function __construct(public Mailer $mailer, public int $issue)
    {
    }

    public function send(Mailer $mailer, string $subject, int $copies = 1): string
    {
        return "{$subject} x{$copies} via ".$mailer->clock->now();
    }
}

class SelfReferencing
{
    public function __construct(public CycleB $b)
    {
    }
}

class CycleB
{
    public function __construct(public SelfReferencing $a)
    {
    }
}

class ContainerTest extends TestCase
{
    public function test_it_autowires_nested_dependencies_through_interface_bindings(): void
    {
        $container = new Container();
        $container->bind(Clock::class, FixedClock::class);

        $newsletter = $container->make(Newsletter::class, ['issue' => 7]);

        $this->assertSame(7, $newsletter->issue);
        $this->assertInstanceOf(FixedClock::class, $newsletter->mailer->clock);
        $this->assertSame('noreply@example.com', $newsletter->mailer->from);
    }

    public function test_singletons_are_shared_and_plain_bindings_are_not(): void
    {
        $container = new Container();
        $container->singleton(Clock::class, FixedClock::class);
        $container->bind(Mailer::class);

        $this->assertSame($container->make(Clock::class), $container->make(Clock::class));
        $this->assertNotSame($container->make(Mailer::class), $container->make(Mailer::class));
        $this->assertSame($container->make(Mailer::class)->clock, $container->make(Clock::class));
    }

    public function test_call_mixes_injected_services_named_parameters_and_defaults(): void
    {
        $container = new Container();
        $container->bind(Clock::class, FixedClock::class);

        $newsletter = $container->make(Newsletter::class, ['issue' => 1]);

        $result = $container->call([$newsletter, 'send'], ['subject' => 'Hello']);

        $this->assertSame('Hello x1 via 2026-01-01', $result);
    }

    public function test_aliases_resolve_to_the_same_instance(): void
    {
        $container = new Container();
        $container->singleton(Clock::class, FixedClock::class);
        $container->alias(Clock::class, 'clock');

        $this->assertSame($container->make(Clock::class), $container->get('clock'));
    }

    public function test_unbound_interface_fails_with_a_clear_message(): void
    {
        $this->expectException(BindingResolutionException::class);
        $this->expectExceptionMessage('is an interface and is not bound');

        (new Container())->make(Mailer::class);
    }

    public function test_unresolvable_primitive_names_the_parameter(): void
    {
        $container = new Container();
        $container->bind(Clock::class, FixedClock::class);

        $this->expectExceptionMessage('Unresolvable dependency [$issue]');

        $container->make(Newsletter::class);
    }

    public function test_circular_dependencies_are_reported_instead_of_overflowing(): void
    {
        $this->expectExceptionMessage('Circular dependency detected');

        (new Container())->make(SelfReferencing::class);
    }
}
