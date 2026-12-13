<?php

declare(strict_types=1);

namespace Gemvc\Mesh\Sync\Protocol;

use Gemvc\Mesh\Contracts\Synchronization\SyncDisposition;

/**
 * Authenticated acknowledgement outcomes. REJECTED is protocol-local; the published
 * {@see SyncDisposition} enum has no rejected case and is not modified.
 */
enum AckOutcome: string
{
    case Applied = 'applied';
    case AlreadyApplied = 'already_applied';
    case Rejected = 'rejected';
    case Conflict = 'conflict';
    case Stale = 'stale';

    public function toDisposition(): ?SyncDisposition
    {
        return match ($this) {
            self::Applied => SyncDisposition::Applied,
            self::AlreadyApplied => SyncDisposition::Duplicate,
            self::Stale => SyncDisposition::Stale,
            self::Conflict => SyncDisposition::Conflict,
            self::Rejected => null,
        };
    }
}
