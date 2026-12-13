<?php

declare(strict_types=1);

namespace Gemvc\Mesh\Sync\Protocol;

use Gemvc\Mesh\Contracts\Exception\InvalidContractException;
use Gemvc\Mesh\Contracts\Identity\InstanceId;
use Gemvc\Mesh\Contracts\Identity\KeyId;
use Gemvc\Mesh\Contracts\Identity\NetworkId;
use Gemvc\Mesh\Contracts\Security\SignedDocument;
use Gemvc\Mesh\Contracts\Support\UtcTimestamp;
use Gemvc\Mesh\Identity\Jws\Rs256Signer;
use Gemvc\Mesh\Registry\Canonical\Json;
use Gemvc\Mesh\Sync\Canonical\Canonical;

final class CheckCodec
{
    /**
     * @return array{generation: int, network_id: string, registry_hash: string, sender_instance_id: string, version_date: string}
     */
    public static function decodeRequest(SignedDocument $check): array
    {
        $root = Json::object($check->payloadJson);
        $hash = $root['registryHash'] ?? $root['registry_hash'] ?? null;
        $revision = $root['revision'] ?? null;
        $versionDate = $root['versionDate'] ?? $root['version_date'] ?? null;
        $network = $root['network_id'] ?? null;
        $sender = $root['sender_instance_id'] ?? null;
        if (
            !is_string($hash)
            || !is_int($revision)
            || !is_string($versionDate)
            || !is_string($network)
            || !is_string($sender)
            || preg_match('/^[a-f0-9]{64}$/', $hash) !== 1
        ) {
            throw new InvalidContractException('SYNC_CHECK request is invalid.');
        }

        return [
            'generation' => $revision,
            'network_id' => $network,
            'registry_hash' => $hash,
            'sender_instance_id' => $sender,
            'version_date' => $versionDate,
        ];
    }

    public static function request(
        Rs256Signer $signer,
        KeyId $keyId,
        NetworkId $network,
        InstanceId $sender,
        int $generation,
        string $registryHash,
        UtcTimestamp $now,
    ): SignedDocument {
        $payload = Canonical::encode([
            'network_id' => $network->value,
            'protocol' => SyncEventCodec::PROTOCOL,
            'registryHash' => $registryHash,
            'revision' => $generation,
            'sender_instance_id' => $sender->value,
            'versionDate' => Json::stamp($now->instant),
        ]);

        return new SignedDocument($payload, $signer->sign($payload, $keyId), 1);
    }

    /**
     * @return array{compared_hash: string, status: CheckStatus}
     */
    public static function decodeResponse(SignedDocument $response): array
    {
        $root = Json::object($response->payloadJson);
        $statusValue = $root['status'] ?? null;
        $compared = $root['compared_hash'] ?? null;
        if (!is_string($statusValue) || !is_string($compared)) {
            throw new InvalidContractException('SYNC_CHECK response is invalid.');
        }
        $status = CheckStatus::tryFrom($statusValue);
        if ($status === null || preg_match('/^[a-f0-9]{64}$/', $compared) !== 1) {
            throw new InvalidContractException('SYNC_CHECK response is invalid.');
        }

        return [
            'compared_hash' => $compared,
            'status' => $status,
        ];
    }

    public static function response(
        Rs256Signer $signer,
        KeyId $keyId,
        CheckStatus $status,
        string $comparedHash,
        string $localHash,
        int $localGeneration,
        NetworkId $network,
        InstanceId $receiver,
    ): SignedDocument {
        $payload = Canonical::encode([
            'compared_hash' => $comparedHash,
            'local_generation' => $localGeneration,
            'local_hash' => $localHash,
            'network_id' => $network->value,
            'protocol' => SyncEventCodec::PROTOCOL,
            'receiver_instance_id' => $receiver->value,
            'status' => $status->value,
        ]);

        return new SignedDocument($payload, $signer->sign($payload, $keyId), 1);
    }
}
