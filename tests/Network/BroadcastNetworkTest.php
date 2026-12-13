<?php

declare(strict_types=1);

namespace Gemvc\Mesh\Sync\Tests\Network;

use Gemvc\Mesh\Contracts\Synchronization\ChangeKind;
use Gemvc\Mesh\Sync\Protocol\AckCodec;
use Gemvc\Mesh\Sync\Protocol\AckOutcome;
use Gemvc\Mesh\Sync\Protocol\CheckCodec;
use Gemvc\Mesh\Sync\Protocol\CheckStatus;
use Gemvc\Mesh\Sync\Protocol\Fingerprint;
use Gemvc\Mesh\Sync\Protocol\RecordIds;
use Gemvc\Mesh\Sync\Protocol\RetryPolicy;
use Gemvc\Mesh\Sync\Store\DeliveryStatus;
use Gemvc\Mesh\Sync\Store\FileSyncStore;
use Gemvc\Mesh\Sync\Tests\Support\ClusterHarness;
use PHPUnit\Framework\TestCase;

final class BroadcastNetworkTest extends TestCase
{
    public function testTwoNodeImmediateBroadcastAndMatchingFingerprints(): void
    {
        $h = new ClusterHarness();
        $a = $h->addNode('n01');
        $b = $h->addNode('n02');
        $before = $h->mesh->deliveries;
        $h->publishDefinition('n01');
        self::assertSame(1, $h->mesh->deliveries - $before);
        self::assertSame($a->fingerprint(), $b->fingerprint());
        $check = CheckCodec::decodeResponse($b->receiveCheck(CheckCodec::request(
            new \Gemvc\Mesh\Identity\Jws\Rs256Signer($h->enrolled['n01']->credential->publicKeyId, $h->keys['n01']->privateKey()),
            $h->enrolled['n01']->credential->publicKeyId,
            $h->network,
            $h->enrolled['n01']->credential->instanceId,
            1,
            $a->fingerprint(),
            $h->clock->now(),
        )));
        self::assertSame(CheckStatus::InSync, $check['status']);
    }

    public function testTenAndHundredNodeBroadcastCounts(): void
    {
        $this->assertFanout(10);
        $this->assertFanout(100);
    }

    public function testLostAckRetryAndOfflineRecovery(): void
    {
        $h = new ClusterHarness();
        $a = $h->addNode('n01', null, null, new RetryPolicy(1, 2.0, 8, 0.0, 3600, 8));
        $h->addNode('n02');
        $h->mesh->loseAck['n02'] = true;
        $h->publishDefinition('n01');
        $store = new \ReflectionProperty($a, 'store');
        $loaded = $store->getValue($a);
        self::assertInstanceOf(\Gemvc\Mesh\Sync\Store\SyncStore::class, $loaded);
        $open = 0;
        foreach ($loaded->load()->obligations as $row) {
            if ($row->status === DeliveryStatus::Pending) {
                $open++;
            }
        }
        self::assertSame(1, $open);
        unset($h->mesh->loseAck['n02']);
        $h->clock->advance(2);
        $a->tick();
        $acked = 0;
        foreach ($loaded->load()->obligations as $row) {
            if ($row->status === DeliveryStatus::Acknowledged) {
                $acked++;
            }
        }
        self::assertSame(1, $acked);
        $h->mesh->offline['n02'] = true;
        $h->publishInstance('n01', 'http://n01:80', 1);
        unset($h->mesh->offline['n02']);
        $h->clock->advance(2);
        $a->tick();
        self::assertSame($a->fingerprint(), $h->nodes['n02']->fingerprint());
    }

    public function testPartitionReconciliationAndHourlyCheck(): void
    {
        $h = new ClusterHarness();
        $a = $h->addNode('n01', null, null, new RetryPolicy(1, 2.0, 8, 0.0, 10, 8));
        $b = $h->addNode('n02');
        $h->mesh->offline['n02'] = true;
        $h->publishDefinition('n01');
        self::assertNotSame($a->fingerprint(), $b->fingerprint());
        unset($h->mesh->offline['n02']);
        $h->clock->advance(10);
        $a->tick();
        self::assertSame($a->fingerprint(), $b->fingerprint());
    }

