<?php

declare(strict_types=1);

namespace Gemvc\Mesh\Sync\Store;

enum DeliveryStatus: string
{
    case Pending = 'pending';
    case Acknowledged = 'acknowledged';
    case Rejected = 'rejected';
    case Dropped = 'dropped';
}
