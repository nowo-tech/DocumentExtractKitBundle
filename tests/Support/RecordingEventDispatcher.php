<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Support;

use Psr\EventDispatcher\EventDispatcherInterface;
use Throwable;

use function array_filter;
use function array_values;

/**
 * PSR-14 dispatcher that records events; `$failFor` makes dispatching an event of that class throw (after recording).
 */
final class RecordingEventDispatcher implements EventDispatcherInterface
{
    /** @var list<object> */
    public array $events = [];

    /** @var array<class-string, Throwable> */
    public array $failFor = [];

    public function dispatch(object $event): object
    {
        $this->events[] = $event;
        if (isset($this->failFor[$event::class])) {
            throw $this->failFor[$event::class];
        }

        return $event;
    }

    /**
     * The recorded events of a class.
     *
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return list<T>
     */
    public function ofClass(string $class): array
    {
        /* @var list<T> */
        return array_values(array_filter($this->events, static fn (object $e): bool => $e instanceof $class));
    }
}
