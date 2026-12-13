<?php

declare(strict_types=1);

namespace Gemvc\Mesh\Sync\Store;

final readonly class DeliveryObligation
{
    public function __construct(
        public string $eventId,
        public string $peerInstanceId,
        public int $generation,
        public DeliveryStatus $status,
        public int $attempts,
        public int $lastAttemptAt,
        public int $nextRetryAt,
        public ?string $ackDigest = null,
        public ?string $ackOutcome = null,
    ) {
    }

    public function isOpen(): bool
    {
        return $this->status === DeliveryStatus::Pending;
    }
}
