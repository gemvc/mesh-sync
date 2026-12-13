# GEMVC Mesh Synchronization Protocol (Technical Preview)

This document is the source of truth for `gemvc/mesh-sync`. The protocol provides **eventual consistency** under the documented delivery and connectivity assumptions. It does not provide instantaneous global consistency, leader election, gossip, blockchain, or quorum consensus.

## Principles

- Decentralized, peer-to-peer, no permanent master.
- Direct broadcast of **one signed event** per local change (not a full Registry dump).
- Recipients do not rebroadcast that event on the hot path.
- Business requests never pass through this layer.
- `mesh-registry` remains usable without this package.
- Published `gemvc/mesh-contracts` `0.4.0` is unchanged. ACK `REJECTED` is protocol-local; contract `SyncDisposition` has Applied / Duplicate / Stale / Conflict.

## Packages (unchanged)

| Package | Role |
|---|---|
| mesh-contracts 0.4.0 | `RegistrySynchronizer`, `RegistryChange`, `ChangeKind`, `SyncResult` |
| mesh-identity 0.1.2 | RS256, membership, replay |
| mesh-http 0.2.0 | Optional authenticated HTTP (`SynchronousInvoker`) |
| mesh-registry 0.1.0 | `LocalRegistry` apply surface; no sync dependency |

## Event

Canonical JSON (key-sorted), then `event_id = SHA-256(body without event_id)`. The envelope is a mesh `SignedDocument` (detached RS256 JWS).

Fields: `protocol`, `protocol_version`, `kind`, `network_id`, `owner_instance_id`, `owner_revision`, `record_id`, `registry_document`, `event_id`.

Kinds reuse `ChangeKind`: `upsert_definition`, `upsert_instance`, `remove_instance`, `revoke`.

Revocation events are signed by the **network issuer**. Service/instance events are signed by the **owning member**.

## Acknowledgements

An ACK is a signed document bound to `event_id`, `event_digest`, `receiver_instance_id`, `network_id`, receiver `generation`, and `outcome`.

| Outcome | Meaning |
|---|---|
| applied | Validated and durably committed |
| already_applied | Same committed event, no second mutation |
| stale | Lower owner revision than the stored record (including tombstones) |
| conflict | Same owner revision, different digest |
| rejected | Authentication, membership, network, or authorization failed |

HTTP 200 without a **verified** ACK is not success. Lost ACKs retry; the receiver returns `already_applied`.

## Delivery

Sender persists the event and per-peer obligations **atomically** (`SyncStore::transact`), then broadcasts with bounded parallelism (default 8). Obligations survive process restart (`FileSyncStore`). Exponential backoff + jitter. No silent discard after N retries. Obligations are **dropped** when the peer is removed from the authorized peer directory (auditable status `dropped`).

Unavailable peers do not block business traffic.

## Fingerprint

`SHA-256` of canonical JSON `{records: [{record_id, owner_revision, kind, event_id, digest, tombstone}, ...]}` sorted by `record_id`.

Excluded: retry counters, cache timestamps, ACK tracking, node identity, local generation.

A hash mismatch means divergence, not which copy is newer. Owner revisions decide merge; timestamps and lexicographic hashes do not.

`SYNC_CHECK.revision` is the sender's **local generation**, not a global sequence.

`versionDate` is informational only.

## SYNC_CHECK

Business fields: `versionDate`, `revision`, `registryHash`. Authenticated envelope also carries `network_id` and `sender_instance_id`.

- Matching hash → signed `in_sync` bound to the compared hash.
- Differing hash → `out_of_sync`, then incremental inventory/fetch/push of missing or newer **signed events**.
- Auth failure → reject.

Matching hashes are **not** proof of membership or current authorization.

## Startup

Load store and peers → validate trust → fingerprint → exchange checks → pull/push needed signed records → apply atomically per event → resume obligations. Never replace the whole Registry with another node's snapshot in one step.

## Periodic check

