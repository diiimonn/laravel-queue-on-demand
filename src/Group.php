<?php

namespace Diiimonn\QueueOnDemand;

use InvalidArgumentException;

final class Group
{
    /**
     * @param  list<string>  $queues
     * @param  array<string, scalar|null>  $options
     */
    public function __construct(
        public readonly string $name,
        public readonly array $queues,
        public readonly int $max,
        public readonly int $timeout,
        public readonly array $options = [],
    ) {
    }

    /**
     * Enabled groups from config, keyed by name. A group with max 0 is disabled.
     *
     * @param  array<string, mixed>  $config
     * @return array<string, Group>
     */
    public static function fromConfig(array $config): array
    {
        $groups = [];

        foreach ($config as $name => $group) {
            if (! is_array($group)) {
                throw new InvalidArgumentException("Queue group [{$name}] must be an array.");
            }

            $queues = $group['queues'] ?? [];

            if (is_string($queues)) {
                $queues = explode(',', $queues);
            }

            $queues = array_values(array_unique(array_filter(
                array_map(fn ($queue): string => trim((string) $queue), (array) $queues),
                fn (string $queue): bool => $queue !== ''
            )));

            if ($queues === []) {
                throw new InvalidArgumentException("Queue group [{$name}] has no queues.");
            }

            $max = (int) ($group['max'] ?? 1);

            if ($max <= 0) {
                continue;
            }

            $groups[(string) $name] = new self(
                (string) $name,
                $queues,
                $max,
                max(0, (int) ($group['timeout'] ?? 60)),
                (array) ($group['options'] ?? []),
            );
        }

        return $groups;
    }

    /**
     * @param  array<string, Group>  $groups
     * @return list<string>
     */
    public static function queuesOf(array $groups): array
    {
        $queues = [];

        foreach ($groups as $group) {
            array_push($queues, ...$group->queues);
        }

        return array_values(array_unique($queues));
    }
}
