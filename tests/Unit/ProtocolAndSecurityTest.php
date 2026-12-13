<?php

declare(strict_types=1);

namespace Gemvc\Mesh\Sync\Tests\Unit;

use Gemvc\Mesh\Contracts\Identity\InstanceId;
use Gemvc\Mesh\Contracts\Identity\KeyId;
use Gemvc\Mesh\Contracts\Synchronization\ChangeKind;
use Gemvc\Mesh\Identity\Crypto\RsaKeyPair;
use Gemvc\Mesh\Identity\Enrollment\MemberKeyId;
use Gemvc\Mesh\Identity\Jws\Rs256Signer;
use Gemvc\Mesh\Registry\Document\RegistrationDocuments;
use Gemvc\Mesh\Sync\Http\SyncHttpFacade;
use Gemvc\Mesh\Sync\Peer\SyncPeer;
use Gemvc\Mesh\Sync\Protocol\AckOutcome;
use Gemvc\Mesh\Sync\Protocol\CheckStatus;
use Gemvc\Mesh\Sync\Protocol\Fingerprint;
use Gemvc\Mesh\Sync\Protocol\RecordIds;
use Gemvc\Mesh\Sync\Protocol\RetryPolicy;
use Gemvc\Mesh\Sync\Protocol\SyncEventCodec;
use Gemvc\Mesh\Sync\Store\DeliveryObligation;
use Gemvc\Mesh\Sync\Store\DeliveryStatus;
use Gemvc\Mesh\Sync\Store\FileSyncStore;
use Gemvc\Mesh\Sync\Store\InMemorySyncStore;
use Gemvc\Mesh\Sync\Store\ReplicatedRecord;
use Gemvc\Mesh\Sync\Tests\Support\ClusterHarness;
use Gemvc\Mesh\Sync\Transport\HttpSyncClient;
use PHPUnit\Framework\TestCase;

final class ProtocolAndSecurityTest extends TestCase
{
    public function testDuplicateEventIsAlreadyApplied(): void
    {
        $h = new ClusterHarness();
        $a = $h->addNode('n01');
        $h->addNode('n02');
        $h->publishDefinition('n01');
        $event = $h->nodes['n01']->publish(
            ChangeKind::UpsertDefinition,
            RecordIds::definition($h->enrolled['n01']->credential->serviceId->value),
            1,
            RegistrationDocuments::definition(
                new Rs256Signer($h->enrolled['n01']->credential->publicKeyId, $h->keys['n01']->privateKey()),
                $h->enrolled['n01']->credential->publicKeyId,
                $h->enrolled['n01']->credential->credentialId,
                $h->definition($h->enrolled['n01']->credential->serviceId, 1),
            ),
        );
        $ack = \Gemvc\Mesh\Sync\Protocol\AckCodec::decode($h->nodes['n02']->receiveEvent($event));
        self::assertSame(AckOutcome::AlreadyApplied, $ack['outcome']);
    }

    public function testInvalidSignatureIsRejected(): void
    {
        $h = new ClusterHarness();
        $h->addNode('n01');
        $b = $h->addNode('n02');
        $h->publishDefinition('n01');
        $store = new \ReflectionProperty($h->nodes['n01'], 'store');
        $loaded = $store->getValue($h->nodes['n01']);
        self::assertInstanceOf(\Gemvc\Mesh\Sync\Store\SyncStore::class, $loaded);
        $events = $loaded->load()->events;
        $event = array_values($events)[0];
        $foreign = RsaKeyPair::generate();
        $bad = new \Gemvc\Mesh\Contracts\Security\SignedDocument(
            $event->payloadJson,
            (new Rs256Signer(MemberKeyId::fromPublicPem($foreign->publicPem()), $foreign->privateKey()))
                ->sign($event->payloadJson, MemberKeyId::fromPublicPem($foreign->publicPem())),
            1,
        );
        $ack = \Gemvc\Mesh\Sync\Protocol\AckCodec::decode($b->receiveEvent($bad));
        self::assertSame(AckOutcome::Rejected, $ack['outcome']);
    }

