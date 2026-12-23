---
title: "Citadel setup"
description: "The four steps to wire a new app into Squire's release pipeline on Citadel: dashboard settings, lock files, executable bits, and the ./.env and ./.env.squire configuration files."
---

# Citadel setup

This page lists the numbered steps that connect a new app to the scripts Squire wrote: what to set in the dashboard, what to commit, and where the configuration lives. Finish the steps below, then read [The release script](release-script.md) to see what runs on every deploy, or run it on your computer first with [Parity](https://git.wayne.edu/enterprise-apps/parity).

## The steps

1. In the dashboard set the build script to `build.sh`, the health check to `["php","health.php"]`, and the Quick Update post-script to `./scripts/release.sh` (user `citadel`).
2. Commit `composer.lock`, and `package-lock.json`, `pnpm-lock.yaml` or `yarn.lock` if you have a frontend.
3. Mark the scripts executable in git. On Windows: `git update-index --chmod=+x build.sh scripts/*.sh deployments/*.sh`.
4. Set `SQUIRE_*` values in the app's `./.env` configuration file (below), not in a file in the repository. The dashboard has no environment field; its configuration-files step, after the wizard, writes `./.env` into the source tree. A Laravel app reads `./.env` already; a raw PHP app loads it with `vlucas/phpdotenv` (`Dotenv\Dotenv::createUnsafeImmutable($root)->safeLoad()`), so `getenv()` sees the values and a real environment variable wins.

## Switching an app that is already deployed

Citadel's update reads the public directory and the deployments directory from the previous deployment, but takes the health check from the new settings. Change them all in one reconfigure and the new health check runs against the old folders, fails, and Citadel rolls the app back. Switch in three passes instead:

1. Reconfigure with every new value except the health check. Keep the old health check.
2. Run Update Application, not Quick Update, which keeps the old container's environment. The new folders are now live and the first release hook runs.
3. Reconfigure again and change only the health check to `["php","health.php"]`.

If the menu offers Decommission Backup before a pass, run it first. A new app needs none of this.

## Executable bits

Citadel runs the scripts as files, so git must record them as executable. Step 3 above does that with `git update-index --chmod=+x`; the release script itself starts with `set -euo pipefail` and expects to run as the `citadel` user from the Quick Update post-script.

## ./.env

`./.env` is the app's own configuration, written into the source tree by the dashboard's configuration-files step (after the wizard; the wizard has no environment field). A Laravel app reads it already; a raw PHP app loads it with `vlucas/phpdotenv` (`Dotenv\Dotenv::createUnsafeImmutable($root)->safeLoad()`), so `getenv()` sees the values and a real environment variable wins.

## ./.env.squire

`./.env.squire` is Squire's file: the release options for `scripts/release.sh`. All of its values are optional. On Citadel, add `./.env.squire` as a configuration file (the configuration-files step after the wizard; the wizard has no environment field) and keep it out of git. `release.sh` reads the release options from it, and a variable already in the environment wins. The options are listed at the top of `scripts/release.sh` and in [Configuration](../reference/configuration.md).

> [!NOTE]
> [!IMPORTANT]
> Secrets (a database password, `APP_KEY`, an Oracle login) go in `./.env`, never in the repository, `build.sh` or a Dockerfile: the configuration-files step writes `./.env` into the source tree when the app deploys, so it never lands in an image layer. `build.sh` runs as root while the image builds, with no app source, so it must never fetch a secret either. See [Image hardening](image-hardening.md#secrets-files-at-run-time-never-in-a-layer).

> Two files, two owners. `./.env` is yours and the app reads it; `./.env.squire` is Squire's and the release script reads it. Neither belongs in git.

## Next

Read [The release script](release-script.md) for what `scripts/release.sh` does step by step, or [Parity](https://git.wayne.edu/enterprise-apps/parity) to run the same setup on your machine.
