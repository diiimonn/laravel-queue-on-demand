<?php

namespace Diiimonn\QueueOnDemand\Tests\Unit;

use Diiimonn\QueueOnDemand\Group;
use Diiimonn\QueueOnDemand\Planner;
use PHPUnit\Framework\TestCase;

class PlannerTest extends TestCase
{
    /** @return array<string, Group> */
    private function sampleGroups(): array
    {
        return Group::fromConfig([
            'web' => ['queues' => ['high', 'default'], 'max' => 3],
            'reports' => ['queues' => ['reports'], 'max' => 2],
            'mail' => ['queues' => ['mail'], 'max' => 1],
        ]);
    }

    public function test_idle_queues_start_nothing(): void
    {
        $this->assertSame([], (new Planner(10, 10))->plan($this->sampleGroups(), [], []));
        $this->assertSame([], (new Planner(10, 10))->plan($this->sampleGroups(), ['high' => 0, 'reports' => 0], []));
    }

    public function test_workers_never_outnumber_ready_jobs(): void
    {
        $plan = (new Planner(10, 10))->plan($this->sampleGroups(), ['default' => 1], []);

        $this->assertSame(['web' => 1], $plan);
    }

    public function test_a_group_is_filled_up_to_its_max(): void
    {
        $plan = (new Planner(10, 10))->plan($this->sampleGroups(), ['high' => 2, 'default' => 50], []);

        $this->assertSame(['web' => 3], $plan);
    }

    public function test_running_workers_count_against_the_group_max(): void
    {
        $plan = (new Planner(10, 10))->plan($this->sampleGroups(), ['default' => 50], ['web' => 2]);

        $this->assertSame(['web' => 1], $plan);
    }

    public function test_every_busy_group_gets_a_worker_before_any_gets_a_second(): void
    {
        $plan = (new Planner(10, 3))->plan(
            $this->sampleGroups(),
            ['default' => 1000, 'reports' => 1000, 'mail' => 1],
            []
        );

        $this->assertSame(['web' => 1, 'reports' => 1, 'mail' => 1], $plan);
    }

    public function test_the_global_max_is_never_exceeded(): void
    {
        $plan = (new Planner(4, 10))->plan(
            $this->sampleGroups(),
            ['default' => 1000, 'reports' => 1000, 'mail' => 1],
            ['web' => 1, 'reports' => 1]
        );

        $this->assertSame(2, array_sum($plan));
        $this->assertSame([], (new Planner(2, 10))->plan($this->sampleGroups(), ['mail' => 5], ['web' => 2]));
    }

    public function test_spawn_per_tick_limits_a_burst(): void
    {
        $plan = (new Planner(10, 2))->plan($this->sampleGroups(), ['default' => 1000], []);

        $this->assertSame(['web' => 2], $plan);
    }
}
