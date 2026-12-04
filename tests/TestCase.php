<?php

namespace Diiimonn\QueueOnDemand\Tests;

use Diiimonn\QueueOnDemand\QueueOnDemandServiceProvider;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    protected string $workdir;

    protected function setUp(): void
    {
        $this->workdir = sys_get_temp_dir() . '/queue-on-demand-' . bin2hex(random_bytes(6));
        mkdir($this->workdir);
        touch($this->workdir . '/database.sqlite');

        parent::setUp();
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        foreach (glob($this->workdir . '/*') ?: [] as $file) {
            @unlink($file);
        }

        @rmdir($this->workdir);
    }

    protected function getPackageProviders($app): array
    {
        return [QueueOnDemandServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', $this->databaseConfig());
        $app['config']->set('queue.default', 'database');
        $app['config']->set('queue.connections.database', [
            'driver' => 'database',
            'connection' => 'testing',
            'table' => 'jobs',
            'queue' => 'default',
            'retry_after' => 60,
        ]);
        $app['config']->set('queue.failed.driver', 'null');
        $app['config']->set('cache.default', 'array');
    }

    /**
     * sqlite by default; QOD_DB_DRIVER=mysql|pgsql (with QOD_DB_HOST, QOD_DB_PORT,
     * QOD_DB_DATABASE, QOD_DB_USERNAME, QOD_DB_PASSWORD) runs the same tests there.
     *
     * @return array<string, mixed>
     */
    protected function databaseConfig(): array
    {
        $driver = getenv('QOD_DB_DRIVER') ?: 'sqlite';

        if ($driver === 'sqlite') {
            return [
                'driver' => 'sqlite',
                'database' => $this->workdir . '/database.sqlite',
                'prefix' => '',
                'foreign_key_constraints' => true,
            ];
        }

        return [
            'driver' => $driver,
            'host' => getenv('QOD_DB_HOST') ?: '127.0.0.1',
            'port' => getenv('QOD_DB_PORT') ?: ($driver === 'pgsql' ? '5432' : '3306'),
            'database' => getenv('QOD_DB_DATABASE') ?: 'testing',
            'username' => getenv('QOD_DB_USERNAME') ?: ($driver === 'pgsql' ? 'postgres' : 'root'),
            'password' => getenv('QOD_DB_PASSWORD') ?: '',
            'charset' => $driver === 'pgsql' ? 'utf8' : 'utf8mb4',
            'prefix' => '',
        ];
    }

    protected function createQueueTables(string $connection = 'testing'): void
    {
        $schema = Schema::connection($connection);

        $schema->dropIfExists('jobs');
        $schema->create('jobs', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });
    }
}
