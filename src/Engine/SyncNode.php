<?php

declare(strict_types=1);

namespace Gemvc\Mesh\Sync\Engine;

use Gemvc\Mesh\Contracts\Exception\AuthenticationFailed;
use Gemvc\Mesh\Contracts\Exception\MembershipRejected;
use Gemvc\Mesh\Contracts\Exception\TransportException;
use Gemvc\Mesh\Contracts\Identity\InstanceId;
use Gemvc\Mesh\Contracts\Identity\KeyId;
use Gemvc\Mesh\Contracts\Identity\NetworkId;
use Gemvc\Mesh\Contracts\Identity\TrustAnchor;
use Gemvc\Mesh\Contracts\Registry\RegistryWriter;
use Gemvc\Mesh\Contracts\Security\SignedDocument;
use Gemvc\Mesh\Contracts\Synchronization\ChangeKind;
use Gemvc\Mesh\Contracts\Synchronization\RegistryChange;
use Gemvc\Mesh\Contracts\Synchronization\RegistrySynchronizer;
use Gemvc\Mesh\Contracts\Synchronization\SyncResult;
use Gemvc\Mesh\Contracts\Registry\RegistrySnapshot;
use Gemvc\Mesh\Identity\Clock\InstantClock;
use Gemvc\Mesh\Identity\Enrollment\MembershipDirectory;
use Gemvc\Mesh\Identity\Enrollment\NetworkRevocationSource;
use Gemvc\Mesh\Identity\Jws\Rs256Signer;
use Gemvc\Mesh\Sync\Peer\PeerDirectory;
use Gemvc\Mesh\Sync\Peer\SyncPeer;
use Gemvc\Mesh\Sync\Protocol\AckCodec;
use Gemvc\Mesh\Sync\Protocol\AckOutcome;
use Gemvc\Mesh\Sync\Protocol\CheckCodec;
use Gemvc\Mesh\Sync\Protocol\CheckStatus;
use Gemvc\Mesh\Sync\Protocol\Fingerprint;
use Gemvc\Mesh\Sync\Protocol\InventoryCodec;
use Gemvc\Mesh\Sync\Protocol\RetryPolicy;
use Gemvc\Mesh\Sync\Protocol\SyncEventCodec;
use Gemvc\Mesh\Sync\Store\DeliveryObligation;
use Gemvc\Mesh\Sync\Store\DeliveryStatus;
use Gemvc\Mesh\Sync\Store\SyncState;
use Gemvc\Mesh\Sync\Store\SyncStore;
use Gemvc\Mesh\Sync\Transport\SyncTransport;

final class SyncNode implements RegistrySynchronizer
{
    /** @var list<string> */
    private array $conflicts = [];

    public function __construct(
        private readonly InstanceId $self,
        private readonly KeyId $memberKeyId,
        private readonly Rs256Signer $signer,
        private readonly NetworkId $network,
        private readonly MembershipDirectory $directory,
        private readonly PeerDirectory $peers,
        private readonly SyncStore $store,
        private readonly InstantClock $clock,
        private readonly SyncTransport $transport,
        private readonly RetryPolicy $retry,
        private readonly EventApplier $applier,
        private readonly EventAuthenticator $authenticator,
    ) {
    }

    public static function create(
        InstanceId $self,
        KeyId $memberKeyId,
        Rs256Signer $signer,
        NetworkId $network,
        TrustAnchor $issuer,
        MembershipDirectory $directory,
        PeerDirectory $peers,
        SyncStore $store,
        InstantClock $clock,
        SyncTransport $transport,
        NetworkRevocationSource $revocations,
        ?RegistryWriter $registry = null,
        ?RetryPolicy $retry = null,
        ?RevocationSink $revocationSink = null,
    ): self {
        return new self(
            $self,
            $memberKeyId,
            $signer,
            $network,
            $directory,
            $peers,
            $store,
            $clock,
            $transport,
            $retry ?? new RetryPolicy(),
            new EventApplier($registry, $revocationSink),
            new EventAuthenticator($directory, $issuer, $network, $clock, $revocations),
        );
    }

