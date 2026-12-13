<?php

declare(strict_types=1);

namespace Gemvc\Mesh\Sync\Store;

final class InMemorySyncStore implements SyncStore
{
    private SyncState $state;

    public function __construct()
    {
        $this->state = SyncState::empty();
    }

    public function load(): SyncState
    {
        return $this->state;
    }

    /**
     * @param callable(SyncState): SyncState $mutation
     */
    public function transact(callable $mutation): SyncState
    {
        $this->state = $mutation($this->state);

        return $this->state;
    }
}
