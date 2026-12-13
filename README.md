# gemvc/mesh-sync

Decentralized, event-driven Registry synchronization for GEMVC Mesh.

**Technical Preview 0.1.0.** Not a production-scale cluster claim. Eventual consistency under documented delivery assumptions.

Protocol: [docs/PROTOCOL.md](docs/PROTOCOL.md). Impact: [docs/IMPACT.md](docs/IMPACT.md). Release: [docs/RELEASE-0.1.0.md](docs/RELEASE-0.1.0.md).

```bash
composer require gemvc/mesh-sync:0.1.0
```

Optional HTTP:

```bash
composer require gemvc/mesh-sync:0.1.0 gemvc/mesh-http:0.2.0
```

Production require: PHP `>=8.2`, `ext-openssl`, contracts `^0.4`, identity `^0.1.2`, registry `^0.1`. No `gemvc/library`. No circular dependencies. Registry works without this package.

Tick `SyncNode::tick()` from any worker or cron. No framework is required.
