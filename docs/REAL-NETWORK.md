# Real Docker network qualification

Unpublished candidate. Not a production SLA. Docker Desktop on one host.

## Candidate

- mesh-sync: see git SHA recorded with the laboratory commit
- mesh-contracts 0.4.0
- mesh-identity 0.1.2
- mesh-http 0.2.0
- mesh-registry 0.1.0

Laboratory: `gemvc-mesh-lab` optional compose overlay `compose.sync.yaml` (3 nodes) and `compose.sync10.yaml` (10 nodes). Each node has its own `/var/lib/mesh` volume (`registry.json`, `sync.json`). Transport is `HttpSyncClient` over `gemvc/mesh-http`. Apache tick sidecar (`MESH_TICK_ENABLED`) runs `RetryPolicy.checkIntervalSeconds` (lab: 5s; production default 3600s).

## Three-node (Sales, Inventory, Payment)

Immediate broadcast, offline Inventory, pending across Payment restart, lost-ACK retry without double apply, startup `SYNC_CHECK`, periodic tick with no business traffic, concurrent Sales+Payment owners, independent stores: `reports/sync-three-node.json` in the laboratory (0 failures).

createOrder via mesh-http succeeded while sync was enabled (`inventory_verified: true`). Stopping Inventory makes createOrder fail as a business dependency; Payment/Sales HTTP stay up.

## Ten-node

Ten independent containers, nine authorized peers, one Payment publish:

- HTTP 200 in ~324 ms for first clean fan-out (includes enrollment-independent delivery)
- Nine `acknowledged` / `applied` obligations, one attempt each
- Recipients did not rebroadcast (no extra obligations on extra peers)
- Fingerprints identical on all ten
- Concurrent Sales+Payment revisions also agreed

Repeated Payment publishes (n=8, revisions 40–47), completion measured at the origin HTTP response after local fan-out:

| | ms |
|---|---|
| samples | 231.7, 183.8, 183.4, 185.6, 190.7, 202.2, 195.9, 198.7 |
| median | 196 |
| P95 / P99 | 232 (n=8; P95/P99 collapse to the max) |

Implied per-peer delivery ≈ 22 ms on this host (median / 9). Retry count 0 on the clean 10-node run (180 acknowledgements, attempts=1).

Matching-hash tick (9 peer `SYNC_CHECK`s, no fetch): ~168 ms on a 10-node mesh; ~34 ms on 3-node.

## Resources (Docker Desktop)

Idle after qualification: ~0.01–0.5% CPU/container, ~40–46 MiB RSS/node, registry leftover ~23 MiB. Peak observed RSS ~46 MiB (Payment). Cumulative NetIO after samples: Payment ~0.8 MB in / 1.2 MB out (container counter, not exclusive sync bytes).

Composer vendor `gemvc/mesh-sync` inside the image: ~444 KiB. Source tree excluding vendor/git: ~206 KiB.

## Identity epochs

- **Restart:** keep identities and `runtime/*.json`.
- **Recovery:** `startup()` remirror + pending deliveries.
- **Destructive reset:** `scripts/bootstrap-sync.sh --sync3|--sync10` (re-enroll, wipe stores). Leftover stores from a previous issuer/network fail closed.

## Revocation and crash boundary

- `RevocationSink` is applied on `ChangeKind::Revoke` before membership is consulted again (`testIssuerRevokeUpdatesSink`).
- Laboratory `FileRevocation` implements that sink and `MembershipAssessor` reads the same file. Writing an effective credential revocation on Sales left Payment deliveries to Sales pending (fail closed) while other peers applied.
- Dual-store crash between replica commit and remirror is recovered by `startup()` remirror; it is not one atomic fsync across files.

## PHP

PHPUnit 17 tests / 178 assertions on PHP 8.5.6 and PHP 8.2.36. PHPStan level 9 clean. `composer validate --strict` clean. mesh-registry 47 tests / 68 assertions. mesh-http unit subset 13 tests.