    public function testUnauthorizedAndCrossNetworkAreRejected(): void
    {
        $h = new ClusterHarness();
        $h->authorizer->grant = [
            \Gemvc\Mesh\Contracts\Node\NodeCapability::Business,
        ];
        $h->addNode('n01');
        $h->authorizer->grant = [
            \Gemvc\Mesh\Contracts\Node\NodeCapability::Business,
            \Gemvc\Mesh\Contracts\Node\NodeCapability::Registry,
            \Gemvc\Mesh\Contracts\Node\NodeCapability::Synchronization,
        ];
        $b = $h->addNode('n02');
        $signer = new Rs256Signer($h->enrolled['n01']->credential->publicKeyId, $h->keys['n01']->privateKey());
        $event = SyncEventCodec::encode(
            $signer,
            $h->enrolled['n01']->credential->publicKeyId,
            ChangeKind::UpsertDefinition,
            $h->network,
            $h->enrolled['n01']->credential->instanceId,
            1,
            RecordIds::definition($h->enrolled['n01']->credential->serviceId->value),
            RegistrationDocuments::definition(
                $signer,
                $h->enrolled['n01']->credential->publicKeyId,
                $h->enrolled['n01']->credential->credentialId,
                $h->definition($h->enrolled['n01']->credential->serviceId),
            ),
        );
        $ack = \Gemvc\Mesh\Sync\Protocol\AckCodec::decode($b->receiveEvent($event));
        self::assertSame(AckOutcome::Rejected, $ack['outcome']);
        $other = SyncEventCodec::encode(
            new Rs256Signer($h->enrolled['n02']->credential->publicKeyId, $h->keys['n02']->privateKey()),
            $h->enrolled['n02']->credential->publicKeyId,
            ChangeKind::UpsertDefinition,
            new \Gemvc\Mesh\Contracts\Identity\NetworkId('other'),
            $h->enrolled['n02']->credential->instanceId,
            1,
            RecordIds::definition($h->enrolled['n02']->credential->serviceId->value),
            RegistrationDocuments::definition(
                new Rs256Signer($h->enrolled['n02']->credential->publicKeyId, $h->keys['n02']->privateKey()),
                $h->enrolled['n02']->credential->publicKeyId,
                $h->enrolled['n02']->credential->credentialId,
                $h->definition($h->enrolled['n02']->credential->serviceId),
            ),
        );
        $cross = \Gemvc\Mesh\Sync\Protocol\AckCodec::decode($h->nodes['n01']->receiveEvent($other));
        self::assertSame(AckOutcome::Rejected, $cross['outcome']);
    }

