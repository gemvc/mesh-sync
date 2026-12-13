<?php

declare(strict_types=1);

namespace Gemvc\Mesh\Sync\Peer;

use Gemvc\Mesh\Contracts\Identity\InstanceId;

final class StaticPeerDirectory implements PeerDirectory
{
    /** @var array<string, SyncPeer> */
    private array $peers = [];

    /**
     * @param list<SyncPeer> $peers
     */
    public function __construct(array $peers)
    {
        foreach ($peers as $peer) {
            $this->peers[$peer->instanceId->value] = $peer;
        }
    }

    public function replace(SyncPeer $peer): void
    {
        $this->peers[$peer->instanceId->value] = $peer;
    }

    public function remove(InstanceId $instanceId): void
    {
        unset($this->peers[$instanceId->value]);
    }

    /**
     * @return list<SyncPeer>
     */
    public function all(): array
    {
        return array_values($this->peers);
    }

    public function find(InstanceId $instanceId): ?SyncPeer
    {
        return $this->peers[$instanceId->value] ?? null;
    }
}