    public function apply(RegistryChange $change): SyncResult
    {
        $event = $this->publish(
            $change->kind,
            $this->recordId($change),
            $change->revision->value,
            $change->document,
        );
        $decoded = SyncEventCodec::decode($event);
        $disposition = AckOutcome::Applied->toDisposition();
        if ($disposition === null) {
            throw new MembershipRejected('Synchronization apply did not produce a disposition.');
        }

        return new SyncResult($disposition, new \Gemvc\Mesh\Contracts\Identity\Revision($this->store->load()->generation), null);
    }

    public function applySnapshot(RegistrySnapshot $snapshot): SyncResult
    {
        foreach ($snapshot->definitions as $document) {
            $decoded = \Gemvc\Mesh\Registry\Canonical\CanonicalDefinition::decode($document->payloadJson);
            $this->publish(
                ChangeKind::UpsertDefinition,
                \Gemvc\Mesh\Sync\Protocol\RecordIds::definition($decoded['definition']->serviceId->value),
                $decoded['definition']->revision->value,
                $document,
            );
        }
        foreach ($snapshot->instances as $document) {
            $decoded = \Gemvc\Mesh\Registry\Canonical\CanonicalInstance::decode($document->payloadJson);
            $this->publish(
                ChangeKind::UpsertInstance,
                \Gemvc\Mesh\Sync\Protocol\RecordIds::instance($decoded['instance']->instanceId->value),
                $this->nextRevision(\Gemvc\Mesh\Sync\Protocol\RecordIds::instance($decoded['instance']->instanceId->value)),
                $document,
            );
        }
        foreach ($snapshot->revocations as $document) {
            $this->authenticator->verifyIssuer($document);
            $this->applier->remirror([
                'digest' => '',
                'event_id' => '',
                'kind' => ChangeKind::Revoke,
                'network_id' => $this->network->value,
                'owner_instance_id' => $this->self->value,
                'owner_revision' => 1,
                'record_id' => '',
                'registry_document' => $document,
            ]);
        }

        return new SyncResult(
            \Gemvc\Mesh\Contracts\Synchronization\SyncDisposition::Applied,
            new \Gemvc\Mesh\Contracts\Identity\Revision($this->store->load()->generation),
            null,
        );
    }

    public function publish(ChangeKind $kind, string $recordId, int $ownerRevision, SignedDocument $registryDocument): SignedDocument
    {
        if ($kind === ChangeKind::Revoke) {
            throw new MembershipRejected('Revocation events must be issuer-signed; workloads cannot publish them.');
        }
        $event = SyncEventCodec::encode(
            $this->signer,
            $this->memberKeyId,
            $kind,
            $this->network,
            $this->self,
            $ownerRevision,
            $recordId,
            $registryDocument,
        );
        $this->authenticator->authenticate($event, SyncEventCodec::decode($event));
        $now = $this->clock->now()->instant->getTimestamp();
        $this->store->transact(function (SyncState $state) use ($event, $now): SyncState {
            $decoded = SyncEventCodec::decode($event);
            $applied = $this->applier->apply($state, $event, $decoded);
            $state = $applied['state'];
            if ($applied['outcome'] !== AckOutcome::Applied) {
                return $state;
            }
            $obligations = $state->obligations;
            foreach ($this->peers->all() as $peer) {
                if ($peer->instanceId->value === $this->self->value) {
                    continue;
                }
                $key = $decoded['event_id'] . ':' . $peer->instanceId->value;
                $obligations[$key] = new DeliveryObligation(
                    $decoded['event_id'],
                    $peer->instanceId->value,
                    $state->generation,
                    DeliveryStatus::Pending,
                    0,
                    0,
                    $now,
                );
            }

            return new SyncState(
                $state->generation,
                $state->records,
                $state->events,
                $obligations,
                $state->ownerRevisions,
                $state->lastReconcileAt,
                $state->nextCheckAt,
                $state->networkId,
                $state->issuerKeyId,
            );
        });
        $this->remirrorDecoded(SyncEventCodec::decode($event));
        $this->deliverPending();

        return $event;
    }

