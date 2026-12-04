<?php

namespace Diiimonn\QueueOnDemand\Renewal;

/**
 * Extends the reservation of one running job. Called from the forked pulser
 * process: it must open its own connection and close it again, never touching the
 * worker's connections it inherited.
 */
interface Renewal
{
    public function renew(): void;
}