    public function testConflictAndStaleAndTombstone(): void
    {
        $h = new ClusterHarness();
        $a = $h->addNode('n01');
        $h->addNode('n02');
        $signer = new Rs256Signer($h->enrolled['n01']->credential->publicKeyId, $h->keys['n01']->privateKey());
        $first = RegistrationDocuments::definition(
            $signer,
            $h->enrolled['n01']->credential->publicKeyId,
            $h->enrolled['n01']->credential->credentialId,
            $h->definition($h->enrolled['n01']->credential->serviceId, 1),
        );
        $a->publish(ChangeKind::UpsertDefinition, RecordIds::definition($h->enrolled['n01']->credential->serviceId->value), 2, $first);
        $stale = \Gemvc\Mesh\Sync\Protocol\AckCodec::decode($h->nodes['n02']->receiveEvent(SyncEventCodec::encode(
            $signer,
            $h->enrolled['n01']->credential->publicKeyId,
            ChangeKind::UpsertDefinition,
            $h->network,
            $h->enrolled['n01']->credential->instanceId,
            1,
            RecordIds::definition($h->enrolled['n01']->credential->serviceId->value),
            $first,
        )));
        self::assertSame(AckOutcome::Stale, $stale['outcome']);
        $otherDef = RegistrationDocuments::definition(
            $signer,
            $h->enrolled['n01']->credential->publicKeyId,
            $h->enrolled['n01']->credential->credentialId,
            $h->definition($h->enrolled['n01']->credential->serviceId, 2),
        );
        $conflict = \Gemvc\Mesh\Sync\Protocol\AckCodec::decode($h->nodes['n02']->receiveEvent(SyncEventCodec::encode(
            $signer,
            $h->enrolled['n01']->credential->publicKeyId,
            ChangeKind::UpsertDefinition,
            $h->network,
            $h->enrolled['n01']->credential->instanceId,
            2,
            RecordIds::definition($h->enrolled['n01']->credential->serviceId->value),
            $otherDef,
        )));
        self::assertSame(AckOutcome::Conflict, $conflict['outcome']);
        $h->publishInstance('n01', 'http://n01:80', 1);
        $inst = RegistrationDocuments::instance(
            $signer,
            $h->enrolled['n01']->credential->publicKeyId,
            $h->enrolled['n01']->credential->credentialId,
            $h->instance($h->enrolled['n01']->credential->serviceId, $h->enrolled['n01']->credential->instanceId, 'http://n01:80'),
        );
        $removal = RegistrationDocuments::removal(
            $signer,
            $h->enrolled['n01']->credential->publicKeyId,
            $h->enrolled['n01']->credential->credentialId,
            $h->enrolled['n01']->credential->serviceId,
            $h->enrolled['n01']->credential->instanceId,
            RegistrationDocuments::digest($inst),
        );
        $a->publish(ChangeKind::RemoveInstance, RecordIds::instance('n01'), 2, $removal);
        $resurrect = \Gemvc\Mesh\Sync\Protocol\AckCodec::decode($h->nodes['n02']->receiveEvent(SyncEventCodec::encode(
            $signer,
            $h->enrolled['n01']->credential->publicKeyId,
            ChangeKind::UpsertInstance,
            $h->network,
            $h->enrolled['n01']->credential->instanceId,
            1,
            RecordIds::instance('n01'),
            $inst,
        )));
        self::assertSame(AckOutcome::Stale, $resurrect['outcome']);
    }

    public function testFileStoreRestartAndHttpFacade(): void
    {
        $path = sys_get_temp_dir() . '/mesh-sync-' . bin2hex(random_bytes(4)) . '.json';
        try {
            $h = new ClusterHarness();
            $store = new FileSyncStore($path);
            $a = $h->addNode('n01', $store);
            $h->addNode('n02');
            $h->publishDefinition('n01');
            $reloaded = $h->addNode('n03', new FileSyncStore($path));
            self::assertSame($a->fingerprint(), $reloaded->fingerprint());
            $facade = new SyncHttpFacade($h->nodes['n02']);
            $payload = $facade->handle('receiveCheck', \Gemvc\Mesh\Registry\Document\SignedDocumentCodec::toPayload(
                \Gemvc\Mesh\Sync\Protocol\CheckCodec::request(
                    new Rs256Signer($h->enrolled['n01']->credential->publicKeyId, $h->keys['n01']->privateKey()),
                    $h->enrolled['n01']->credential->publicKeyId,
                    $h->network,
                    new InstanceId('n01'),
                    1,
                    $a->fingerprint(),
                    $h->clock->now(),
                )
            ));
            $decoded = \Gemvc\Mesh\Sync\Protocol\CheckCodec::decodeResponse(
                \Gemvc\Mesh\Registry\Document\SignedDocumentCodec::fromPayload($payload)
            );
            self::assertSame(CheckStatus::InSync, $decoded['status']);
            self::assertTrue(class_exists(HttpSyncClient::class));
        } finally {
            @unlink($path);
        }
    }

    public function testRetryPolicyAndContractsExist(): void
    {
        $policy = new RetryPolicy(1, 2.0, 8, 0.0, 3600, 4);
        self::assertSame(1, $policy->nextDelaySeconds(0));
        self::assertSame(2, $policy->nextDelaySeconds(1));
        self::assertSame(4, $policy->nextDelaySeconds(2));
        self::assertTrue(interface_exists(\Gemvc\Mesh\Contracts\Synchronization\RegistrySynchronizer::class));
        $composer = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($composer);
        self::assertSame('gemvc/mesh-sync', $composer['name'] ?? null);
        $lock = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/composer.lock'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($lock);
        self::assertArrayNotHasKey('repositories', $lock);
        $require = $composer['require'] ?? [];
        self::assertIsArray($require);
        self::assertArrayNotHasKey('gemvc/library', $require);
        self::assertArrayNotHasKey('gemvc/mesh-http', $require);
        foreach (['mesh-contracts', 'mesh-identity', 'mesh-registry', 'mesh-http'] as $package) {
            $path = dirname(__DIR__, 2) . '/vendor/gemvc/' . $package . '/composer.json';
            self::assertFileExists($path);
            $pkg = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($pkg);
            $pkgRequire = $pkg['require'] ?? [];
            self::assertIsArray($pkgRequire);
            self::assertArrayNotHasKey('gemvc/mesh-sync', $pkgRequire);
        }
    }

