<?php

namespace Diiimonn\QueueOnDemand\Tests\Unit;

use Diiimonn\QueueOnDemand\Group;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class GroupTest extends TestCase
{
    public function test_queues_may_be_a_comma_separated_string(): void
    {
        $groups = Group::fromConfig(['web' => ['queues' => 'high, default,,high', 'max' => 2]]);

        $this->assertSame(['high', 'default'], $groups['web']->queues);
        $this->assertSame(2, $groups['web']->max);
        $this->assertSame(60, $groups['web']->timeout);
    }

    public function test_a_group_with_max_zero_is_disabled(): void
    {
        $groups = Group::fromConfig([
            'on' => ['queues' => ['a'], 'max' => 1],
            'off' => ['queues' => ['b'], 'max' => 0],
        ]);

        $this->assertSame(['on'], array_keys($groups));
        $this->assertSame(['a'], Group::queuesOf($groups));
    }

    public function test_a_group_without_queues_is_an_error(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Group::fromConfig(['broken' => ['queues' => [], 'max' => 1]]);
    }
}
