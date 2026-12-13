<?php

declare(strict_types=1);

namespace Gemvc\Mesh\Sync\Engine;

use Gemvc\Mesh\Contracts\Exception\MembershipRejected;
use Gemvc\Mesh\Contracts\Identity\InstanceId;
use Gemvc\Mesh\Contracts\Registry\RegistryWriter;
use Gemvc\Mesh\Contracts\Security\SignedDocument;
use Gemvc\Mesh\Contracts\Synchronization\ChangeKind;
use Gemvc\Mesh\Sync\Protocol\AckOutcome;
use Gemvc\Mesh\Sync\Protocol\RecordIds;
use Gemvc\Mesh\Sync\Protocol\SyncEventCodec;
use Gemvc\Mesh\Sync\Store\ReplicatedRecord;
use Gemvc\Mesh\Sync\Store\SyncState;

final class EventApplier
{
    public function __construct(
        private readonly ?RegistryWriter $registry = null,
        private readonly ?RevocationSink $revocations = null,
    ) {
    }

    /**
     * @param array{
     *   digest: string,
     *   event_id: string,
     *   kind: ChangeKind,
     *   network_id: string,
     *   owner_instance_id: string,
     *   owner_revision: int,
     *   record_id: string,
     *   registry_document: SignedDocument
     * } $decoded
     * @return array{outcome: AckOutcome, state: SyncState}
     */
    public function apply(SyncState $state, SignedDocument $event, array $decoded): array
    {
        $existingEvent = $state->events[$decoded['event_id']] ?? null;
        if ($existingEvent !== null) {
            if ($existingEvent->payloadJson !== $event->payloadJson) {
                return ['outcome' => AckOutcome::Conflict, 'state' => $state];
            }
            $current = $state->records[$decoded['record_id']] ?? null;
            if ($current !== null && $decoded['owner_revision'] < $current->ownerRevision) {
                return ['outcome' => AckOutcome::Stale, 'state' => $state];
            }

            return ['outcome' => AckOutcome::AlreadyApplied, 'state' => $state];
        }
        $current = $state->records[$decoded['record_id']] ?? null;
        if ($current !== null) {
            if ($current->digest === $decoded['digest'] && $current->ownerRevision === $decoded['owner_revision']) {
                return ['outcome' => AckOutcome::AlreadyApplied, 'state' => $state];
            }
            if ($decoded['owner_revision'] < $current->ownerRevision) {
                return ['outcome' => AckOutcome::Stale, 'state' => $state];
            }
            if ($decoded['owner_revision'] === $current->ownerRevision && $current->digest !== $decoded['digest']) {
                return ['outcome' => AckOutcome::Conflict, 'state' => $state];
            }
        }
        $records = $state->records;
        $tombstone = $decoded['kind'] === ChangeKind::RemoveInstance;
        $records[$decoded['record_id']] = new ReplicatedRecord(
            $decoded['record_id'],
            $decoded['kind'],
            $decoded['owner_revision'],
            $decoded['event_id'],
            $decoded['digest'],
            $tombstone,
        );
        $events = $state->events;
        $events[$decoded['event_id']] = $event;
        $ownerRevisions = $state->ownerRevisions;
        $ownerRevisions[$decoded['record_id']] = max($ownerRevisions[$decoded['record_id']] ?? 0, $decoded['owner_revision']);

        return [
            'outcome' => AckOutcome::Applied,
            'state' => new SyncState(
                $state->generation + 1,
                $records,
                $events,
                $state->obligations,
                $ownerRevisions,
                $state->lastReconcileAt,
                $state->nextCheckAt,
                $state->networkId,
                $state->issuerKeyId,
            ),
        ];
    }

    /**
     * Mirrors a committed replica event into LocalRegistry and the revocation sink.
     * SyncStore persistence is independent; this method is also used after restart.
     *
     * @param array{
     *   digest: string,
     *   event_id: string,
     *   kind: ChangeKind,
     *   network_id: string,
     *   owner_instance_id: string,
     *   owner_revision: int,
     *   record_id: string,
     *   registry_document: SignedDocument
     * } $decoded
     */
    public function remirror(array $decoded): void
    {
        if ($decoded['kind'] === ChangeKind::Revoke) {
            $this->revoke($decoded['registry_document']);

            return;
        }
        if ($this->registry === null) {
            return;
        }
        try {
            if ($decoded['kind'] === ChangeKind::UpsertDefinition) {
                $this->registry->registerService($decoded['registry_document']);
            } elseif ($decoded['kind'] === ChangeKind::UpsertInstance) {
                $this->upsertInstance($decoded['registry_document']);
            } elseif ($decoded['kind'] === ChangeKind::RemoveInstance) {
                $this->removeInstance($decoded['record_id'], $decoded['registry_document']);
            }
        } catch (MembershipRejected $exception) {
            if ($decoded['kind'] === ChangeKind::RemoveInstance) {
                return;
            }
            if (str_contains($exception->getMessage(), 'already accepted')) {
                return;
            }
            throw $exception;
        }
    }

    private function revoke(SignedDocument $document): void
    {
        $this->revocations?->accept($document);
    }

    private function upsertInstance(SignedDocument $document): void
    {
        if ($this->registry === null) {
            return;
        }
        try {
            $this->registry->registerInstance($document);
        } catch (MembershipRejected) {
            $this->registry->renewInstance($document);
        }
    }

    private function removeInstance(string $recordId, SignedDocument $document): void
    {
        $instanceId = RecordIds::instanceId($recordId);
        if ($instanceId === null || $this->registry === null) {
            return;
        }
        $this->registry->removeInstance(new InstanceId($instanceId), $document->signature);
    }
}
