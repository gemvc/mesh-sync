<?php

declare(strict_types=1);

namespace Gemvc\Mesh\Sync\Transport;

use Gemvc\Mesh\Contracts\Exception\TransportException;
use Gemvc\Mesh\Contracts\Security\SignedDocument;
use Gemvc\Mesh\Sync\Engine\SyncNode;
use Gemvc\Mesh\Sync\Peer\SyncPeer;

final class InMemorySyncMesh implements SyncTransport
{
    /** @var array<string, SyncNode> */
    private array $nodes = [];

    /** @var array<string, true> */
    public array $offline = [];

    /** @var array<string, true> */
    public array $loseAck = [];

    public int $deliveries = 0;

    public int $checks = 0;

    public int $inventories = 0;

    public int $fetches = 0;

    public function attach(string $instanceId, SyncNode $node): void
    {
        $this->nodes[$instanceId] = $node;
    }

    public function deliver(SyncPeer $peer, SignedDocument $event): SignedDocument
    {
        $node = $this->node($peer->instanceId->value);
        $this->deliveries++;
        $ack = $node->receiveEvent($event);
        if (isset($this->loseAck[$peer->instanceId->value])) {
            throw new TransportException('Acknowledgement was lost after commit.');
        }

        return $ack;
    }

    public function check(SyncPeer $peer, SignedDocument $request): SignedDocument
    {
        $this->checks++;

        return $this->node($peer->instanceId->value)->receiveCheck($request);
    }

    public function inventory(SyncPeer $peer, SignedDocument $request): SignedDocument
    {
        $this->inventories++;

        return $this->node($peer->instanceId->value)->receiveInventory($request);
    }

    public function fetch(SyncPeer $peer, SignedDocument $request): SignedDocument
    {
        $this->fetches++;

        return $this->node($peer->instanceId->value)->receiveFetch($request);
    }

    private function node(string $instanceId): SyncNode
    {
        if (isset($this->offline[$instanceId]) || !isset($this->nodes[$instanceId])) {
            throw new TransportException('Synchronization peer is unreachable.');
        }

        return $this->nodes[$instanceId];
    }
}
