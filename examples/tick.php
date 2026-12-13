<?php

declare(strict_types=1);

/**
 * Framework-free worker: call SyncNode::tick() on an interval.
 * Construct the node from local identity, FileSyncStore, and HttpSyncClient.
 */
echo "See docs/PROTOCOL.md for construction. Call \$node->tick() from cron or a loop.\n";
