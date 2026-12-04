<?php

namespace Diiimonn\QueueOnDemand\Tests\Unit;

use Diiimonn\QueueOnDemand\Group;
use Diiimonn\QueueOnDemand\WorkerArguments;
use PHPUnit\Framework\TestCase;

class WorkerArgumentsTest extends TestCase
{
    private const WORKER = [
        'stop_when_empty_for' => 5,
        'max_jobs' => 100,
        'max_time' => 300,
        'memory' => 192,
        'tries' => 3,
    ];

    public function test_worker_waits_a_little_before_exiting_when_supported(): void
    {
        $group = new Group('web', ['high', 'default'], 2, 90);

        $this->assertSame([
            'connection' => 'redis',
            '--name' => 'web',
            '--queue' => 'high,default',
            '--stop-when-empty-for' => 5,
            '--sleep' => 1,
            '--max-jobs' => 100,
            '--max-time' => 300,
            '--memory' => 192,
            '--tries' => 3,
            '--timeout' => 90,
        ], WorkerArguments::for('redis', $group, self::WORKER));
    }

    public function test_falls_back_to_stop_when_empty(): void
    {
        $group = new Group('web', ['default'], 2, 60);

        $arguments = WorkerArguments::for('database', $group, self::WORKER, false);

        $this->assertTrue($arguments['--stop-when-empty']);
        $this->assertArrayNotHasKey('--stop-when-empty-for', $arguments);

        $arguments = WorkerArguments::for('database', $group, ['stop_when_empty_for' => 0] + self::WORKER);

        $this->assertTrue($arguments['--stop-when-empty']);
    }

    public function test_group_options_add_override_or_remove(): void
    {
        $group = new Group('web', ['default'], 2, 60, ['backoff' => 10, '--tries' => 5, 'max-jobs' => false]);

        $arguments = WorkerArguments::for('database', $group, self::WORKER);

        $this->assertSame(10, $arguments['--backoff']);
        $this->assertSame(5, $arguments['--tries']);
        $this->assertArrayNotHasKey('--max-jobs', $arguments);
    }

    public function test_command_line_form(): void
    {
        $argv = WorkerArguments::toArgv([
            'connection' => 'database',
            '--queue' => 'a,b',
            '--stop-when-empty' => true,
            '--tries' => 1,
        ]);

        $this->assertSame(['queue:work', 'database', '--queue=a,b', '--stop-when-empty', '--tries=1'], $argv);
    }
}
