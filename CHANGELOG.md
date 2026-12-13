# Changelog

## 0.1.0 — Technical Preview

Initial decentralized Registry synchronization protocol.

### Added

- Direct signed-event broadcast with durable per-peer acknowledgements
- Authenticated ACK outcomes: applied, already_applied, stale, conflict, rejected
- SHA-256 Registry fingerprint and lightweight SYNC_CHECK
- Startup reconciliation and configurable periodic check (default 3600s)
- `FileSyncStore` / `InMemorySyncStore` delivery tracking that survives restart
- Optional HTTP adapter via `gemvc/mesh-http` (`HttpSyncClient`, `SyncHttpFacade`)
- Protocol specification and in-process 2/10/100-node tests
- Optional `diagnostics(false)` so LabSync polling does not live-probe peers
- Docker laboratory qualification notes (`docs/REAL-NETWORK.md`)

### Dependencies

- PHP `>= 8.2`, `ext-openssl`
- `gemvc/mesh-contracts` `^0.4`
- `gemvc/mesh-identity` `^0.1.2`
- `gemvc/mesh-registry` `^0.1`
- Optional `gemvc/mesh-http` `^0.2.0` (suggest / require-dev)

No GEMVC framework production dependency. No circular package dependency.
Registry remains usable without this package.
