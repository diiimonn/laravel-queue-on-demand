<?php

namespace Diiimonn\QueueOnDemand\Renewal;

use Illuminate\Database\Connectors\ConnectionFactory;
use PDO;

final class DatabaseRenewal implements Renewal
{
    /**
     * @param  array<string, mixed>  $config  the database connection config
     */
    public function __construct(
        private readonly ConnectionFactory $factory,
        private readonly array $config,
        private readonly string $name,
        private readonly string $table,
        private readonly int|string $id,
    ) {
    }

    public function renew(): void
    {
        $config = $this->config;

        // A persistent PDO would hand back the socket inherited from the worker.
        if (isset($config['options'][PDO::ATTR_PERSISTENT])) {
            $config['options'][PDO::ATTR_PERSISTENT] = false;
        }

        $connection = $this->factory->make($config, $this->name);

        try {
            $connection->table($this->table)
                ->where('id', $this->id)
                ->whereNotNull('reserved_at')
                ->update(['reserved_at' => time()]);
        } finally {
            $connection->disconnect();
        }
    }
}