    public function testConcurrentOwnersAndOutOfOrder(): void
    {
        $h = new ClusterHarness();
        $h->addNode('n01');
        $h->addNode('n02');
        $h->addNode('n03');
        $h->publishDefinition('n01');
        $h->publishDefinition('n02');
        self::assertSame($h->nodes['n01']->fingerprint(), $h->nodes['n03']->fingerprint());
        $signer = new \Gemvc\Mesh\Identity\Jws\Rs256Signer($h->enrolled['n01']->credential->publicKeyId, $h->keys['n01']->privateKey());
        $later = \Gemvc\Mesh\Registry\Document\RegistrationDocuments::definition(
            $signer,
            $h->enrolled['n01']->credential->publicKeyId,
            $h->enrolled['n01']->credential->credentialId,
            $h->definition($h->enrolled['n01']->credential->serviceId, 2),
        );
        $event2 = \Gemvc\Mesh\Sync\Protocol\SyncEventCodec::encode(
            $signer,
            $h->enrolled['n01']->credential->publicKeyId,
            ChangeKind::UpsertDefinition,
            $h->network,
            $h->enrolled['n01']->credential->instanceId,
            2,
            RecordIds::definition($h->enrolled['n01']->credential->serviceId->value),
            $later,
        );
        $ack = AckCodec::decode($h->nodes['n03']->receiveEvent($event2));
        self::assertSame(AckOutcome::Applied, $ack['outcome']);
        $h->nodes['n01']->announce($event2);
        self::assertSame($h->nodes['n01']->fingerprint(), $h->nodes['n03']->fingerprint());
    }

    public function testFileRestartPendingDeliveries(): void
    {
        $path = sys_get_temp_dir() . '/mesh-sync-del-' . bin2hex(random_bytes(4)) . '.json';
        try {
            $h = new ClusterHarness();
            $store = new FileSyncStore($path);
            $a = $h->addNode('n01', $store, null, new RetryPolicy(1, 2.0, 8, 0.0, 3600, 8));
            $h->addNode('n02');
            $h->mesh->offline['n02'] = true;
            $h->publishDefinition('n01');
            unset($h->mesh->offline['n02']);
            $restored = \Gemvc\Mesh\Sync\Engine\SyncNode::create(
                $h->enrolled['n01']->credential->instanceId,
                $h->enrolled['n01']->credential->publicKeyId,
                new \Gemvc\Mesh\Identity\Jws\Rs256Signer($h->enrolled['n01']->credential->publicKeyId, $h->keys['n01']->privateKey()),
                $h->network,
                \Gemvc\Mesh\Identity\Trust\Rs256TrustAnchors::create(new \Gemvc\Mesh\Contracts\Identity\KeyId('issuer-lab'), $h->authority->publicPem()),
                $h->directory,
                $h->peers,
                new FileSyncStore($path),
                $h->clock,
                $h->mesh,
                $h->revocations,
                null,
                new RetryPolicy(1, 2.0, 8, 0.0, 3600, 8),
            );
            $h->mesh->attach('n01', $restored);
            $h->clock->advance(2);
            $restored->startup();
            self::assertSame($restored->fingerprint(), $h->nodes['n02']->fingerprint());
        } finally {
            @unlink($path);
        }
    }

    public function testNewNodeBootstrapAndMatchingCheckSkipsTransfer(): void
    {
        $h = new ClusterHarness();
        $a = $h->addNode('n01');
        $h->addNode('n02');
        $h->publishDefinition('n01');
        $c = $h->addNode('n03');
        self::assertNotSame($a->fingerprint(), $c->fingerprint());
        $h->mesh->inventories = 0;
        $h->mesh->fetches = 0;
        $c->startup();
        self::assertSame($a->fingerprint(), $c->fingerprint());
        self::assertGreaterThan(0, $h->mesh->fetches);
        $h->mesh->inventories = 0;
        $h->mesh->fetches = 0;
        $h->mesh->checks = 0;
        $h->clock->advance(3600);
        $a->tick();
        self::assertSame(0, $h->mesh->inventories);
        self::assertSame(0, $h->mesh->fetches);
        self::assertGreaterThan(0, $h->mesh->checks);
        $diag = $a->diagnostics(true);
        self::assertSame($a->fingerprint(), $diag->fingerprint);
        self::assertSame(2, $diag->knownPeerCount);
        self::assertSame(2, $diag->synchronizedPeerCount);
        self::assertSame(1.0, $diag->deliveryCompletionRatio);
    }

    public function testHttpStatusIsNotAnAck(): void
    {
        $h = new ClusterHarness();
        $a = $h->addNode('n01');
        $h->addNode('n02');
        $h->mesh->loseAck['n02'] = true;
        $h->publishDefinition('n01');
        $store = new \ReflectionProperty($a, 'store');
        $loaded = $store->getValue($a);
        self::assertInstanceOf(\Gemvc\Mesh\Sync\Store\SyncStore::class, $loaded);
        $pending = 0;
        foreach ($loaded->load()->obligations as $row) {
            if ($row->isOpen()) {
                $pending++;
            }
        }
        self::assertGreaterThan(0, $pending);
    }

    private function assertFanout(int $count): void
    {
        $h = new ClusterHarness();
        for ($i = 1; $i <= $count; $i++) {
            $h->addNode(sprintf('n%03d', $i));
        }
        $h->mesh->deliveries = 0;
        $h->publishDefinition('n001');
        self::assertSame($count - 1, $h->mesh->deliveries);
        $expected = $h->nodes['n001']->fingerprint();
        for ($i = 2; $i <= $count; $i++) {
            self::assertSame($expected, $h->nodes[sprintf('n%03d', $i)]->fingerprint());
        }
    }
}
