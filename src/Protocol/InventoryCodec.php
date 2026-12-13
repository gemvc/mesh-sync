<?php

declare(strict_types=1);

namespace Gemvc\Mesh\Sync\Protocol;

use Gemvc\Mesh\Contracts\Exception\InvalidContractException;
use Gemvc\Mesh\Contracts\Identity\InstanceId;
use Gemvc\Mesh\Contracts\Identity\KeyId;
use Gemvc\Mesh\Contracts\Identity\NetworkId;
use Gemvc\Mesh\Contracts\Security\SignedDocument;
use Gemvc\Mesh\Identity\Jws\Rs256Signer;
use Gemvc\Mesh\Registry\Canonical\Json;
use Gemvc\Mesh\Registry\Document\SignedDocumentCodec;
use Gemvc\Mesh\Sync\Canonical\Canonical;
use Gemvc\Mesh\Sync\Store\SyncState;

final class InventoryCodec
{
    /**
     * @return list<array{digest: string, event_id: string, kind: string, owner_revision: int, record_id: string, tombstone: bool}>
     */
    public static function decode(SignedDocument $document): array
    {
        $root = Json::object($document->payloadJson);
        $rows = $root['records'] ?? null;
        if (!is_array($rows) || ($rows !== [] && !array_is_list($rows))) {
            throw new InvalidContractException('Synchronization inventory is invalid.');
        }
        $records = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                throw new InvalidContractException('Synchronization inventory is invalid.');
            }
            $recordId = $row['record_id'] ?? null;
            $digest = $row['digest'] ?? null;
            $eventId = $row['event_id'] ?? null;
            $kind = $row['kind'] ?? null;
            $revision = $row['owner_revision'] ?? null;
            $tombstone = $row['tombstone'] ?? null;
            if (
                !is_string($recordId)
                || !is_string($digest)
                || !is_string($eventId)
                || !is_string($kind)
                || !is_int($revision)
                || !is_bool($tombstone)
            ) {
                throw new InvalidContractException('Synchronization inventory is invalid.');
            }
            $records[] = [
                'digest' => $digest,
                'event_id' => $eventId,
                'kind' => $kind,
                'owner_revision' => $revision,
                'record_id' => $recordId,
                'tombstone' => $tombstone,
            ];
        }

        return $records;
    }

    public static function encode(Rs256Signer $signer, KeyId $keyId, NetworkId $network, InstanceId $sender, SyncState $state): SignedDocument
    {
        $rows = [];
        foreach ($state->records as $record) {
            $rows[] = $record->fingerprintRow();
        }
        usort($rows, static fn (array $a, array $b): int => strcmp((string) $a['record_id'], (string) $b['record_id']));
        $payload = Canonical::encode([
            'network_id' => $network->value,
            'protocol' => SyncEventCodec::PROTOCOL,
            'records' => $rows,
            'sender_instance_id' => $sender->value,
        ]);

        return new SignedDocument($payload, $signer->sign($payload, $keyId), 1);
    }

    /**
     * @param list<string> $eventIds
     */
    public static function fetchRequest(
        Rs256Signer $signer,
        KeyId $keyId,
        InstanceId $sender,
        array $eventIds,
    ): SignedDocument {
        $payload = Canonical::encode([
            'event_ids' => $eventIds,
            'protocol' => SyncEventCodec::PROTOCOL,
            'sender_instance_id' => $sender->value,
        ]);

        return new SignedDocument($payload, $signer->sign($payload, $keyId), 1);
    }

    /**
     * @return list<string>
     */
    public static function decodeFetchRequest(SignedDocument $document): array
    {
        $root = Json::object($document->payloadJson);
        $ids = $root['event_ids'] ?? null;
        if (!is_array($ids) || ($ids !== [] && !array_is_list($ids))) {
            throw new InvalidContractException('Synchronization fetch request is invalid.');
        }
        $eventIds = [];
        foreach ($ids as $id) {
            if (!is_string($id) || $id === '') {
                throw new InvalidContractException('Synchronization fetch request is invalid.');
            }
            $eventIds[] = $id;
        }

        return $eventIds;
    }

    /**
     * @param list<SignedDocument> $events
     */
    public static function fetchResponse(Rs256Signer $signer, KeyId $keyId, array $events): SignedDocument
    {
        $rows = [];
        foreach ($events as $event) {
            $rows[] = SignedDocumentCodec::toArray($event);
        }
        $payload = Canonical::encode([
            'events' => $rows,
            'protocol' => SyncEventCodec::PROTOCOL,
        ]);

        return new SignedDocument($payload, $signer->sign($payload, $keyId), 1);
    }

    /**
     * @return list<SignedDocument>
     */
    public static function decodeFetchResponse(SignedDocument $document): array
    {
        $root = Json::object($document->payloadJson);
        $rows = $root['events'] ?? null;
        if (!is_array($rows) || ($rows !== [] && !array_is_list($rows))) {
            throw new InvalidContractException('Synchronization fetch response is invalid.');
        }
        $events = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                throw new InvalidContractException('Synchronization fetch response is invalid.');
            }
            $events[] = SignedDocumentCodec::fromArray($row);
        }

        return $events;
    }
}
