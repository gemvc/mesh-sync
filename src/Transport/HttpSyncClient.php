<?php

declare(strict_types=1);

namespace Gemvc\Mesh\Sync\Transport;

use Gemvc\Mesh\Contracts\Exception\TransportException;
use Gemvc\Mesh\Contracts\Identity\ServiceId;
use Gemvc\Mesh\Contracts\Manifest\HttpMethod;
use Gemvc\Mesh\Contracts\Payload\ApplicationPayload;
use Gemvc\Mesh\Contracts\Routing\LogicalRoute;
use Gemvc\Mesh\Contracts\Security\SignedDocument;
use Gemvc\Mesh\Contracts\Transport\HeaderMap;
use Gemvc\Mesh\Contracts\Transport\InvocationRequest;
use Gemvc\Mesh\Contracts\Transport\SynchronousInvoker;
use Gemvc\Mesh\Registry\Document\SignedDocumentCodec;
use Gemvc\Mesh\Sync\Http\SyncEndpoints;
use Gemvc\Mesh\Sync\Peer\SyncPeer;

final class HttpSyncClient implements SyncTransport
{
    public function __construct(
        private readonly SynchronousInvoker $invoker,
        private readonly float $deadlineSeconds = 8.0,
    ) {
    }

    public function deliver(SyncPeer $peer, SignedDocument $event): SignedDocument
    {
        return $this->call($peer->serviceId, 'receiveEvent', $event);
    }

    public function check(SyncPeer $peer, SignedDocument $request): SignedDocument
    {
        return $this->call($peer->serviceId, 'receiveCheck', $request);
    }

    public function inventory(SyncPeer $peer, SignedDocument $request): SignedDocument
    {
        return $this->call($peer->serviceId, 'receiveInventory', $request);
    }

    public function fetch(SyncPeer $peer, SignedDocument $request): SignedDocument
    {
        return $this->call($peer->serviceId, 'receiveFetch', $request);
    }

    private function call(ServiceId $serviceId, string $method, SignedDocument $document): SignedDocument
    {
        $response = $this->invoker->invoke(new InvocationRequest(
            new LogicalRoute($serviceId, SyncEndpoints::API_SERVICE, $method, HttpMethod::Post),
            new HeaderMap([]),
            [],
            SignedDocumentCodec::toPayload($document),
            $this->deadlineSeconds,
            null,
            null,
        ));
        if ($response->status < 200 || $response->status >= 300) {
            throw new TransportException('Synchronization HTTP operation returned status ' . $response->status . '.');
        }

        return SignedDocumentCodec::fromPayload($response->payload);
    }
}
