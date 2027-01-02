# Deploy host scripts

Run on the compose hosts, from the repo directory.

## How a deploy runs — `deploy-servers.yml` → `deploy.sh`

A push to `1.x` or `development` deploys that branch's own hosts. On `1.x` they go one after the other;
a failure stops the ones after it. To change a deploy step, edit `deploy.sh`: it ships with the code, so it takes effect on the same deploy.
Migrations run on `development` only; on `1.x` they are run by hand. To undo a release, revert on the
branch.

## Updating nginx and the PHP base image — `update-images.sh`

```bash
sh scripts/deploy/update-images.sh docker-compose.1.x.yml           # prod
sh scripts/deploy/update-images.sh docker-compose.development.yml   # dev
```

**A deploy never updates a base image.** `up -d` reuses whatever copy of a tag the host already
holds, so `nginx:latest` stays at the version first pulled and the PHP image keeps its old base until
someone runs this. Reach for it when nginx, PHP or a Debian package ships a fix.

It pulls `nginx:latest`, rebuilds the PHP image with `--pull`, then replaces only the running
containers whose image changed. Nothing changed means nothing restarts.

- **A changed PHP image restarts the API, every queue worker and the scheduler**, since they all run
  `php-app-image`. Same interruption as a deploy; pick the moment.
- **It does not change the PHP version.** The Dockerfiles pin `FROM php:x.y.z-cli`; a new PHP
  release is an edit to that line in both `1.x.Dockerfile` and `development.Dockerfile`.
- **`--no-cache` as a second argument** reruns the apt layers too. Needed for a Debian package fix
  when the php base tag did not move, because Docker otherwise reuses the cached layers.
- **Never swap its remove-then-create for `--force-recreate`.** The 1.x host runs docker-compose
  1.29, which dies with `KeyError: 'ContainerConfig'` recreating a container onto an image from a
  newer engine, and leaves the old container stopped and renamed.
- A config reload is not an upgrade: nginx keeps the old binary until its container is replaced.

## Replacing the workers on a deploy — `recreate-workers.sh`

```bash
COMPOSE="docker-compose -f docker-compose.1.x.yml" sh scripts/deploy/recreate-workers.sh
```

Called by the deploys of every host except queues for every `queue` and `scheduler` service.
Run it by hand on a host whose workers are missing.

- **Remove then create, for the same reason as above.** With `up --force-recreate` the failed
  recreate left workers stopped and others renamed `<id>_<name>`, each later deploy failed on the
  leftovers, and the hosts ran a handful of workers on days-old classes (`Call to undefined method
  AgentTaskSession::isAttended()`, 2026-12-10) while every run reported green.
- **It removes a service's containers by compose label after `rm`**, so a renamed leftover goes too.
  Workers only: a renamed `php` or `nginx` container is never touched.
- **It exits 1 when a worker service has no running container**, naming them. The workflow raises that
  at its end, after `octane:reload`, so a worker problem fails the run without skipping the API reload.
- **One container per service on docker-compose 1.29**, which ignores `deploy.replicas` without
  `--compatibility`. The script does not change that.
- The queues host still uses `docker restart` (in `deploy.sh`), which never recreates.

## `prune-stopped-containers.sh`

Called by every deploy. Removes this compose project's stopped containers and dangling images;
never delete from `/var/lib/docker` by hand.
