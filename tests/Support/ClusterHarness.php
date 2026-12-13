<?php

declare(strict_types=1);

namespace Gemvc\Mesh\Sync\Tests\Support;

use Gemvc\Mesh\Contracts\Identity\EnrollmentRequest;
use Gemvc\Mesh\Contracts\Identity\EnrollmentResult;
use Gemvc\Mesh\Contracts\Identity\InstanceId;
use Gemvc\Mesh\Contracts\Identity\KeyId;
use Gemvc\Mesh\Contracts\Identity\NetworkId;
use Gemvc\Mesh\Contracts\Identity\Revision;
use Gemvc\Mesh\Contracts\Identity\ServiceId;
use Gemvc\Mesh\Contracts\Manifest\HttpEndpoint;
use Gemvc\Mesh\Contracts\Manifest\HttpMethod;
use Gemvc\Mesh\Contracts\Manifest\OperationRef;
use Gemvc\Mesh\Contracts\Manifest\ServiceDefinition;
use Gemvc\Mesh\Contracts\Manifest\TransportKind;
use Gemvc\Mesh\Contracts\Registry\InstanceRecord;
use Gemvc\Mesh\Contracts\Security\AuthorizationPolicy;
use Gemvc\Mesh\Contracts\Security\AuthRequirement;
use Gemvc\Mesh\Contracts\Support\PublicMaterial;
use Gemvc\Mesh\Contracts\Support\UtcTimestamp;
use Gemvc\Mesh\Identity\Crypto\RsaKeyPair;
use Gemvc\Mesh\Identity\Enrollment\InMemoryChallengeStore;
use Gemvc\Mesh\Identity\Enrollment\InMemoryMembershipDirectory;
use Gemvc\Mesh\Identity\Enrollment\MemberKeyId;
use Gemvc\Mesh\Identity\Enrollment\Rs256Enrollment;
use Gemvc\Mesh\Identity\Jws\Rs256Signer;
use Gemvc\Mesh\Identity\Replay\InMemoryReplayGuard;
use Gemvc\Mesh\Identity\Trust\Rs256TrustAnchors;
use Gemvc\Mesh\Registry\Destination\AdvertisedDestinationPolicy;
use Gemvc\Mesh\Registry\Document\RegistrationDocuments;
use Gemvc\Mesh\Registry\Local\LocalRegistry;
use Gemvc\Mesh\Registry\Store\InMemoryRegistryStore;
use Gemvc\Mesh\Registry\Store\RegistryStore;
use Gemvc\Mesh\Sync\Engine\SyncNode;
use Gemvc\Mesh\Sync\Peer\StaticPeerDirectory;
use Gemvc\Mesh\Sync\Peer\SyncPeer;
use Gemvc\Mesh\Sync\Protocol\RecordIds;
use Gemvc\Mesh\Sync\Protocol\RetryPolicy;
use Gemvc\Mesh\Sync\Store\InMemorySyncStore;
use Gemvc\Mesh\Sync\Store\SyncStore;
use Gemvc\Mesh\Sync\Transport\InMemorySyncMesh;
use Gemvc\Mesh\Contracts\Synchronization\ChangeKind;

final class ClusterHarness
{
    public NetworkId $network;

    public RsaKeyPair $authority;

    public InMemoryMembershipDirectory $directory;

    public ScriptedRevocation $revocations;

    public FixedClock $clock;

    public ConfigurableAuthorizer $authorizer;

    public Rs256Enrollment $enrollment;

    public InMemorySyncMesh $mesh;

    public StaticPeerDirectory $peers;

    /** @var array<string, SyncNode> */
    public array $nodes = [];

    /** @var array<string, EnrollmentResult> */
    public array $enrolled = [];

    /** @var array<string, RsaKeyPair> */
    public array $keys = [];

    public function __construct()
    {
        $this->authority = RsaKeyPair::generate();
        $issuer = Rs256TrustAnchors::create(new KeyId('issuer-lab'), $this->authority->publicPem());
        $this->network = new NetworkId('lab');
        $this->clock = new FixedClock(UtcTimestamp::parse('2026-06-01T00:00:00Z'));
        $this->authorizer = new ConfigurableAuthorizer();
        $this->revocations = new ScriptedRevocation();
        $this->directory = new InMemoryMembershipDirectory($issuer);
        $this->enrollment = new Rs256Enrollment(
            $this->authority->privateKey(),
            $issuer,
            $this->authorizer,
            new InMemoryChallengeStore(new InMemoryReplayGuard(), 600),
            $this->directory,
            $this->revocations,
            $this->clock,
            86400,
        );
        $this->mesh = new InMemorySyncMesh();
        $this->peers = new StaticPeerDirectory([]);
    }

