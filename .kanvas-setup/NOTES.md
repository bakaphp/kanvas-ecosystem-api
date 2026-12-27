# Docker-only Baka verification

Run from `.kanvas-setup/` with Bash, Git, tar and Docker Compose:

```sh
./setup.sh
./setup.sh
./test.sh --testsuite=Baka --colors=never
```

Both setup runs succeeded. The first built `development.Dockerfile`, generated
the ignored local `.env` from `../.env.example`, started MySQL, Redis and
Meilisearch, installed Composer dependencies in Docker and initialized the
databases. The second reused the credentials and database volume, skipped
seeding and reported no pending migrations.

PHP reads the live checkout, including `phpunit.xml`, at `/var/www/html`.
Source edits need only another `./test.sh` run. Composer installs into a named
`vendor` volume, and the app's `.env` is a read-only mount of `.kanvas-setup/.env`.
Rerun setup after dependency or migration changes. For simultaneous checkouts,
use a distinct Compose project name per checkout for both scripts.

Serial PHPUnit 12.5.22 on PHP 8.5.14: **393 tests passed, 910 assertions,
0 failures, 0 errors, 0 skipped** in both the fresh clone and the job worktree.
PHPUnit printed a temporary marker from `app/Providers/AppServiceProvider.php`
in the clone without rebuilding. The file was restored. No tests required an
outside account. No filters or exclusions were added.

PHPUnit reported 144.50 MB. PHP and Composer limits were 2 GiB each. Container
limits on the 6 GB Docker machine: PHP 3 GiB, MySQL 1 GiB, Redis 256 MiB and
Meilisearch 512 MiB. MySQL's buffer pool and Meilisearch's indexing budget were
256 MiB each.

Push to origin: not attempted. Kanvas handles publication, so there was no Git
refusal or error to report.
