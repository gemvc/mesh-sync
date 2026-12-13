<?php

declare(strict_types=1);

namespace Gemvc\Mesh\Sync\Store;

interface SyncStore
{
    public function load(): SyncState;

    /**
     * @param callable(SyncState): SyncState $mutation
     */
    public function transact(callable $mutation): SyncState;
}
