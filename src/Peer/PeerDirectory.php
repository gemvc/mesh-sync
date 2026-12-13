<?php

declare(strict_types=1);

namespace Gemvc\Mesh\Sync\Peer;

use Gemvc\Mesh\Contracts\Identity\InstanceId;

interface PeerDirectory
{
    /**
     * @return list<SyncPeer>
     */
    public function all(): array;

    public function find(InstanceId $instanceId): ?SyncPeer;
}
