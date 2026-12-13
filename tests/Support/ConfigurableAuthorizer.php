<?php

declare(strict_types=1);

namespace Gemvc\Mesh\Sync\Tests\Support;

use Gemvc\Mesh\Contracts\Exception\MembershipRejected;
use Gemvc\Mesh\Contracts\Identity\EnrollmentRequest;
use Gemvc\Mesh\Contracts\Identity\MembershipCredential;
use Gemvc\Mesh\Contracts\Node\NodeCapability;
use Gemvc\Mesh\Identity\Enrollment\EnrollmentAuthorizer;

final class ConfigurableAuthorizer implements EnrollmentAuthorizer
{
    /** @var list<NodeCapability> */
    public array $grant = [
        NodeCapability::Business,
        NodeCapability::SynchronousCommunication,
        NodeCapability::Discovery,
        NodeCapability::Registry,
        NodeCapability::Synchronization,
    ];

    public function grant(EnrollmentRequest $request): array
    {
        if ($this->grant === []) {
            throw new MembershipRejected('Enrollment is not authorized.');
        }

        return $this->grant;
    }

    public function permitRenewal(MembershipCredential $current): void
    {
    }
}
