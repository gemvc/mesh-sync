<?php

declare(strict_types=1);

namespace Gemvc\Mesh\Sync\Protocol;

use Gemvc\Mesh\Contracts\Exception\InvalidContractException;

final readonly class RetryPolicy
{
    public function __construct(
        public int $baseDelaySeconds = 1,
        public float $multiplier = 2.0,
        public int $maxDelaySeconds = 300,
        public float $jitterRatio = 0.2,
        public int $checkIntervalSeconds = 3600,
        public int $parallelism = 8,
    ) {
        if ($this->baseDelaySeconds < 1 || $this->maxDelaySeconds < $this->baseDelaySeconds) {
            throw new InvalidContractException('Retry delays are invalid.');
        }
        if ($this->multiplier < 1.0 || $this->jitterRatio < 0.0 || $this->jitterRatio > 1.0) {
            throw new InvalidContractException('Retry backoff is invalid.');
        }
        if ($this->checkIntervalSeconds < 1 || $this->parallelism < 1 || $this->parallelism > 64) {
            throw new InvalidContractException('Synchronization scheduling is invalid.');
        }
    }

    public function nextDelaySeconds(int $attempt): int
    {
        $safeAttempt = max(0, $attempt);
        $raw = $this->baseDelaySeconds * ($this->multiplier ** $safeAttempt);
        $capped = (int) min($this->maxDelaySeconds, max($this->baseDelaySeconds, (int) ceil($raw)));
        $jitter = (int) floor($capped * $this->jitterRatio * (random_int(0, 1000) / 1000));

        return min($this->maxDelaySeconds, $capped + $jitter);
    }
}
