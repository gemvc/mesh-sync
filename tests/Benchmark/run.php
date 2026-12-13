<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Gemvc\Mesh\Sync\Tests\Support\ClusterHarness;

$h = new ClusterHarness();
$startKeys = hrtime(true);
$a = $h->addNode('n01');
$b = $h->addNode('n02');
$keyNs = hrtime(true) - $startKeys;
$mem = memory_get_peak_usage(true);
$t0 = hrtime(true);
$h->publishDefinition('n01');
$ns = hrtime(true) - $t0;
$out = [
    'two_node_broadcast_ms' => round($ns / 1e6, 3),
    'two_node_setup_ms' => round($keyNs / 1e6, 3),
    'deliveries' => $h->mesh->deliveries,
    'peak_memory_bytes' => $mem,
    'fingerprints_match' => $a->fingerprint() === $b->fingerprint(),
];
$h100 = new ClusterHarness();
$tKeys = hrtime(true);
for ($i = 1; $i <= 100; $i++) {
    $h100->addNode(sprintf('n%03d', $i));
}
$setup = hrtime(true) - $tKeys;
$h100->mesh->deliveries = 0;
$tPub = hrtime(true);
$h100->publishDefinition('n001');
$pub = hrtime(true) - $tPub;
$out['hundred_node_setup_ms'] = round($setup / 1e6, 3);
$out['hundred_node_broadcast_ms'] = round($pub / 1e6, 3);
$out['hundred_node_deliveries'] = $h100->mesh->deliveries;
$out['hundred_node_peak_memory_bytes'] = memory_get_peak_usage(true);
file_put_contents(dirname(__DIR__, 2) . '/docs/benchmark.json', json_encode($out, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . PHP_EOL);
echo json_encode($out, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), PHP_EOL;
