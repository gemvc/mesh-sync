<?php

declare(strict_types=1);

namespace Gemvc\Mesh\Sync\Engine;

use Gemvc\Mesh\Contracts\Exception\AuthenticationFailed;
use Gemvc\Mesh\Contracts\Exception\MembershipRejected;
use Gemvc\Mesh\Contracts\Identity\CredentialId;
use Gemvc\Mesh\Contracts\Identity\NetworkId;
use Gemvc\Mesh\Contracts\Identity\TrustAnchor;
use Gemvc\Mesh\Contracts\Node\NodeCapability;
use Gemvc\Mesh\Contracts\Security\MembershipState;
use Gemvc\Mesh\Contracts\Security\SignedDocument;
use Gemvc\Mesh\Contracts\Synchronization\ChangeKind;
use Gemvc\Mesh\Identity\Clock\InstantClock;
use Gemvc\Mesh\Identity\Enrollment\MembershipDirectory;
use Gemvc\Mesh\Identity\Enrollment\NetworkRevocationSource;
use Gemvc\Mesh\Identity\Enrollment\StoredMembership;
use Gemvc\Mesh\Identity\Jws\Rs256SignatureVerifier;
use Gemvc\Mesh\Identity\Membership\MembershipAssessor;
use Gemvc\Mesh\Identity\Trust\Rs256TrustAnchors;
use Gemvc\Mesh\Registry\Canonical\CanonicalDefinition;
use Gemvc\Mesh\Registry\Canonical\CanonicalInstance;
use Gemvc\Mesh\Registry\Canonical\CanonicalRemoval;

final class EventAuthenticator
{
    public function __construct(
        private readonly MembershipDirectory $directory,
        private readonly TrustAnchor $issuer,
        private readonly NetworkId $network,
        private readonly InstantClock $clock,
        private readonly NetworkRevocationSource $revocations,
        private readonly MembershipAssessor $assessor = new MembershipAssessor(),
        private readonly Rs256SignatureVerifier $signatures = new Rs256SignatureVerifier(),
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
     */
    public function authenticate(SignedDocument $event, array $decoded): void
    {
        if ($decoded['network_id'] !== $this->network->value) {
            throw new MembershipRejected('Synchronization event is outside this network.');
        }
        if ($decoded['kind'] === ChangeKind::Revoke) {
            $this->signatures->verify($event, $this->issuer);
            $this->signatures->verify($decoded['registry_document'], $this->issuer);

            return;
        }
        $credentialId = $this->credentialId($decoded['kind'], $decoded['registry_document']);
        $stored = $this->directory->find($this->network, $credentialId);
        if ($stored === null) {
            throw new AuthenticationFailed('Synchronization sender membership is unknown.');
        }
        if ($stored->credential->instanceId->value !== $decoded['owner_instance_id']) {
            throw new MembershipRejected('Synchronization event owner does not match membership.');
        }
        if (
            !$stored->credential->authorizedCapabilities->allows(NodeCapability::Synchronization)
            && !$stored->credential->authorizedCapabilities->allows(NodeCapability::Registry)
        ) {
            throw new MembershipRejected('Sender is not authorized to synchronize registry records.');
        }
        $this->assertActive($stored);
        $anchor = Rs256TrustAnchors::create($stored->credential->publicKeyId, $stored->publicPem);
        $this->signatures->verify($event, $anchor);
        $this->signatures->verify($decoded['registry_document'], $anchor);
    }

    public function assertActive(StoredMembership $stored): void
    {
        $now = $this->clock->now();
        $scoped = $this->revocations->observe($stored->credential, $now);
        if ($scoped->networkId->value !== $this->network->value) {
            throw new MembershipRejected('Revocation observation is outside this network.');
        }
        $assessment = $this->assessor->assess(
            $stored->document,
            $this->issuer,
            $this->network,
            $now,
            $scoped->observation,
        );
        if ($assessment->state !== MembershipState::Active || $assessment->credential === null) {
            throw new MembershipRejected('Membership is not active (' . $assessment->state->value . ').');
        }
    }

    public function verifyMember(SignedDocument $document, StoredMembership $stored): void
    {
        $this->assertActive($stored);
        $anchor = Rs256TrustAnchors::create($stored->credential->publicKeyId, $stored->publicPem);
        $this->signatures->verify($document, $anchor);
    }

    public function verifyIssuer(SignedDocument $document): void
    {
        $this->signatures->verify($document, $this->issuer);
    }

    private function credentialId(ChangeKind $kind, SignedDocument $document): CredentialId
    {
        return match ($kind) {
            ChangeKind::UpsertDefinition => CanonicalDefinition::decode($document->payloadJson)['credential'],
            ChangeKind::UpsertInstance => CanonicalInstance::decode($document->payloadJson)['credential'],
            ChangeKind::RemoveInstance => CanonicalRemoval::decode($document->payloadJson)['credential'],
            ChangeKind::Revoke => new CredentialId('revocation-authority'),
        };
    }
}
