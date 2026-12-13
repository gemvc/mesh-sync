<?php

declare(strict_types=1);

namespace Gemvc\Mesh\Sync\Tests\Support;

use Gemvc\Mesh\Contracts\Identity\MembershipCredential;
use Gemvc\Mesh\Contracts\Identity\NetworkId;
use Gemvc\Mesh\Contracts\Identity\RevocationRecord;
use Gemvc\Mesh\Contracts\Identity\SubjectKind;
use Gemvc\Mesh\Contracts\Security\RevocationObservation;
use Gemvc\Mesh\Contracts\Security\RevocationObservationKind;
use Gemvc\Mesh\Contracts\Support\UtcTimestamp;
use Gemvc\Mesh\Identity\Enrollment\NetworkRevocationSource;
use Gemvc\Mesh\Identity\Enrollment\ScopedRevocation;

final class ScriptedRevocation implements NetworkRevocationSource
{
    public RevocationObservationKind $kind = RevocationObservationKind::Absent;

    public function observe(MembershipCredential $credential, UtcTimestamp $now): ScopedRevocation
    {
        $fresh = UtcTimestamp::parse(
            $now->instant->setTimestamp($now->instant->getTimestamp() + 60)->format('Y-m-d\TH:i:s\Z')
        );
        $freshUntil = $fresh;
        $record = null;
        if ($this->kind === RevocationObservationKind::Effective) {
            $record = new RevocationRecord('rev-1', SubjectKind::Credential, $credential->credentialId->value, $now);
        }
        if ($this->kind === RevocationObservationKind::Stale) {
            $freshUntil = $now;
        }
        if ($this->kind === RevocationObservationKind::Unavailable) {
            $freshUntil = null;
        }

        return new ScopedRevocation($credential->networkId, new RevocationObservation($this->kind, $now, $freshUntil, $record));
    }
}
