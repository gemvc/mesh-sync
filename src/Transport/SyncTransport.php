<?php

declare(strict_types=1);

namespace Gemvc\Mesh\Sync\Transport;

use Gemvc\Mesh\Contracts\Security\SignedDocument;
use Gemvc\Mesh\Sync\Peer\SyncPeer;

interface SyncTransport
{
    public function deliver(SyncPeer $peer, SignedDocument $event): SignedDocument;

    public function check(SyncPeer $peer, SignedDocument $request): SignedDocument;

    public function inventory(SyncPeer $peer, SignedDocument $request): SignedDocument;

    public function fetch(SyncPeer $peer, SignedDocument $request): SignedDocument;
}
