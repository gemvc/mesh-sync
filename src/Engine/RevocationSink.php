<?php

declare(strict_types=1);

namespace Gemvc\Mesh\Sync\Engine;

use Gemvc\Mesh\Contracts\Security\SignedDocument;

/**
 * Applies an issuer-signed revocation document to the trust source MembershipAssessor will read.
 * Storing the event in SyncStore is not sufficient by itself.
 */
interface RevocationSink
{
    public function accept(SignedDocument $document): void;
}
