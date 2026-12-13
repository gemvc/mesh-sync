<?php

declare(strict_types=1);

namespace Gemvc\Mesh\Sync\Protocol;

use Gemvc\Mesh\Contracts\Exception\InvalidContractException;
use Gemvc\Mesh\Contracts\Identity\InstanceId;
use Gemvc\Mesh\Contracts\Identity\KeyId;
use Gemvc\Mesh\Contracts\Identity\NetworkId;
use Gemvc\Mesh\Contracts\Security\SignedDocument;
use Gemvc\Mesh\Identity\Jws\Rs256Signer;
use Gemvc\Mesh\Registry\Canonical\Json;
use Gemvc\Mesh\Sync\Canonical\Canonical;

final class AckCodec
{
    /**
     * @return array{
     *   digest: string,
     *   event_digest: string,
     *   event_id: string,
     *   generation: int,
     *   network_id: string,
     *   outcome: AckOutcome,
     *   receiver_instance_id: string
     * }
     */
    public static function decode(SignedDocument $ack): array
    {
        $root = Json::object($ack->payloadJson);
        $eventId = $root['event_id'] ?? null;
        $eventDigest = $root['event_digest'] ?? null;
        $receiver = $root['receiver_instance_id'] ?? null;
        $network = $root['network_id'] ?? null;
        $generation = $root['generation'] ?? null;
        $outcomeValue = $root['outcome'] ?? null;
        if (
            !is_string($eventId)
            || !is_string($eventDigest)
            || !is_string($receiver)
            || !is_string($network)
            || !is_int($generation)
            || !is_string($outcomeValue)
        ) {
            throw new InvalidContractException('Synchronization acknowledgement is invalid.');
        }
        $outcome = AckOutcome::tryFrom($outcomeValue);
        if ($outcome === null || $eventId === '' || preg_match('/^[a-f0-9]{64}$/', $eventDigest) !== 1) {
            throw new InvalidContractException('Synchronization acknowledgement is invalid.');
        }

        return [
            'digest' => Canonical::digest($ack->payloadJson),
            'event_digest' => $eventDigest,
            'event_id' => $eventId,
            'generation' => $generation,
            'network_id' => $network,
            'outcome' => $outcome,
            'receiver_instance_id' => $receiver,
        ];
    }

    public static function encode(
        Rs256Signer $signer,
        KeyId $keyId,
        string $eventId,
        string $eventDigest,
        InstanceId $receiver,
        NetworkId $network,
        int $generation,
        AckOutcome $outcome,
    ): SignedDocument {
        $payload = Canonical::encode([
            'event_digest' => $eventDigest,
            'event_id' => $eventId,
            'generation' => $generation,
            'network_id' => $network->value,
            'outcome' => $outcome->value,
            'protocol' => SyncEventCodec::PROTOCOL,
            'receiver_instance_id' => $receiver->value,
        ]);

        return new SignedDocument($payload, $signer->sign($payload, $keyId), 1);
    }
}
