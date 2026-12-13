# Architectural impact (Phase 5)

## Decision

Implement synchronization **only** in a new optional package `gemvc/mesh-sync`. Do **not** change published contracts, identity, HTTP, or registry.

| Topic | Decision |
|---|---|
| Contracts | Reuse `RegistrySynchronizer`, `RegistryChange`, `ChangeKind`, `SyncDisposition`. `REJECTED` ACK is mesh-sync-local. |
| Registry | Apply via `RegistryWriter`. Tombstones for fingerprints live in `SyncStore` (snapshot API does not export them). |
| Transport | `SyncTransport` inversion. In-memory mesh for tests. `HttpSyncClient` uses `SynchronousInvoker` only. |
| Breaking changes | None to published packages. |
| Aggregator | Not started. |

## Compatibility gaps (accepted without contract churn)

1. `SyncDisposition` has no `Rejected` case — mapped to a signed `rejected` ACK.
2. `RegistrySnapshot` has no tombstone list — replica fingerprint includes tombstones separately.
3. `MembershipDirectory` has no find-by-instance — peers carry `credentialId`.
4. Instance records have no owner revision — allocated in `SyncStore`.
5. Hourly check vs membership/`notAfter` windows — delayed apply fail-closes if the registration expired.

## Dependency graph

```
mesh-sync → mesh-registry ^0.1 → mesh-identity ^0.1.2 → mesh-contracts ^0.4
         ↘ mesh-identity
         ↘ mesh-contracts
mesh-http (optional / require-dev) → identity + contracts
```

No cycle. Registry has no sync require.