    public function announce(SignedDocument $event): SignedDocument
    {
        $decoded = SyncEventCodec::decode($event);
        $this->authenticator->authenticate($event, $decoded);
        $now = $this->clock->now()->instant->getTimestamp();
        $this->store->transact(function (SyncState $state) use ($event, $decoded, $now): SyncState {
            $applied = $this->applier->apply($state, $event, $decoded);
            $state = $applied['state'];
            $obligations = $state->obligations;
            foreach ($this->peers->all() as $peer) {
                if ($peer->instanceId->value === $this->self->value) {
                    continue;
                }
                $key = $decoded['event_id'] . ':' . $peer->instanceId->value;
                $obligations[$key] = new DeliveryObligation(
                    $decoded['event_id'],
                    $peer->instanceId->value,
                    $state->generation,
                    DeliveryStatus::Pending,
                    0,
                    0,
                    $now,
                );
            }

            return new SyncState(
                $state->generation,
                $state->records,
                $state->events,
                $obligations,
                $state->ownerRevisions,
                $state->lastReconcileAt,
                $state->nextCheckAt,
                $state->networkId,
                $state->issuerKeyId,
            );
        });
        $this->remirrorDecoded($decoded);
        $this->deliverPending();

        return $event;
    }

    public function receiveEvent(SignedDocument $event): SignedDocument
    {
        $outcome = AckOutcome::Rejected;
        $eventId = hash('sha256', $event->payloadJson);
        $digest = $eventId;
        try {
            $decoded = SyncEventCodec::decode($event);
            $eventId = $decoded['event_id'];
            $digest = $decoded['digest'];
            $this->authenticator->authenticate($event, $decoded);
            $this->store->transact(function (SyncState $state) use ($event, $decoded, &$outcome): SyncState {
                $applied = $this->applier->apply($state, $event, $decoded);
                $outcome = $applied['outcome'];
                if ($outcome === AckOutcome::Conflict) {
                    $this->conflicts[] = $decoded['record_id'];
                }

                return $applied['state'];
            });
            if ($outcome === AckOutcome::Applied || $outcome === AckOutcome::AlreadyApplied) {
                try {
                    $this->applier->remirror($decoded);
                } catch (MembershipRejected) {
                    if ($outcome === AckOutcome::Applied) {
                        $outcome = AckOutcome::Rejected;
                    }
                }
            }
        } catch (AuthenticationFailed | MembershipRejected | \InvalidArgumentException) {
            $outcome = AckOutcome::Rejected;
        }
        $state = $this->store->load();

        return AckCodec::encode(
            $this->signer,
            $this->memberKeyId,
            $eventId,
            $digest,
            $this->self,
            $this->network,
            $state->generation,
            $outcome,
        );
    }

    public function receiveCheck(SignedDocument $request): SignedDocument
    {
        $decoded = CheckCodec::decodeRequest($request);
        if ($decoded['network_id'] !== $this->network->value) {
            throw new MembershipRejected('SYNC_CHECK is outside this network.');
        }
        $this->verifyIncoming($request, $decoded['sender_instance_id']);
        $local = Fingerprint::of($this->store->load());
        $status = hash_equals($local, $decoded['registry_hash']) ? CheckStatus::InSync : CheckStatus::OutOfSync;

        return CheckCodec::response(
            $this->signer,
            $this->memberKeyId,
            $status,
            $decoded['registry_hash'],
            $local,
            $this->store->load()->generation,
            $this->network,
            $this->self,
        );
    }

    public function receiveInventory(SignedDocument $request): SignedDocument
    {
        $this->verifyIncoming($request, $this->senderInstance($request));

        return InventoryCodec::encode($this->signer, $this->memberKeyId, $this->network, $this->self, $this->store->load());
    }

    public function receiveFetch(SignedDocument $request): SignedDocument
    {
        $this->verifyIncoming($request, $this->senderInstance($request));
        $ids = InventoryCodec::decodeFetchRequest($request);
        $state = $this->store->load();
        $events = [];
        foreach ($ids as $id) {
            if (isset($state->events[$id])) {
                $events[] = $state->events[$id];
            }
        }

        return InventoryCodec::fetchResponse($this->signer, $this->memberKeyId, $events);
    }

