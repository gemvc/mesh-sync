<?php

declare(strict_types=1);

namespace Gemvc\Mesh\Sync\Http;

use Gemvc\Mesh\Contracts\Manifest\HttpEndpoint;
use Gemvc\Mesh\Contracts\Manifest\HttpMethod;
use Gemvc\Mesh\Contracts\Manifest\OperationRef;
use Gemvc\Mesh\Contracts\Security\AuthorizationPolicy;
use Gemvc\Mesh\Contracts\Security\AuthRequirement;

final class SyncEndpoints
{
    public const API_SERVICE = 'MeshSync';

    /**
     * @return list<HttpEndpoint>
     */
    public static function http(): array
    {
        return [
            self::post('receiveEvent', '/api/MeshSync/receiveEvent', 'sync.receive-event'),
            self::post('receiveCheck', '/api/MeshSync/receiveCheck', 'sync.receive-check'),
            self::post('receiveInventory', '/api/MeshSync/receiveInventory', 'sync.receive-inventory'),
            self::post('receiveFetch', '/api/MeshSync/receiveFetch', 'sync.receive-fetch'),
        ];
    }

    private static function post(string $method, string $path, string $permission): HttpEndpoint
    {
        return new HttpEndpoint(
            new OperationRef(
                self::API_SERVICE,
                $method,
                new AuthorizationPolicy(AuthRequirement::Workload, [$permission]),
                true,
            ),
            HttpMethod::Post,
            $path,
        );
    }
}