Default interval **3600 seconds**, configurable, with jitter. Recovery only; changes still broadcast immediately. Revocation and membership checks use identity, not the hourly cycle.

Membership and signed registration validity windows must outlive a delayed retry, or the apply will fail closed.

## Ownership

Each `record_id` (`def:{service}`, `inst:{instance}`, `rev:{serial}`) has a monotonic **owner_revision** allocated in durable `SyncStore`. Multiple instances of one service use different instance record ids. Two writers on the same record at the same revision with different bytes is `conflict` — not timestamp-resolved.

Tombstones are fingerprint rows with `tombstone: true`. A lower-revision upsert cannot resurrect them.

## Sequence diagrams

```mermaid
sequenceDiagram
  participant A as Owner node
  participant B as Peer B
  participant C as Peer C
  A->>A: persist event + obligations
  par bounded parallel
    A->>B: signed event
    B->>B: auth, apply, durable commit
    B-->>A: signed ACK
    A->>C: signed event
    C->>C: auth, apply, durable commit
    C-->>A: signed ACK
  end
```

```mermaid
sequenceDiagram
  participant A as Owner
  participant B as Offline peer
  A->>A: persist obligation pending
  A-xB: deliver fails
  Note over A: business continues
  B-->>B: comes back
  A->>B: retry original event
  B-->>A: applied or already_applied
```

```mermaid
sequenceDiagram
  participant A as Restarting node
  participant B as Peer
  A->>A: load store, fingerprint
  A->>B: SYNC_CHECK
  B-->>A: OUT_OF_SYNC
  A->>B: inventory
  B-->>A: record summaries
  A->>B: fetch missing event ids
  B-->>A: signed events
  A->>A: apply each, recompute hash
```

## Security

Workload authentication (optional HTTP) is **short-lived** and must be fresh on every retry. The event identity and signature are **durable**. HTTP replay protection is not weakened. Fail closed when membership, revocation freshness, or signatures are invalid. Use TLS when confidentiality is required.

## Configuration

`RetryPolicy`: base delay, multiplier, max delay, jitter, check interval (default 3600), parallelism (default 8).

## Persistence boundary

`SyncStore` and `LocalRegistry` are independent files. mesh-sync persists the replica first, then remirrors into `LocalRegistry` and an optional `RevocationSink`. A process crash between those steps is recovered on `startup()` remirror and on duplicate delivery (`already_applied`). Identical LocalRegistry registration bytes cannot be replayed (`ReplayGuard`); remirror treats “already accepted” as success.

An issuer `revoke` event must be **issuer-signed** on both the envelope and the inner document. Workloads cannot `publish(ChangeKind::Revoke)`. Peers apply the event to `RevocationSink` so subsequent `MembershipAssessor` and DestinationTrust checks observe it. Storing the event in `SyncStore` alone is not trust.

Ordinary restart keeps `SyncStore`. Intentional identity reprovisioning is a destructive reset. `FileSyncStore` stamps `network_id` and `issuer_key_id` and **fails closed** if a leftover file belongs to another epoch. It does not silently delete replica history.

## Limitations (Technical Preview)

- Eventual consistency, not linearizability.
- Peer addresses and memberships are operator-provisioned (no automatic key distribution).
- Single-host file store; no distributed consensus.
- `SyncStore` and `LocalRegistry` are **not** one atomic durable transaction. Recovery is remirror-on-startup plus `already_applied` retries.
- `LabSync/diagnostics` must not live-probe peers (default `diagnostics(false)`). Live `SYNC_CHECK` from every diagnostics poll saturates a 10-node Docker mesh.
- Independent node volumes must be wiped when identities are re-provisioned. Leftover replica events signed under previous keys fail closed and split fingerprints.
- 100-node results in this tree remain in-process simulations. Real-network evidence is 3 and 10 Docker nodes (see `docs/REAL-NETWORK.md`).
- Docker Desktop CPU, RAM, and latency are not a production capacity claim.
- Fast Internal Trust, aggregator, brokers, and streaming are out of scope.