    public function tick(): void
    {
        $this->dropUnauthorizedObligations();
        $this->deliverPending();
        $now = $this->clock->now()->instant->getTimestamp();
        $state = $this->store->load();
        if ($state->nextCheckAt !== 0 && $now < $state->nextCheckAt) {
            return;
        }
        $this->reconcileReachablePeers();
        $jitter = random_int(0, (int) max(1, floor($this->retry->checkIntervalSeconds * 0.1)));
        $this->store->transact(function (SyncState $current) use ($now, $jitter): SyncState {
            return new SyncState(
                $current->generation,
                $current->records,
                $current->events,
                $current->obligations,
                $current->ownerRevisions,
                $now,
                $now + $this->retry->checkIntervalSeconds + $jitter,
                $current->networkId,
                $current->issuerKeyId,
            );
        });
    }

    public function startup(): void
    {
        $this->store->transact(function (SyncState $state): SyncState {
            return $state;
        });
        $this->remirrorReplica();
        $this->reconcileReachablePeers();
        $this->deliverPending();
    }

    public function diagnostics(bool $probePeers = false): SyncDiagnostics
    {
        $state = $this->store->load();
        $pending = 0;
        $failed = 0;
        $acked = 0;
        foreach ($state->obligations as $row) {
            if ($row->status === DeliveryStatus::Pending) {
                $pending++;
            }
            if ($row->status === DeliveryStatus::Rejected || $row->status === DeliveryStatus::Dropped) {
                $failed++;
            }
            if ($row->status === DeliveryStatus::Acknowledged) {
                $acked++;
            }
        }
        $known = 0;
        foreach ($this->peers->all() as $peer) {
            if ($peer->instanceId->value !== $this->self->value) {
                $known++;
            }
        }
        $total = $pending + $failed + $acked;
        $inSync = 0;
        if ($probePeers) {
            foreach ($this->peers->all() as $peer) {
                if ($peer->instanceId->value === $this->self->value) {
                    continue;
                }
                try {
                    $response = CheckCodec::decodeResponse($this->transport->check($peer, $this->checkRequest()));
                    if ($response['status'] === CheckStatus::InSync) {
                        $inSync++;
                    }
                } catch (TransportException | MembershipRejected | AuthenticationFailed) {
                }
            }
        }

        return new SyncDiagnostics(
            Fingerprint::of($state),
            $state->generation,
            $state->lastReconcileAt,
            $known,
            $inSync,
            $pending,
            $failed,
            array_values(array_unique($this->conflicts)),
            $inSync,
            $total === 0 ? 1.0 : $acked / $total,
        );
    }

    public function fingerprint(): string
    {
        return Fingerprint::of($this->store->load());
    }

    public function nextRevision(string $recordId): int
    {
        return ($this->store->load()->ownerRevisions[$recordId] ?? 0) + 1;
    }

    private function deliverPending(): void
    {
        $now = $this->clock->now()->instant->getTimestamp();
        $state = $this->store->load();
        $open = [];
        foreach ($state->obligations as $key => $row) {
            if ($row->isOpen() && $row->nextRetryAt <= $now) {
                $open[$key] = $row;
            }
        }
        $chunks = array_chunk($open, max(1, $this->retry->parallelism), true);
        foreach ($chunks as $chunk) {
            foreach ($chunk as $key => $row) {
                $event = $state->events[$row->eventId] ?? null;
                $peer = $this->peers->find(new InstanceId($row->peerInstanceId));
                if ($event === null || $peer === null) {
                    $this->closeObligation($key, DeliveryStatus::Dropped, null, 'dropped');
                    continue;
                }
                try {
                    $signedAck = $this->transport->deliver($peer, $event);
                    $membership = $this->directory->find($this->network, $peer->credentialId);
                    if ($membership === null) {
                        throw new AuthenticationFailed('Acknowledging peer membership is unknown.');
                    }
                    $this->authenticator->verifyMember($signedAck, $membership);
                    $ack = AckCodec::decode($signedAck);
                    $this->verifyAck($ack, $row->eventId, hash('sha256', $event->payloadJson), $peer);
                    $status = match ($ack['outcome']) {
                        AckOutcome::Applied, AckOutcome::AlreadyApplied => DeliveryStatus::Acknowledged,
                        AckOutcome::Rejected, AckOutcome::Conflict, AckOutcome::Stale => DeliveryStatus::Rejected,
                    };
                    $this->closeObligation($key, $status, $ack['digest'], $ack['outcome']->value);
                } catch (TransportException) {
                    $this->reschedule($key, $row, $now);
                } catch (AuthenticationFailed | MembershipRejected | \InvalidArgumentException) {
                    $this->reschedule($key, $row, $now);
                }
            }
        }
    }

