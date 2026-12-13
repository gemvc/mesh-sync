<?php

declare(strict_types=1);

namespace Gemvc\Mesh\Sync\Engine;

final readonly class SyncDiagnostics
{
    /**
     * @param list<string> $conflicts
     */
    public function __construct(
        public string $fingerprint,
        public int $generation,
        public int $lastSuccessfulReconciliation,
        public int $knownPeerCount,
        public int $synchronizedPeerCount,
        public int $pendingAcknowledgements,
        public int $failedDeliveries,
        public array $conflicts,
        public int $reachablePeerCount,
        public float $deliveryCompletionRatio,
    ) {
    }
}
