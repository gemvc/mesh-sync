<?php

declare(strict_types=1);

namespace Gemvc\Mesh\Sync\Http;

use Gemvc\Mesh\Contracts\Exception\InvalidContractException;
use Gemvc\Mesh\Contracts\Payload\ApplicationPayload;
use Gemvc\Mesh\Registry\Document\SignedDocumentCodec;
use Gemvc\Mesh\Sync\Engine\SyncNode;

final class SyncHttpFacade
{
    public function __construct(private readonly SyncNode $node)
    {
    }

    public function handle(string $method, ApplicationPayload $payload): ApplicationPayload
    {
        $document = SignedDocumentCodec::fromPayload($payload);
        $response = match ($method) {
            'receiveEvent' => $this->node->receiveEvent($document),
            'receiveCheck' => $this->node->receiveCheck($document),
            'receiveInventory' => $this->node->receiveInventory($document),
            'receiveFetch' => $this->node->receiveFetch($document),
            default => throw new InvalidContractException('Synchronization method is not published.'),
        };

        return SignedDocumentCodec::toPayload($response);
    }
}
