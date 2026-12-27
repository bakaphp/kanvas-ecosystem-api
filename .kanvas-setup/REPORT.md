# PR #12914 verification

After fetch, HEAD and origin/agent/325 both pointed to `21be1c4aaa`. The
incoming log and diff were empty. No local commits needed rebasing and there
were no conflicts. Missing setup changes were reapplied directly on that tip.

Project grep (unique names, excluding the setup directory):
```text
kanvas-agent-493-bakaphp-kanvas-ecosystem-api
```

Credential grep across tracked setup files (matching line numbers only):
```text
compose.yaml: 18 20 32 33 35 42
setup.sh: 23 40 41 43 44 47 54 70
```
The assignment scan returned `setup.sh` (`$password` reads from `getenv`).
Review found no literal credentials. Compose uses variable references.

Two consecutive setup runs each reported `Nothing to migrate` 14 times.
No reseeding or volume resets. [NOTES.md](NOTES.md) records the untracked
test failure (exit 1) and removal. `./test.sh --testsuite=Baka --colors=never`:

```text
OK (393 tests, 910 assertions)
```

Docker resources: project PHP image and build cache, temporary PHP container
for app configuration, PHP, MySQL, Redis and Meilisearch services, default
network, `databases` and `dependencies` volumes, checkout and read-only app
configuration mounts. Other stacks were left alone.
