<?php

declare(strict_types=1);

namespace Gemvc\Mesh\Sync\Tests\Support;

use Gemvc\Mesh\Contracts\Support\UtcTimestamp;
use Gemvc\Mesh\Identity\Clock\InstantClock;

final class FixedClock implements InstantClock
{
    public function __construct(private UtcTimestamp $instant)
    {
    }

    public function set(UtcTimestamp $instant): void
    {
        $this->instant = $instant;
    }

    public function advance(int $seconds): void
    {
        $this->instant = UtcTimestamp::parse(
            $this->instant->instant->setTimestamp($this->instant->instant->getTimestamp() + $seconds)->format('Y-m-d\TH:i:s\Z')
        );
    }

    public function now(): UtcTimestamp
    {
        return $this->instant;
    }
}