    /**
     * @param array{digest: string, event_digest: string, event_id: string, generation: int, network_id: string, outcome: AckOutcome, receiver_instance_id: string} $ack
     */
    private function verifyAck(array $ack, string $eventId, string $eventDigest, SyncPeer $peer): void
    {
        if ($ack['event_id'] !== $eventId || $ack['event_digest'] !== $eventDigest) {
            throw new AuthenticationFailed('Acknowledgement is not bound to the delivered event.');
        }
        if ($ack['receiver_instance_id'] !== $peer->instanceId->value || $ack['network_id'] !== $this->network->value) {
            throw new AuthenticationFailed('Acknowledgement is not bound to the receiving node.');
        }
        $stored = $this->directory->find($this->network, $peer->credentialId);
        if ($stored === null) {
            throw new AuthenticationFailed('Acknowledging peer membership is unknown.');
        }
    }

    private function closeObligation(string $key, DeliveryStatus $status, ?string $digest, ?string $outcome): void
    {
        $this->store->transact(function (SyncState $state) use ($key, $status, $digest, $outcome): SyncState {
            $row = $state->obligations[$key] ?? null;
            if ($row === null) {
                return $state;
            }
            $obligations = $state->obligations;
            $obligations[$key] = new DeliveryObligation(
                $row->eventId,
                $row->peerInstanceId,
                $row->generation,
                $status,
                $row->attempts + 1,
                $this->clock->now()->instant->getTimestamp(),
                $row->nextRetryAt,
                $digest,
                $outcome,
            );

            return new SyncState($state->generation, $state->records, $state->events, $obligations, $state->ownerRevisions, $state->lastReconcileAt, $state->nextCheckAt, $state->networkId, $state->issuerKeyId);
        });
    }

    private function reschedule(string $key, DeliveryObligation $row, int $now): void
    {
        $delay = $this->retry->nextDelaySeconds($row->attempts);
        $this->store->transact(function (SyncState $state) use ($key, $row, $now, $delay): SyncState {
            $obligations = $state->obligations;
            $obligations[$key] = new DeliveryObligation(
                $row->eventId,
                $row->peerInstanceId,
                $row->generation,
                DeliveryStatus::Pending,
                $row->attempts + 1,
                $now,
                $now + $delay,
                null,
                null,
            );

            return new SyncState($state->generation, $state->records, $state->events, $obligations, $state->ownerRevisions, $state->lastReconcileAt, $state->nextCheckAt, $state->networkId, $state->issuerKeyId);
        });
    }

    private function dropUnauthorizedObligations(): void
    {
        $this->store->transact(function (SyncState $state): SyncState {
            $obligations = $state->obligations;
            foreach ($obligations as $key => $row) {
                if (!$row->isOpen()) {
                    continue;
                }
                $peer = $this->peers->find(new InstanceId($row->peerInstanceId));
                if ($peer === null) {
                    $obligations[$key] = new DeliveryObligation(
                        $row->eventId,
                        $row->peerInstanceId,
                        $row->generation,
                        DeliveryStatus::Dropped,
                        $row->attempts,
                        $this->clock->now()->instant->getTimestamp(),
                        $row->nextRetryAt,
                        null,
                        'peer-removed',
                    );
                }
            }

            return new SyncState($state->generation, $state->records, $state->events, $obligations, $state->ownerRevisions, $state->lastReconcileAt, $state->nextCheckAt, $state->networkId, $state->issuerKeyId);
        });
    }

    private function reconcileReachablePeers(): void
    {
        foreach ($this->peers->all() as $peer) {
            if ($peer->instanceId->value === $this->self->value) {
                continue;
            }
            try {
                $response = CheckCodec::decodeResponse($this->transport->check($peer, $this->checkRequest()));
                if ($response['status'] === CheckStatus::InSync) {
                    continue;
                }
                $this->reconcile($peer);
            } catch (TransportException | MembershipRejected | AuthenticationFailed) {
            }
        }
    }

