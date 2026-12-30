# Docker-only Baka verification

Only ONE Kanvas backend job can run at a time on this machine, whichever agent runs it: Docker has 6 GB.

Run from `.kanvas-setup/` with Bash, Git, tar and Docker Compose:

```sh
./setup.sh
./setup.sh
./test.sh --testsuite=Baka --colors=never
```

Compose project: `kanvas-agent-<agent id>-bakaphp-kanvas-ecosystem-api`. `project.sh` reads the id
from the checkout's path, so each agent has its own containers and database.
Setup keeps project-specific `.env` and `.app.env` files under
`~/.kanvas/agents/<agent id>/` outside the checkout. It seeds only an empty main
database. Subsequent runs reuse credentials and apply pending migrations.

All agents and jobs share `kanvas-ecosystem-api-php:<hash>`. `project.sh` exports
`KANVAS_PHP_IMAGE` using the first 12 hex digits of SHA-256 over the relative paths
and contents of `development.Dockerfile` and every file under `docker/`, sorted by
path with `LC_ALL=C`. Setup skips the build if the tag exists. Otherwise it takes
an atomic directory lock at `~/.kanvas/kanvas-ecosystem-api-php.lock` and checks
again before building. The lock is released on exit. Waiters time out after 30
minutes; only remove a stale lock after confirming no build is active.

Only a new build runs `docker builder prune --keep-storage 10GB -f` to trim the
machine's build cache. Setup then checks running and stopped containers with
`docker ps -a` and tries plain `docker rmi` only on unused older tags in this
repository. Cleanup failures warn and setup continues. Never force removal or
clean up other images (including per-agent `*-php:local`), containers or volumes.
To force a rebuild when the tag is unused, run `source ./project.sh` in Bash,
then `docker rmi "$KANVAS_PHP_IMAGE"` and `./setup.sh`.

The image's baked-in app code can be older than this checkout. The checkout is
the source of truth: setup mounts its `database/seeders/AppSeeder.php` read-only
to extract the fixture key when generating the app environment. Containers,
`databases` and `dependencies` volumes, and credentials remain per-agent.

PHP reads the live checkout, including `phpunit.xml`, at `/var/www/html`.
Source edits need only another `./test.sh` run. Composer installs into a named
`dependencies` volume, and the app's `.env` is a read-only mount of the external
app file. Rerun setup after switching checkouts or changing dependencies or
migrations. PHPUnit accepts `--testsuite`, `--filter` and repo-relative paths.

Live mount proof: `./test.sh --filter=testLiveMount .kanvas-setup/LiveMountTest.php`
detected the untracked failing test without rebuilding. PHPUnit exited 1;
the temporary file was removed afterwards.

PHPUnit reported 142.50 MB. PHP and Composer limits were 2 GiB each. Container
limits on the 6 GB Docker machine: PHP 3 GiB, MySQL 1 GiB, Redis 256 MiB and
Meilisearch 512 MiB. MySQL's buffer pool and Meilisearch's indexing budget were
256 MiB each.
