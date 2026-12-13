<?php

declare(strict_types=1);

namespace Gemvc\Mesh\Sync\Store;

use Gemvc\Mesh\Contracts\Exception\InvalidContractException;
use Gemvc\Mesh\Contracts\Synchronization\ChangeKind;
use Gemvc\Mesh\Registry\Canonical\Json;
use Gemvc\Mesh\Registry\Document\SignedDocumentCodec;

final class FileSyncStore implements SyncStore
{
    public function __construct(
        private readonly string $path,
        private readonly string $networkId = '',
        private readonly string $issuerKeyId = '',
    ) {
        if ($path === '' || str_contains($path, "\0")) {
            throw new InvalidContractException('Synchronization store path is invalid.');
        }
    }

    public function load(): SyncState
    {
        $handle = $this->open();
        try {
            $state = $this->decode(stream_get_contents($handle));
            $this->assertEpoch($state);

            return $state;
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * @param callable(SyncState): SyncState $mutation
     */
    public function transact(callable $mutation): SyncState
    {
        $handle = $this->open();
        try {
            $current = $this->decode(stream_get_contents($handle));
            $this->assertEpoch($current);
            $next = $this->stamp($current, $mutation($current));
            $json = Json::encode($this->encode($next));
            rewind($handle);
            if (ftruncate($handle, 0) === false || fwrite($handle, $json) === false) {
                throw new InvalidContractException('Synchronization store could not be written.');
            }
            fflush($handle);

            return $next;
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /** @return resource */
    private function open()
    {
        $directory = dirname($this->path);
        if (!is_dir($directory) && !mkdir($directory, 0770, true) && !is_dir($directory)) {
            throw new InvalidContractException('Synchronization store directory could not be created.');
        }
        $handle = fopen($this->path, 'c+');
        if ($handle === false || !flock($handle, LOCK_EX)) {
            throw new InvalidContractException('Synchronization store could not be locked.');
        }
        rewind($handle);

        return $handle;
    }

    /**
     * @return array<string, mixed>
     */
    private function encode(SyncState $state): array
    {
        $records = [];
        foreach ($state->records as $record) {
            $records[] = $record->fingerprintRow();
        }
        $events = [];
        foreach ($state->events as $eventId => $document) {
            $events[] = ['event_id' => $eventId, 'document' => SignedDocumentCodec::toArray($document)];
        }
        $obligations = [];
        foreach ($state->obligations as $key => $row) {
            $obligations[] = [
                'ack_digest' => $row->ackDigest,
                'ack_outcome' => $row->ackOutcome,
                'attempts' => $row->attempts,
                'event_id' => $row->eventId,
                'generation' => $row->generation,
                'key' => $key,
                'last_attempt_at' => $row->lastAttemptAt,
                'next_retry_at' => $row->nextRetryAt,
                'peer_instance_id' => $row->peerInstanceId,
                'status' => $row->status->value,
            ];
        }

        return [
            'events' => $events,
            'generation' => $state->generation,
            'issuer_key_id' => $state->issuerKeyId,
            'last_reconcile_at' => $state->lastReconcileAt,
            'network_id' => $state->networkId,
            'next_check_at' => $state->nextCheckAt,
            'obligations' => $obligations,
            'owner_revisions' => $state->ownerRevisions,
            'records' => $records,
        ];
    }

    private function decode(string|false $raw): SyncState
    {
        if ($raw === false || $raw === '') {
            return SyncState::empty();
        }
        $root = Json::object($raw);
        $generation = $root['generation'] ?? null;
        if (!is_int($generation) || $generation < 0) {
            throw new InvalidContractException('Synchronization store generation is invalid.');
        }
        $records = [];
        $recordRows = $root['records'] ?? [];
        if (!is_array($recordRows) || ($recordRows !== [] && !array_is_list($recordRows))) {
            throw new InvalidContractException('Synchronization store records are invalid.');
        }
        foreach ($recordRows as $row) {
            if (!is_array($row)) {
                throw new InvalidContractException('Synchronization store records are invalid.');
            }
            $record = $this->record($row);
            $records[$record->recordId] = $record;
        }
        $events = [];
        $eventRows = $root['events'] ?? [];
        if (!is_array($eventRows) || ($eventRows !== [] && !array_is_list($eventRows))) {
            throw new InvalidContractException('Synchronization store events are invalid.');
        }
        foreach ($eventRows as $row) {
            if (!is_array($row)) {
                throw new InvalidContractException('Synchronization store events are invalid.');
            }
            $eventId = $row['event_id'] ?? null;
            $document = $row['document'] ?? null;
            if (!is_string($eventId) || !is_array($document)) {
                throw new InvalidContractException('Synchronization store events are invalid.');
            }
            $events[$eventId] = SignedDocumentCodec::fromArray($document);
        }
        $obligations = [];
        $obligationRows = $root['obligations'] ?? [];
        if (!is_array($obligationRows) || ($obligationRows !== [] && !array_is_list($obligationRows))) {
            throw new InvalidContractException('Synchronization store obligations are invalid.');
        }
        foreach ($obligationRows as $row) {
            if (!is_array($row)) {
                throw new InvalidContractException('Synchronization store obligations are invalid.');
            }
            $obligation = $this->obligation($row);
            $key = $row['key'] ?? $obligation->eventId . ':' . $obligation->peerInstanceId;
            if (!is_string($key)) {
                throw new InvalidContractException('Synchronization store obligations are invalid.');
            }
            $obligations[$key] = $obligation;
        }
        $ownerRevisions = $root['owner_revisions'] ?? [];
        if (!is_array($ownerRevisions)) {
            throw new InvalidContractException('Synchronization store owner revisions are invalid.');
        }
        $revisions = [];
        foreach ($ownerRevisions as $recordId => $revision) {
            if (!is_string($recordId) || !is_int($revision)) {
                throw new InvalidContractException('Synchronization store owner revisions are invalid.');
            }
            $revisions[$recordId] = $revision;
        }
        $lastReconcile = $root['last_reconcile_at'] ?? 0;
        $nextCheck = $root['next_check_at'] ?? 0;
        if (!is_int($lastReconcile) || !is_int($nextCheck)) {
            throw new InvalidContractException('Synchronization store timestamps are invalid.');
        }

        $networkId = $root['network_id'] ?? '';
        $issuerKeyId = $root['issuer_key_id'] ?? '';
        if (!is_string($networkId) || !is_string($issuerKeyId)) {
            throw new InvalidContractException('Synchronization store identity epoch is invalid.');
        }

        return new SyncState($generation, $records, $events, $obligations, $revisions, $lastReconcile, $nextCheck, $networkId, $issuerKeyId);
    }

    private function assertEpoch(SyncState $state): void
    {
        if ($this->networkId !== '' && $state->networkId !== '' && $state->networkId !== $this->networkId) {
            throw new InvalidContractException('Synchronization store network does not match this identity epoch.');
        }
        if ($this->issuerKeyId !== '' && $state->issuerKeyId !== '' && $state->issuerKeyId !== $this->issuerKeyId) {
            throw new InvalidContractException('Synchronization store issuer does not match this identity epoch.');
        }
    }

    private function stamp(SyncState $previous, SyncState $next): SyncState
    {
        $network = $this->networkId !== '' ? $this->networkId : ($next->networkId !== '' ? $next->networkId : $previous->networkId);
        $issuer = $this->issuerKeyId !== '' ? $this->issuerKeyId : ($next->issuerKeyId !== '' ? $next->issuerKeyId : $previous->issuerKeyId);

        return new SyncState(
            $next->generation,
            $next->records,
            $next->events,
            $next->obligations,
            $next->ownerRevisions,
            $next->lastReconcileAt,
            $next->nextCheckAt,
            $network,
            $issuer,
        );
    }

    /**
     * @param array<mixed> $row
     */
    private function record(array $row): ReplicatedRecord
    {
        $recordId = $row['record_id'] ?? null;
        $kindValue = $row['kind'] ?? null;
        $ownerRevision = $row['owner_revision'] ?? null;
        $eventId = $row['event_id'] ?? null;
        $digest = $row['digest'] ?? null;
        $tombstone = $row['tombstone'] ?? null;
        $kind = is_string($kindValue) ? ChangeKind::tryFrom($kindValue) : null;
        if (
            !is_string($recordId)
            || $kind === null
            || !is_int($ownerRevision)
            || !is_string($eventId)
            || !is_string($digest)
            || !is_bool($tombstone)
        ) {
            throw new InvalidContractException('Synchronization store records are invalid.');
        }

        return new ReplicatedRecord($recordId, $kind, $ownerRevision, $eventId, $digest, $tombstone);
    }

    /**
     * @param array<mixed> $row
     */
    private function obligation(array $row): DeliveryObligation
    {
        $eventId = $row['event_id'] ?? null;
        $peer = $row['peer_instance_id'] ?? null;
        $generation = $row['generation'] ?? null;
        $statusValue = $row['status'] ?? null;
        $attempts = $row['attempts'] ?? null;
        $last = $row['last_attempt_at'] ?? null;
        $next = $row['next_retry_at'] ?? null;
        $ackDigest = $row['ack_digest'] ?? null;
        $ackOutcome = $row['ack_outcome'] ?? null;
        $status = is_string($statusValue) ? DeliveryStatus::tryFrom($statusValue) : null;
        if (
            !is_string($eventId)
            || !is_string($peer)
            || !is_int($generation)
            || $status === null
            || !is_int($attempts)
            || !is_int($last)
            || !is_int($next)
        ) {
            throw new InvalidContractException('Synchronization store obligations are invalid.');
        }
        if ($ackDigest !== null && !is_string($ackDigest)) {
            throw new InvalidContractException('Synchronization store obligations are invalid.');
        }
        if ($ackOutcome !== null && !is_string($ackOutcome)) {
            throw new InvalidContractException('Synchronization store obligations are invalid.');
        }

        return new DeliveryObligation($eventId, $peer, $generation, $status, $attempts, $last, $next, $ackDigest, $ackOutcome);
    }
}
