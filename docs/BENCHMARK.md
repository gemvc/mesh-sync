# Benchmarks (local, in-process)

Measured on this machine with RSA enrollment plus signed events. **Do not treat these as a production SLA.** Sub-second two-node delivery was observed here; it is not a network claim.

See `docs/benchmark.json`.

| Scenario | Result |
|---|---|
| Two-node setup (keygen + enroll) | ~27 ms |
| Two-node broadcast (1 delivery) | ~4 ms |
| 100-node setup | ~2.6 s |
| 100-node fan-out | 99 deliveries, ~116 ms |
| Peak memory (100-node process) | 6 MiB |
| Docker PHPUnit | PHP 8.2.36, 16 tests, 175 assertions |

CPU and wire traffic were not sampled with `perf` or packet capture. Message count is the protocol fan-out (N−1 for N nodes).