    public function addNode(string $id, ?SyncStore $store = null, ?RegistryStore $registryStore = null, ?RetryPolicy $retry = null): SyncNode
    {
        $keys = RsaKeyPair::generate();
        $service = new ServiceId('svc-' . $id);
        $instance = new InstanceId($id);
        $enrolled = $this->enroll($keys, $service, $instance);
        $this->keys[$id] = $keys;
        $this->enrolled[$id] = $enrolled;
        $peer = new SyncPeer($service, $instance, $enrolled->credential->credentialId);
        $this->peers->replace($peer);
        $registry = new LocalRegistry(
            $registryStore ?? new InMemoryRegistryStore(),
            $this->directory,
            Rs256TrustAnchors::create(new KeyId('issuer-lab'), $this->authority->publicPem()),
            $this->network,
            $this->clock,
            $this->revocations,
            new InMemoryReplayGuard(),
            new AdvertisedDestinationPolicy(true, []),
        );
        $signer = new Rs256Signer(MemberKeyId::fromPublicPem($keys->publicPem()), $keys->privateKey());
        $node = SyncNode::create(
            $instance,
            $enrolled->credential->publicKeyId,
            $signer,
            $this->network,
            Rs256TrustAnchors::create(new KeyId('issuer-lab'), $this->authority->publicPem()),
            $this->directory,
            $this->peers,
            $store ?? new InMemorySyncStore(),
            $this->clock,
            $this->mesh,
            $this->revocations,
            $registry,
            $retry ?? new RetryPolicy(1, 2.0, 8, 0.0, 3600, 8),
        );
        $this->nodes[$id] = $node;
        $this->mesh->attach($id, $node);

        return $node;
    }

    public function publishDefinition(string $nodeId, int $revision = 1): void
    {
        $node = $this->nodes[$nodeId];
        $enrolled = $this->enrolled[$nodeId];
        $signer = new Rs256Signer($enrolled->credential->publicKeyId, $this->keys[$nodeId]->privateKey());
        $service = $enrolled->credential->serviceId;
        $document = RegistrationDocuments::definition(
            $signer,
            $enrolled->credential->publicKeyId,
            $enrolled->credential->credentialId,
            $this->definition($service, $revision),
        );
        $node->publish(ChangeKind::UpsertDefinition, RecordIds::definition($service->value), $revision, $document);
    }

    public function publishInstance(string $nodeId, string $url, int $ownerRevision = 1): void
    {
        $node = $this->nodes[$nodeId];
        $enrolled = $this->enrolled[$nodeId];
        $signer = new Rs256Signer($enrolled->credential->publicKeyId, $this->keys[$nodeId]->privateKey());
        $document = RegistrationDocuments::instance(
            $signer,
            $enrolled->credential->publicKeyId,
            $enrolled->credential->credentialId,
            $this->instance($enrolled->credential->serviceId, $enrolled->credential->instanceId, $url),
        );
        $node->publish(
            ChangeKind::UpsertInstance,
            RecordIds::instance($enrolled->credential->instanceId->value),
            $ownerRevision,
            $document,
        );
    }

    public function enroll(RsaKeyPair $node, ServiceId $service, InstanceId $instance): EnrollmentResult
    {
        $keyId = MemberKeyId::fromPublicPem($node->publicPem());
        $challenge = $this->enrollment->issueChallenge($this->network, $service, $instance, $keyId);
        $proof = (new Rs256Signer($keyId, $node->privateKey()))->sign($challenge, $keyId);

        return $this->enrollment->enroll(
            new EnrollmentRequest($this->network, $service, $instance, $keyId, new PublicMaterial($node->publicPem()), $challenge),
            $proof,
        );
    }

    public function definition(ServiceId $service, int $revision = 1): ServiceDefinition
    {
        return new ServiceDefinition(
            2,
            $this->network,
            $service,
            'lab-1',
            new Revision($revision),
            $this->clock->now(),
            $this->later(3000),
            [TransportKind::Http],
            [
                new HttpEndpoint(
                    new OperationRef('Sales', 'ping', new AuthorizationPolicy(AuthRequirement::Workload, ['sales.ping']), true),
                    HttpMethod::Post,
                    '/api/Sales/ping',
                ),
            ],
            [],
            [],
            [Rs256TrustAnchors::create(new KeyId('issuer-lab'), $this->authority->publicPem())],
        );
    }

    public function instance(ServiceId $service, InstanceId $instance, string $url): InstanceRecord
    {
        return new InstanceRecord($service, $instance, new Revision(1), $url, $this->later(600));
    }

    public function later(int $seconds = 3600): UtcTimestamp
    {
        return UtcTimestamp::parse(
            $this->clock->now()->instant->setTimestamp($this->clock->now()->instant->getTimestamp() + $seconds)->format('Y-m-d\TH:i:s\Z')
        );
    }
}