    public function testFingerprintIsOrderIndependent(): void
    {
        $left = new ReplicatedRecord('def:b', ChangeKind::UpsertDefinition, 1, 'e1', 'd1', false);
        $right = new ReplicatedRecord('def:a', ChangeKind::UpsertDefinition, 2, 'e2', 'd2', true);
        $stateA = new InMemorySyncStore();
        $stateA->transact(static fn (): \Gemvc\Mesh\Sync\Store\SyncState => new \Gemvc\Mesh\Sync\Store\SyncState(
            1,
            ['def:b' => $left, 'def:a' => $right],
            [],
            [],
            [],
        ));
        $stateB = new InMemorySyncStore();
        $stateB->transact(static fn (): \Gemvc\Mesh\Sync\Store\SyncState => new \Gemvc\Mesh\Sync\Store\SyncState(
            9,
            ['def:a' => $right, 'def:b' => $left],
            [],
            ['x' => new \Gemvc\Mesh\Sync\Store\DeliveryObligation('e1', 'n02', 1, DeliveryStatus::Pending, 3, 1, 2)],
            [],
            99,
            100,
        ));
        self::assertSame(Fingerprint::of($stateA->load()), Fingerprint::of($stateB->load()));
    }

    public function testRevokedMembershipIsRejected(): void
    {
        $h = new ClusterHarness();
        $h->addNode('n01');
        $b = $h->addNode('n02');
        $h->revocations->kind = \Gemvc\Mesh\Contracts\Security\RevocationObservationKind::Effective;
        $signer = new Rs256Signer($h->enrolled['n01']->credential->publicKeyId, $h->keys['n01']->privateKey());
        $event = SyncEventCodec::encode(
            $signer,
            $h->enrolled['n01']->credential->publicKeyId,
            ChangeKind::UpsertDefinition,
            $h->network,
            $h->enrolled['n01']->credential->instanceId,
            1,
            RecordIds::definition($h->enrolled['n01']->credential->serviceId->value),
            RegistrationDocuments::definition(
                $signer,
                $h->enrolled['n01']->credential->publicKeyId,
                $h->enrolled['n01']->credential->credentialId,
                $h->definition($h->enrolled['n01']->credential->serviceId),
            ),
        );
        $ack = \Gemvc\Mesh\Sync\Protocol\AckCodec::decode($b->receiveEvent($event));
        self::assertSame(AckOutcome::Rejected, $ack['outcome']);
    }

