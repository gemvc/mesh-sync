<?php

declare(strict_types=1);

namespace Gemvc\Mesh\Sync\Protocol;

use Gemvc\Mesh\Contracts\Exception\InvalidContractException;
use Gemvc\Mesh\Contracts\Identity\InstanceId;
use Gemvc\Mesh\Contracts\Identity\NetworkId;
use Gemvc\Mesh\Contracts\Security\SignedDocument;
use Gemvc\Mesh\Contracts\Synchronization\ChangeKind;
use Gemvc\Mesh\Identity\Jws\Rs256Signer;
use Gemvc\Mesh\Registry\Canonical\Json;
use Gemvc\Mesh\Registry\Document\SignedDocumentCodec;
use Gemvc\Mesh\Sync\Canonical\Canonical;

final class SyncEventCodec
{
    public const PROTOCOL = 'gemvc.mesh.sync';

    /**
     * @return array{
     *   digest: string,
     *   event_id: string,
     *   kind: ChangeKind,
     *   network_id: string,
     *   owner_instance_id: string,
     *   owner_revision: int,
     *   record_id: string,
     *   registry_document: SignedDocument
     * }
     */
    public static function decode(SignedDocument $event): array
    {
        $root = Json::object($event->payloadJson);
        $kindValue = $root['kind'] ?? null;
        $network = $root['network_id'] ?? null;
        $owner = $root['owner_instance_id'] ?? null;
        $revision = $root['owner_revision'] ?? null;
        $recordId = $root['record_id'] ?? null;
        $eventId = $root['event_id'] ?? null;
        $documentRow = $root['registry_document'] ?? null;
        $protocol = $root['protocol'] ?? null;
        if (
            $protocol !== self::PROTOCOL
            || !is_string($kindValue)
            || !is_string($network)
            || !is_string($owner)
            || !is_int($revision)
            || !is_string($recordId)
            || !is_string($eventId)
            || !is_array($documentRow)
        ) {
            throw new InvalidContractException('Synchronization event is invalid.');
        }
        $kind = ChangeKind::tryFrom($kindValue);
        if ($kind === null || $revision < 1 || $eventId === '' || $recordId === '') {
            throw new InvalidContractException('Synchronization event is invalid.');
        }
        $expected = self::eventId(self::body($kind, $network, $owner, $revision, $recordId, SignedDocumentCodec::fromArray($documentRow)));
        if ($expected !== $eventId) {
            throw new InvalidContractException('Synchronization event identifier does not match the canonical body.');
        }

        return [
            'digest' => Canonical::digest($event->payloadJson),
            'event_id' => $eventId,
            'kind' => $kind,
            'network_id' => $network,
            'owner_instance_id' => $owner,
            'owner_revision' => $revision,
            'record_id' => $recordId,
            'registry_document' => SignedDocumentCodec::fromArray($documentRow),
        ];
    }

    public static function encode(
        Rs256Signer $signer,
        \Gemvc\Mesh\Contracts\Identity\KeyId $keyId,
        ChangeKind $kind,
        NetworkId $network,
        InstanceId $owner,
        int $ownerRevision,
        string $recordId,
        SignedDocument $registryDocument,
    ): SignedDocument {
        $body = self::body($kind, $network->value, $owner->value, $ownerRevision, $recordId, $registryDocument);
        $eventId = self::eventId($body);
        $body['event_id'] = $eventId;
        $payload = Canonical::encode($body);

        return new SignedDocument($payload, $signer->sign($payload, $keyId), 1);
    }

    /**
     * @return array<string, mixed>
     */
    private static function body(
        ChangeKind $kind,
        string $network,
        string $owner,
        int $ownerRevision,
        string $recordId,
        SignedDocument $registryDocument,
    ): array {
        return [
            'kind' => $kind->value,
            'network_id' => $network,
            'owner_instance_id' => $owner,
            'owner_revision' => $ownerRevision,
            'protocol' => self::PROTOCOL,
            'protocol_version' => 1,
            'record_id' => $recordId,
            'registry_document' => SignedDocumentCodec::toArray($registryDocument),
        ];
    }

    /**
     * @param array<string, mixed> $body
     */
    private static function eventId(array $body): string
    {
        return Canonical::digest(Canonical::encode($body));
    }
}
