<?php

declare(strict_types=1);

namespace Gemvc\Mesh\Sync\Store;

use Gemvc\Mesh\Contracts\Synchronization\ChangeKind;

final readonly class ReplicatedRecord
{
    public function __construct(
        public string $recordId,
        public ChangeKind $kind,
        public int $ownerRevision,
        public string $eventId,
        public string $digest,
        public bool $tombstone,
    ) {
    }

    /**
     * @return array{digest: string, event_id: string, kind: string, owner_revision: int, record_id: string, tombstone: bool}
     */
    public function fingerprintRow(): array
    {
        return [
            'digest' => $this->digest,
            'event_id' => $this->eventId,
            'kind' => $this->kind->value,
            'owner_revision' => $this->ownerRevision,
            'record_id' => $this->recordId,
            'tombstone' => $this->tombstone,
        ];
    }
}
