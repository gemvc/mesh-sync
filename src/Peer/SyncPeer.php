<?php

declare(strict_types=1);

namespace Gemvc\Mesh\Sync\Peer;

use Gemvc\Mesh\Contracts\Identity\CredentialId;
use Gemvc\Mesh\Contracts\Identity\InstanceId;
use Gemvc\Mesh\Contracts\Identity\ServiceId;

final readonly class SyncPeer
{
    public function __construct(
        public ServiceId $serviceId,
        public InstanceId $instanceId,
        public CredentialId $credentialId,
        public string $baseUrl = '',
    ) {
    }
}
