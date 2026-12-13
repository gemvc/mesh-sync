<?php

declare(strict_types=1);

namespace Gemvc\Mesh\Sync\Protocol;

enum CheckStatus: string
{
    case InSync = 'in_sync';
    case OutOfSync = 'out_of_sync';
}
