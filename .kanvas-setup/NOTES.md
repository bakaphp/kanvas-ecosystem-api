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
