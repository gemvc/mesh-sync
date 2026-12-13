<?php

declare(strict_types=1);

namespace Gemvc\Mesh\Sync\Protocol;

final class RecordIds
{
    public static function definition(string $serviceId): string
    {
        return 'def:' . $serviceId;
    }

    public static function instance(string $instanceId): string
    {
        return 'inst:' . $instanceId;
    }

    public static function revocation(string $serial): string
    {
        return 'rev:' . $serial;
    }

    public static function instanceId(string $recordId): ?string
    {
        return str_starts_with($recordId, 'inst:') ? substr($recordId, 5) : null;
    }
}