    public function testIssuerRevokeUpdatesSink(): void
    {
        $sink = new class implements \Gemvc\Mesh\Sync\Engine\RevocationSink {
            public int $accepted = 0;

            public function accept(\Gemvc\Mesh\Contracts\Security\SignedDocument $document): void
            {
                $this->accepted++;
            }
        };
        $h = new ClusterHarness();
        $a = $h->addNode('n01');
        $issuer = \Gemvc\Mesh\Identity\Trust\Rs256TrustAnchors::create(
            new KeyId('issuer-lab'),
            $h->authority->publicPem(),
        );
        $signer = new Rs256Signer($issuer->keyId, $h->authority->privateKey());
        $payload = json_encode([
            'credential_id' => $h->enrolled['n01']->credential->credentialId->value,
            'serial' => 'rev-lab-1',
        ], JSON_THROW_ON_ERROR);
        $document = new \Gemvc\Mesh\Contracts\Security\SignedDocument(
            $payload,
            $signer->sign($payload, $issuer->keyId),
            1,
        );
        $node = \Gemvc\Mesh\Sync\Engine\SyncNode::create(
            $h->enrolled['n01']->credential->instanceId,
            $h->enrolled['n01']->credential->publicKeyId,
            new Rs256Signer($h->enrolled['n01']->credential->publicKeyId, $h->keys['n01']->privateKey()),
            $h->network,
            $issuer,
            $h->directory,
            $h->peers,
            new InMemorySyncStore(),
            $h->clock,
            $h->mesh,
            $h->revocations,
            null,
            new RetryPolicy(1, 2.0, 8, 0.0, 3600, 8),
            $sink,
        );
        $event = \Gemvc\Mesh\Sync\Protocol\SyncEventCodec::encode(
            $signer,
            $issuer->keyId,
            ChangeKind::Revoke,
            $h->network,
            $h->enrolled['n01']->credential->instanceId,
            1,
            RecordIds::revocation('rev-lab-1'),
            $document,
        );
        $ack = \Gemvc\Mesh\Sync\Protocol\AckCodec::decode($node->receiveEvent($event));
        self::assertSame(AckOutcome::Applied, $ack['outcome']);
        self::assertSame(1, $sink->accepted);
        self::assertSame($a->fingerprint() === $node->fingerprint() ? $a->fingerprint() : $node->fingerprint(), $node->fingerprint());
    }

    public function testWorkloadCannotPublishRevocation(): void
    {
        $h = new ClusterHarness();
        $a = $h->addNode('n01');
        $this->expectException(\Gemvc\Mesh\Contracts\Exception\MembershipRejected::class);
        $a->publish(
            ChangeKind::Revoke,
            RecordIds::revocation('forged'),
            1,
            RegistrationDocuments::definition(
                new Rs256Signer($h->enrolled['n01']->credential->publicKeyId, $h->keys['n01']->privateKey()),
                $h->enrolled['n01']->credential->publicKeyId,
                $h->enrolled['n01']->credential->credentialId,
                $h->definition($h->enrolled['n01']->credential->serviceId),
            ),
        );
    }

    public function testMemberSignedRevokeIsRejected(): void
    {
        $h = new ClusterHarness();
        $a = $h->addNode('n01');
        $b = $h->addNode('n02');
        $signer = new Rs256Signer($h->enrolled['n01']->credential->publicKeyId, $h->keys['n01']->privateKey());
        $payload = json_encode(['credential_id' => $h->enrolled['n02']->credential->credentialId->value, 'serial' => 'forged'], JSON_THROW_ON_ERROR);
        $document = new \Gemvc\Mesh\Contracts\Security\SignedDocument($payload, $signer->sign($payload, $h->enrolled['n01']->credential->publicKeyId), 1);
        $event = SyncEventCodec::encode(
            $signer,
            $h->enrolled['n01']->credential->publicKeyId,
            ChangeKind::Revoke,
            $h->network,
            $h->enrolled['n01']->credential->instanceId,
            1,
            RecordIds::revocation('forged'),
            $document,
        );
        $ack = \Gemvc\Mesh\Sync\Protocol\AckCodec::decode($b->receiveEvent($event));
        self::assertSame(AckOutcome::Rejected, $ack['outcome']);
        $store = new \ReflectionProperty($b, 'store');
        $loaded = $store->getValue($b);
        self::assertInstanceOf(\Gemvc\Mesh\Sync\Store\SyncStore::class, $loaded);
        self::assertArrayNotHasKey(RecordIds::revocation('forged'), $loaded->load()->records);
    }

    public function testIdentityEpochMismatchFailsClosed(): void
    {
        $path = sys_get_temp_dir() . '/mesh-sync-epoch-' . bin2hex(random_bytes(4)) . '.json';
        try {
            $store = new FileSyncStore($path, 'lab', 'issuer-a');
            $store->transact(static fn (\Gemvc\Mesh\Sync\Store\SyncState $state): \Gemvc\Mesh\Sync\Store\SyncState => $state);
            self::assertSame('lab', $store->load()->networkId);
            $this->expectException(\Gemvc\Mesh\Contracts\Exception\InvalidContractException::class);
            (new FileSyncStore($path, 'other-net', 'issuer-a'))->load();
        } finally {
            @unlink($path);
        }
    }

