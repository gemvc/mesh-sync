# mesh-sync 0.1.0 — Technical Preview

This release is a Technical Preview. It is not a production-capacity or instantaneous-consistency claim.

## Highlights

- Optional peer-to-peer Registry synchronization without a leader, broker, or consensus algorithm
- Direct broadcast of one signed event per local change (N−1 deliveries for N nodes)
- Authenticated acknowledgements; HTTP 200 is not delivery success
- Durable retry of pending deliveries across process restart
- Deterministic SHA-256 fingerprint and hourly (configurable) SYNC_CHECK recovery
- Owner-authoritative revisions; same-revision conflicts are detected, not timestamp-resolved
- Reuses published mesh-contracts 0.4.0, mesh-identity 0.1.2, mesh-registry 0.1.0

## Dependencies

- PHP `>= 8.2`, `ext-openssl`
- `gemvc/mesh-contracts` `^0.4` (`0.4.0`)
- `gemvc/mesh-identity` `^0.1.2`
- `gemvc/mesh-registry` `^0.1` (`0.1.0`)
- Optional: `gemvc/mesh-http` `^0.2.0`

No path repositories. No `dev-main` production requires. No `gemvc/library`.

## Remaining limitations

- Eventual consistency, not linearizability
- Operator-provisioned peer addresses and membership
- Single-host file store
- 100-node results in this tree are in-process simulations plus containerized PHPUnit
- Revocation replication does not replace mesh-identity assessment at invocation time
- Fast Internal Trust, aggregator, brokers, and streaming are out of scope

Install:

```bash
composer require gemvc/mesh-sync:0.1.0
```
