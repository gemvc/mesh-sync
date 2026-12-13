<?php

declare(strict_types=1);

namespace Gemvc\Mesh\Sync\Protocol;

use Gemvc\Mesh\Sync\Canonical\Canonical;
use Gemvc\Mesh\Sync\Store\SyncState;

final class Fingerprint
{
    public static function of(SyncState $state): string
    {
        $rows = [];
        foreach ($state->records as $record) {
            $rows[] = $record->fingerprintRow();
        }
        usort(
            $rows,
            static fn (array $left, array $right): int => strcmp((string) $left['record_id'], (string) $right['record_id']),
        );

        return Canonical::digest(Canonical::encode(['records' => $rows]));
    }
}