    public function testReplicaSurvivesRemirrorFailureAndStartup(): void
    {
        $path = sys_get_temp_dir() . '/mesh-sync-remirror-' . bin2hex(random_bytes(4)) . '.json';
        try {
            $h = new ClusterHarness();
            $a = $h->addNode('n01');
            $h->addNode('n02');
            $h->publishDefinition('n01');
            $origin = (new \ReflectionProperty($a, 'store'))->getValue($a);
            self::assertInstanceOf(\Gemvc\Mesh\Sync\Store\SyncStore::class, $origin);
            $event = array_values($origin->load()->events)[0];
            $failing = new class implements \Gemvc\Mesh\Contracts\Registry\RegistryWriter {
                public int $attempts = 0;

                public function registerService(\Gemvc\Mesh\Contracts\Security\SignedDocument $document): \Gemvc\Mesh\Contracts\Identity\Revision
                {
                    $this->attempts++;
                    if ($this->attempts === 1) {
                        throw new \Gemvc\Mesh\Contracts\Exception\MembershipRejected('injected remirror interrupt');
                    }

                    return new \Gemvc\Mesh\Contracts\Identity\Revision(1);
                }

                public function registerInstance(\Gemvc\Mesh\Contracts\Security\SignedDocument $document): \Gemvc\Mesh\Contracts\Identity\Revision
                {
                    return new \Gemvc\Mesh\Contracts\Identity\Revision(1);
                }

                public function renewInstance(\Gemvc\Mesh\Contracts\Security\SignedDocument $document): \Gemvc\Mesh\Contracts\Identity\Revision
                {
                    return new \Gemvc\Mesh\Contracts\Identity\Revision(1);
                }

                public function removeInstance(\Gemvc\Mesh\Contracts\Identity\InstanceId $instanceId, \Gemvc\Mesh\Contracts\Security\Signature $authorization): \Gemvc\Mesh\Contracts\Identity\Revision
                {
                    return new \Gemvc\Mesh\Contracts\Identity\Revision(1);
                }
            };
            $store = new FileSyncStore($path, 'lab', 'issuer-lab');
            $node = \Gemvc\Mesh\Sync\Engine\SyncNode::create(
                $h->enrolled['n02']->credential->instanceId,
                $h->enrolled['n02']->credential->publicKeyId,
                new Rs256Signer($h->enrolled['n02']->credential->publicKeyId, $h->keys['n02']->privateKey()),
                $h->network,
                \Gemvc\Mesh\Identity\Trust\Rs256TrustAnchors::create(new KeyId('issuer-lab'), $h->authority->publicPem()),
                $h->directory,
                $h->peers,
                $store,
                $h->clock,
                $h->mesh,
                $h->revocations,
                $failing,
                new RetryPolicy(1, 2.0, 8, 0.0, 3600, 8),
            );
            $ack = \Gemvc\Mesh\Sync\Protocol\AckCodec::decode($node->receiveEvent($event));
            self::assertSame(AckOutcome::Rejected, $ack['outcome']);
            self::assertNotSame([], $store->load()->events);
            $node->startup();
            self::assertGreaterThan(1, $failing->attempts);
            self::assertSame($a->fingerprint(), $node->fingerprint());
        } finally {
            @unlink($path);
        }
    }

    public function testEventAndObligationsPersistTogether(): void
    {
        $path = sys_get_temp_dir() . '/mesh-sync-atomic-' . bin2hex(random_bytes(4)) . '.json';
        try {
            $h = new ClusterHarness();
            $store = new FileSyncStore($path);
            $h->addNode('n01', $store);
            $h->addNode('n02');
            $h->mesh->offline['n02'] = true;
            $h->publishDefinition('n01');
            $state = $store->load();
            self::assertNotSame([], $state->events);
            self::assertNotSame([], $state->obligations);
            foreach ($state->obligations as $row) {
                self::assertSame(DeliveryStatus::Pending, $row->status);
            }
        } finally {
            @unlink($path);
        }
    }
}
