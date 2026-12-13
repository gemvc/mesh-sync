<?php

declare(strict_types=1);

namespace Gemvc\Mesh\Sync\Store;

use Gemvc\Mesh\Contracts\Security\SignedDocument;

final readonly class SyncState
{
    /**
     * @param array<string, ReplicatedRecord> $records
     * @param array<string, SignedDocument> $events
     * @param array<string, DeliveryObligation> $obligations
     * @param array<string, int> $ownerRevisions
     */
    public function __construct(
        public int $generation,
        public array $records,
        public array $events,
        public array $obligations,
        public array $ownerRevisions,
        public int $lastReconcileAt = 0,
        public int $nextCheckAt = 0,
        public string $networkId = '',
        public string $issuerKeyId = '',
    ) {
    }

    public static function empty(): self
    {
        return new self(0, [], [], [], [], 0, 0, '', '');
    }
}