    private function reconcile(SyncPeer $peer): void
    {
        $inventory = InventoryCodec::decode($this->transport->inventory($peer, $this->checkRequest()));
        $state = $this->store->load();
        $needed = [];
        $remote = [];
        foreach ($inventory as $row) {
            $remote[$row['record_id']] = $row;
            $current = $state->records[$row['record_id']] ?? null;
            if ($current === null || $row['owner_revision'] > $current->ownerRevision) {
                $needed[] = $row['event_id'];
            } elseif ($row['owner_revision'] === $current->ownerRevision && $row['digest'] !== $current->digest) {
                $this->conflicts[] = $row['record_id'];
            }
        }
        if ($needed !== []) {
            $fetched = InventoryCodec::decodeFetchResponse(
                $this->transport->fetch($peer, InventoryCodec::fetchRequest($this->signer, $this->memberKeyId, $this->self, $needed)),
            );
            foreach ($fetched as $event) {
                $this->receiveEvent($event);
            }
        }
        foreach ($state->records as $record) {
            $theirs = $remote[$record->recordId] ?? null;
            if ($theirs !== null && $theirs['owner_revision'] >= $record->ownerRevision) {
                continue;
            }
            $event = $state->events[$record->eventId] ?? null;
            if ($event === null) {
                continue;
            }
            try {
                $this->transport->deliver($peer, $event);
            } catch (TransportException) {
            }
        }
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
     */
    private function remirrorDecoded(array $decoded): void
    {
        $this->applier->remirror($decoded);
    }

    private function remirrorReplica(): void
    {
        foreach ($this->store->load()->events as $event) {
            try {
                $this->applier->remirror(SyncEventCodec::decode($event));
            } catch (MembershipRejected) {
            }
        }
    }

    private function checkRequest(): SignedDocument
    {
        $state = $this->store->load();

        return CheckCodec::request(
            $this->signer,
            $this->memberKeyId,
            $this->network,
            $this->self,
            $state->generation,
            Fingerprint::of($state),
            $this->clock->now(),
        );
    }

    private function verifyIncoming(SignedDocument $document, string $instanceId): void
    {
        $peer = $this->peers->find(new InstanceId($instanceId));
        if ($peer === null) {
            throw new AuthenticationFailed('Synchronization peer is not enrolled.');
        }
        $stored = $this->directory->find($this->network, $peer->credentialId);
        if ($stored === null) {
            throw new AuthenticationFailed('Synchronization peer membership is unknown.');
        }
        $this->authenticator->verifyMember($document, $stored);
    }

    private function senderInstance(SignedDocument $document): string
    {
        $root = \Gemvc\Mesh\Registry\Canonical\Json::object($document->payloadJson);
        $sender = $root['sender_instance_id'] ?? null;
        if (is_string($sender) && $sender !== '') {
            return $sender;
        }

        throw new AuthenticationFailed('Synchronization request does not name a sender.');
    }

    private function recordId(RegistryChange $change): string
    {
        $kind = $change->kind;
        $payload = $change->document->payloadJson;
        return match ($kind) {
            ChangeKind::UpsertDefinition => \Gemvc\Mesh\Sync\Protocol\RecordIds::definition(
                \Gemvc\Mesh\Registry\Canonical\CanonicalDefinition::decode($payload)['definition']->serviceId->value,
            ),
            ChangeKind::UpsertInstance => \Gemvc\Mesh\Sync\Protocol\RecordIds::instance(
                \Gemvc\Mesh\Registry\Canonical\CanonicalInstance::decode($payload)['instance']->instanceId->value,
            ),
            ChangeKind::RemoveInstance => \Gemvc\Mesh\Sync\Protocol\RecordIds::instance(
                \Gemvc\Mesh\Registry\Canonical\CanonicalRemoval::decode($payload)['instance']->value,
            ),
            ChangeKind::Revoke => \Gemvc\Mesh\Sync\Protocol\RecordIds::revocation(
                is_string(\Gemvc\Mesh\Registry\Canonical\Json::object($payload)['serial'] ?? null)
                    ? (string) \Gemvc\Mesh\Registry\Canonical\Json::object($payload)['serial']
                    : 'revocation',
            ),
        };
    }
}
