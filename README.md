# Forge Migrator

[![PHP 8.4+](https://img.shields.io/badge/PHP-8.4%2B-777BB4?logo=php&logoColor=white)](https://www.php.net)
[![Laravel 13](https://img.shields.io/badge/Laravel-13-FF2D20?logo=laravel&logoColor=white)](https://laravel.com)
[![License: MIT](https://img.shields.io/badge/License-MIT-green.svg)](LICENSE)

**Move a Laravel site from one [Laravel Forge](https://forge.laravel.com) server to another: rehearsed first, verified table by table, and with a way back at every stage.**

Forge has no "move site" button. By hand, the job is to recreate the site, its `.env`, deployment script, scheduler, Horizon and queue workers on the new server, then dump and import the database while the site is down, and hope nothing was missed.

Forge Migrator is a small Laravel app that you run yourself. It does that job through the Forge API and SSH. You pick a site and the server it should move to, and the tool:

- **Rehearses first.** It builds the whole site on the new server and imports a trial copy of the database while the old site stays live. You can browse the result before there is any downtime.
- **Keeps the new site dormant until cutover.** A copy of production, running on the production `.env`, would send real emails a second time if its scheduler or queue workers ran. They stay off until the old site is confirmed down.
- **Verifies the database copy.** It compares exact row counts for every table after each copy. At cutover it also compares table checksums and checks that the old database did not change while it was being copied.
- **Always leaves a way back.** You can abort during the cutover or roll back after it. The tool never deletes the old site, its files or its database.
- **Works behind Cloudflare.** Behind a proxy, DNS cannot show which server visitors reach, so the tool finds out with a real request.
- **Says what it cannot copy.** Whatever Forge's API does not expose is listed for you to do by hand.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/screenshots/rehearsal-dark.png">
  <img src="docs/screenshots/rehearsal-light.png" alt="The page of a migration after its rehearsal: 22 steps, from re-reading the old site to testing the new one, each with a tick and the time it took.">
</picture>

<sub>A finished rehearsal. All screenshots show example data.</sub>

> [!WARNING]
> This tool takes production sites offline, and it is young. It has moved one real production site from start to finish. Aborting, rolling back and several kinds of site have so far only been run against a fake Forge in the test suite. Read [How far it has been tested](#how-far-it-has-been-tested), and rehearse with a site you can afford to lose before you trust it with one you cannot.

Forge Migrator is an independent project. It is not affiliated with or endorsed by Laravel.

**Contents:** [Is it right for your site?](#is-it-right-for-your-site) · [How a migration goes](#how-a-migration-goes) · [Getting started](#getting-started) · [What is copied](#what-is-copied) · [Good to know](#good-to-know) · [Safety](#safety) · [Running it for a team](#running-it-for-a-team) · [Configuration](#configuration) · [How far it has been tested](#how-far-it-has-been-tested) · [Contributing](#contributing)

## Is it right for your site?

The tool moves a site that:

- is a Laravel application which Forge deploys from a git repository (GitHub, GitLab, Bitbucket or a custom host)
- keeps its data in a MySQL database on the same server as the site
- is moving to another server in the same Forge organisation, where the site's PHP version and MySQL are already installed

Zero-downtime deployments are supported. So are isolated sites, although those have not yet been tried against real Forge.

It does not move:

- a site deployed by Envoyer, or a site that is not Laravel
- a MariaDB or PostgreSQL database, a database on another host, or a site configured through `DB_URL`
- **files uploaded to the server's disk.** Files outside git are copied only if you tick them on the review screen, and only during the rehearsal. Anything written after that stays on the old server. Sites that keep uploads in object storage are not affected.
- **the contents of Redis.** Queues are drained before the final copy. Cache and sessions start empty on the new server, so if sessions live in Redis on the old server, everyone is signed out.

You do not have to work this out yourself. Before anything is changed, the review runs about forty checks against Forge and both servers, and the tool refuses to start if the site does not fit.

## How a migration goes

| Stage | What the tool does | The old site | Way back |
|---|---|---|---|
| **1. Review** | Reads the site from Forge and both servers, runs its checks, and shows what will be copied, what will not, and every change to the `.env`. | Live. Nothing changes, except that the tool's SSH key is added to both servers when you ask for the server checks. | Nothing to undo. |
| **2. Rehearsal** | Creates the database, its user and the site on the new server, writes the `.env`, deploys, imports a trial copy of the data, clones the SSL certificate and tests the result. The new site stays dormant: no scheduler, Horizon, workers, cron entries or push-to-deploy. | Live, and only read. | **Discard** deletes what the migration created on the new server, and nothing else. |
| **3. Final cutover** | Redeploys the new site. Then it puts the old site into maintenance mode, drains its queues, stops its workers, copies the database again and verifies it, brings the new site up and switches its background work on. | In maintenance mode from here on. | **Abort**, until the new site starts going live: the old site comes back up with everything restored. |
| **4. Switch DNS** | You point DNS, or Cloudflare, at the new server. The tool checks where visitors end up and then issues Let's Encrypt certificates. | Still in maintenance mode. Visitors see its 503 page until they reach the new server. | **Roll back** stops the new site, saves a dump of its database to a file and brings the old site back up. |
| **5. Complete** | Marks the migration finished. It can also switch off the old site's scheduler and Horizon, so that nobody restarts them on stale data by accident. | Still there, with its database, for you to delete in Forge when you are sure. | None. Rolling back is no longer offered. |

The rehearsal can be run as often as you like. It also times the trial copy of the database, which tells you the downtime to expect: that copy, plus a few minutes, plus however long DNS takes.

A rollback brings the old site back with its data as it was when it went down. Anything written on the new site since then is only in the saved dump, for you to reconcile by hand.

## Getting started

### Requirements

On the machine that runs the tool:

- PHP 8.4 or newer with Composer
- Node 22 (22.18 or newer) or Node 24 (24.11 or newer), to build the front end
- `ssh`, `ssh-keygen` and `bash`
- outbound SSH to every Forge server it should migrate between
- a Forge API token and the slug of your Forge organisation

The tool is developed and run on Linux. Nothing in it is specific to Linux, but macOS is untested and Windows would need WSL.

### Install

Clone this repository, then from its folder:

```bash
composer setup
```

That installs the PHP and Node dependencies, creates `.env` and an SQLite database, and builds the front end. Then add your Forge details to `.env`:

```dotenv
FORGE_API_TOKEN=your-token
FORGE_ORGANIZATION=your-organisation-slug
```

The organisation is the slug that appears in Forge URLs. If you get it wrong, the next command lists the organisations your token can see.

```bash
php artisan migrator:install   # generates the tool's own SSH key and checks the Forge connection
php artisan migrator:user      # creates your login (there is no sign-up page)
composer dev                   # web server on http://localhost:8000, plus the queue worker that runs migrations
```

To see what the tool sees without changing anything, use the read-only probe:

```bash
php artisan migrator:probe                        # list servers
php artisan migrator:probe 123                    # list a server's sites
php artisan migrator:probe 123 456 --target=789   # one site, plus the checks against server 789
```

### Your first migration

1. **New migration.** Choose the server the site is on, the site, and the server it should move to.
2. **Review.** Read the checks, then run the server checks. That adds the tool's SSH key to both servers through Forge, which is the only change made before the rehearsal. Tick any files outside git that the site needs, such as Passport keys or a service-account file.
3. **Start the rehearsal.** It takes a few minutes and does not touch the old site. Afterwards the page shows a line for your hosts file, so that you can open the new site in a browser before DNS moves. The new site runs on the real `.env`, so anything a page request triggers there, such as an email or a payment call, is real.
4. **Start the final cutover** when you are ready for the downtime. You type the domain to confirm.
5. **Switch DNS** to the new server's IP address, which the page shows. Use **Check where visitors go**, then issue the Let's Encrypt certificates.
6. Work through the **To do by hand** list, then **Mark complete**. Delete the old site in Forge when you no longer need a way back.

<details>
<summary>What the review screen looks like</summary>
<br>
<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/screenshots/review-dark.png">
  <img src="docs/screenshots/review-light.png" alt="The review screen: two warnings and eight passed checks, followed by the list of what will be copied during the rehearsal and what only at the final cutover.">
</picture>
</details>

## What is copied

| When | What |
|---|---|
| **Rehearsal** | Site settings (PHP version, web and root directory, isolation, zero-downtime deployments, shared paths, repository and branch) · alias domains · the `.env`, with only the database connection changed · the deployment script · Composer and npm credentials · redirect rules · Octane, Reverb and Inertia SSR · the SSL certificate, cloned · a trial copy of the database · the files outside git that you ticked |
| **Final cutover** | A fresh copy of the database · the scheduler · cron entries · Horizon · Pulse · background processes · push-to-deploy · deployment webhooks · heartbeats |
| **After DNS has moved** | Let's Encrypt certificates, in place of the cloned ones, which do not renew · the health check, when you mark the migration complete |

Forge's API does not expose the following, so the tool lists them for you to do by hand:

- passwords of password-protected paths
- deployment notification channels (Slack, Discord, Telegram, email)
- the `.env` encryption key
- hand-made edits to the Nginx configuration
- the deploy hook URL and heartbeat URLs, which are new on the new site
- allow-lists at third parties, because the site's outbound IP address changes

## Good to know

### The database copy

The dump runs on the old server and is piped straight into the import on the new one (`mysqldump … | gzip` over SSH into `gunzip | mysql`), under the new site's own database user. The data passes through the machine that runs the tool and is never written to disk on the way. `DEFINER` clauses are removed, so views, triggers, routines and scheduled events belong to the new user. A copy has one hour to finish.

After every copy the tool compares both sides: tables, exact row counts, and the number of views, triggers, routines and events. At the final cutover it also checks that the old database did not change while it was being copied, and it compares a checksum of every table when both servers run the same MySQL version.

If the old site connects as Forge's shared `forge` database user, whose password on the new server is different, the tool creates a dedicated user for the database and changes `DB_USERNAME` to match.

If the database has **triggers or stored functions** and MySQL on the new server has binary logging on, MySQL refuses to let an ordinary user create them (error 1419). The rehearsal stops at the import and says so. The fix is one statement, run once on the new server as a MySQL administrator:

```sql
SET PERSIST log_bin_trust_function_creators = 1;
```

Then retry the step.

### When the tool stops and asks

A step that needs a person says what it needs and waits. **Check again** runs it again. **Continue** goes on regardless, where that is safe.

- **The site clones with a deploy key.** The rehearsal shows a new public key to add to the repository.
- **The old site is not on the latest commit**, so a deployment on the new server would be a release that nobody has tried.
- **Jobs are still queued on the old site** after the drain ran out of time.
- **Forge's API refuses a background process.** Its description allows only `root` and `forge` as the user of a process, which would rule out the workers of an isolated site. If Forge refuses one at go-live, the tool starts everything else and lists the processes for you to create by hand. The review warns about this beforehand.
- **Redis on the new server cannot be cleared** at cutover. You can go on and clear the new site's cache by hand afterwards.
- **The DNS TTL is longer than five minutes** at the start of the final cutover. Lower it first, or continue and accept that some visitors see the maintenance page for longer.
- **Visitors do not reach the new server yet** when you ask for certificates. The step says, name by name, what it found and what to change.

The tool stops outright, before changing anything, if Forge describes the state of an integration in a word it does not know. Guessing "off" could leave Horizon uncopied or count a busy site as dormant.

A failed step can be retried. Each step first looks for what it already created, so a retry does not make duplicates.

### Behind Cloudflare or another proxy

A name that resolves to neither server has something in front of it. If the addresses are in [Cloudflare's published ranges](https://www.cloudflare.com/ips/), the tool says Cloudflare. Anything else it calls a proxy, which covers CDNs and load balancers too.

For such a name you make the switch at the proxy, not in public DNS. In Cloudflare, change the A record to the new server's IP address and leave it proxied. That takes effect within seconds, and public DNS goes on showing Cloudflare's addresses whichever server is behind them.

So DNS cannot show whether the switch has been made, and the tool asks directly. It places a file with a random name in the new site's web directory (`.well-known/forge-migrator/<random>.txt`), requests it through the public name over HTTP and then HTTPS, and removes it again. Only the new server has that file, so getting it back proves that visitors end up there.

| A request through the name | The tool concludes |
|---|---|
| returns the file | visitors reach the new server |
| answers 503 | the proxy still sends visitors to the old server, which is showing its maintenance page |
| answers anything else | visitors do not reach the new server |
| is refused with 401, 403 or 429, or gets no answer | it cannot tell: a firewall rule or bot protection at the proxy may have turned the tool away |

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/screenshots/cloudflare-dark.png">
  <img src="docs/screenshots/cloudflare-light.png" alt="The certificates step waiting: both names are behind Cloudflare and a request for each answered 503 from the old server. The step says what to change in Cloudflare and offers Check again and Continue.">
</picture>

When the tool cannot tell, or you know better, **Continue** skips the check. Nothing is lost by that: if Let's Encrypt cannot reach the site either, Forge reports the certificate as failed and the step says so.

Let's Encrypt certificates are issued by HTTP request (HTTP-01), which passes through a proxy like any other request. The new site already answers HTTPS with the certificate cloned during the rehearsal, so a proxy that checks the origin's certificate, such as Cloudflare in "Full (strict)" mode, has a valid one to check from the moment the address changes.

Behind a proxy, a long TTL on the public record does not hold up the cutover, because it plays no part in the switch. To roll back, change the address at the proxy back to the old server.

### Redis on another host

If the site's `REDIS_HOST` is not the server itself, the old and the new site use the same Redis, because the `.env` is copied as it is. The review warns about this. The tool then leaves that Redis alone: it does not check for clashing keys and does not clear anything at cutover. Be careful with a rehearsed site in that setup. A job it queues is run by the live site's workers, and deploying it restarts the live site's Horizon.

## Safety

What the tool changes on the old server is limited, and abort and roll back restore all of it:

- maintenance mode on, and push-to-deploy off
- its background processes stopped
- cron entries that call artisan directly removed, because maintenance mode does not hold those back
- a one-off queue worker run to drain the queues

It also adds its own SSH key to both servers, and when you mark a migration complete it switches off the old site's scheduler and Horizon if you tick that box. It never deletes the old site, its files or its database.

The code enforces these rules as well:

- The new site is made dormant as soon as it exists, before it is given the production `.env` or any data, and again at the end of the rehearsal.
- Nothing that does background work is switched on for the new site outside the last steps of the final cutover. Those steps refuse to run unless the old site is confirmed down: Forge must report maintenance mode **and** a request sent straight to the old server's IP address must answer 503.
- The new database is emptied only when the migration has not gone live, the two MySQL servers report different server ids, and the new site is in maintenance mode or not yet deployed.
- The old database is fingerprinted (row count and checksum per table) before and after the final copy. If it changed, something is still writing to it and the run stops.
- The `.env` is checked before it is written and read back afterwards. Nothing but the database connection may differ from the old site's file.
- Database passwords are sent to servers on stdin, into a temporary file readable only by its owner, and never appear on a command line. The stored copy of the site's `.env` and the migration's state are encrypted. Known secrets are masked in step logs.
- Requests to Forge are kept under 50 a minute and back off when Forge says to.

## Running it for a team

Running the tool on your own machine is fine for trying it out. For real migrations, put it on a server: the worker has to keep running until a run finishes, and the database copy flows through the machine the tool runs on.

To deploy it with Forge:

1. Create a site for the tool on one of your servers and deploy this repository. Use MySQL or SQLite. Set `APP_ENV=production`, `APP_DEBUG=false` and `APP_URL`.
2. Put `FORGE_API_TOKEN` and `FORGE_ORGANIZATION` in the site's environment.
3. Leave `QUEUE_CONNECTION=database`, `CACHE_STORE=database` and `DB_QUEUE_RETRY_AFTER=7500`. The retry time must stay above the job timeout of 7200 seconds, or a long migration would be started a second time.
4. Run once on the server, as the site's user: `php artisan migrator:install`, then `php artisan migrator:user`.
5. Switch on the **Laravel scheduler** for the site. Every five minutes it checks that the old copy of each cut-over site is still down, and it marks runs whose worker died.
6. Add a **background process** for the site: `php artisan queue:work --tries=1 --timeout=7200`, one process, with a stop wait of at least 60 seconds.
7. Keep `queue:restart` out of the tool's own deployment script while a migration is running. A run interrupted in the middle of a step is marked as stopped and has to be continued by hand.

The **System** page shows whether Forge, the SSH key, the scheduler and the worker are all in place.

### Security

Treat the place where the tool runs as you would treat Forge itself. It holds:

- **a Forge API token**, with whatever access to your servers and sites it was created with
- **an SSH private key**, in `storage/app/private/migrator/`, which can sign in to every server the tool has been used on
- **a copy of each migrated site's `.env`**, encrypted with the tool's `APP_KEY`

Anyone who can sign in to the tool can take a site down. Keep the logins few, and switch on two-factor authentication or a passkey under Settings.

The tool adds its public key to a server through Forge the first time a migration needs that server. The key is named `forge-migrator`, or `forge-migrator-<user>` for the unix user of an isolated site. Remove those keys in Forge when you no longer want the tool to reach a server. Host keys are recorded on first connection in a `known_hosts` file of the tool's own.

If you find a security problem, please report it privately through the repository's **Security** tab and not in a public issue.

## Configuration

Everything is set in `.env`. Only the first two are required.

| Variable | Default | Purpose |
|---|---|---|
| `FORGE_API_TOKEN` | | Forge API token |
| `FORGE_ORGANIZATION` | | Slug of the Forge organisation whose servers the tool works with |
| `FORGE_REQUESTS_PER_MINUTE` | `50` | Ceiling the tool keeps to. Forge allows 60 a minute per user. |
| `FORGE_POLL_INTERVAL` | `5` | Seconds between looks while waiting for Forge to finish something |
| `FORGE_HTTP_TIMEOUT` | `30` | Seconds before a request to Forge is given up |
| `MIGRATOR_MAX_DNS_TTL` | `300` | A DNS TTL above this, in seconds, pauses the final cutover |
| `MIGRATOR_SSH_KEY_NAME` | `forge-migrator` | Name of the tool's key in Forge |
| `MIGRATOR_SSH_KEY_PATH` | `storage/app/private/migrator/id_ed25519` | Where the private key is kept |
| `MIGRATOR_KNOWN_HOSTS_PATH` | `storage/app/private/migrator/known_hosts` | Where server host keys are recorded |
| `DB_QUEUE_RETRY_AFTER` | `7500` | Must stay above the job timeout of 7200 seconds |

Timeouts for individual operations, such as the hour allowed for a database copy, are in [`config/migrator.php`](config/migrator.php).

## How far it has been tested

There are three levels of evidence, and it matters which one covers the part you rely on.

**Automated tests.** Every pipeline (rehearsal, final cutover, abort, roll back, certificates, complete, discard) runs end to end against a fake Forge and fake servers, including failures half-way and retries. The fake Forge was built from Forge's published OpenAPI description and corrected against what the real API returned. No test talks to Forge or to a server.

**Real software on a development machine.** These ran against real MySQL, Redis, git and bash, through a stand-in for `ssh`:

<details>
<summary>What was tried</summary>

- the database copy between two separate MySQL 8.0 servers: 200,000 rows, foreign keys, a view, a trigger, a procedure, a function and a scheduled event, emoji, binary data and awkward table names. Row counts and checksums matched, and so did an independent hash of the contents.
- a second copy over a database that was already filled; a failure on either side failing the copy; a write or an in-place update on the old database being detected
- the dump kept by a rollback, taken as the site's own database user, and restoring it
- reading a real Laravel 13 application's configuration (Redis prefix and databases, queue settings, Horizon supervisors), its health and its queue sizes
- draining the Redis queues of an application in maintenance mode, and reporting what is left behind (delayed jobs)
- the Redis clash check and the purge by key prefix, with another site's keys in the same Redis left alone
- listing and copying files that are not in git, for a site deployed in place and for a zero-downtime site, where `storage/` is a link out of the release and git sees nothing behind it
- the "is this server answering 503?" request, pinned to an IP address, including a bare domain that redirects to `www`
- placing the test file under a site's web directory and removing it again

</details>

**Real Forge: one production site, from review to complete** (December 2026). It was a zero-downtime Laravel site on MySQL 8.4 behind Cloudflare, running as `forge` and cloned from GitHub over HTTPS. Its queue, cache and sessions were in the database, and it had no scheduler, Horizon, background processes, cron entries, alias domains or health check. Every run finished without a failed step:

- **Review:** reading the site through the API, installing the tool's SSH key through Forge, SSH to both servers, and a structure-only test dump.
- **Rehearsal:** creating the database, its user and the site; writing the `.env` and reading it back; a deployment; cloning the certificate to the site on the other server, after which an HTTPS request sent to the new server's IP address answered 200. Forge switched nothing on by itself when it created the site.
- **Final cutover:** push-to-deploy off and maintenance mode on for the old site, confirmed by a 503 from a request sent to its IP address; the final database copy, with row counts and checksums matching on all 27 tables; the new site brought up; push-to-deploy on.
- **After the A record was changed in Cloudflare:** the test file came back through the public name, and Forge issued a Let's Encrypt certificate through Cloudflare's proxy in under a minute.
- **Complete,** with nothing on the old site to switch off.

**Not yet tried against real Forge** is whatever that one site did not need. Try these with a throwaway site before you rely on them:

<details>
<summary>What has only been run against the fakes</summary>

- abort, roll back and discard
- switching on a scheduler, Horizon, Pulse, background processes, cron entries, webhooks and heartbeats at go-live, and stopping the old site's processes
- draining Redis queues and clearing Redis on Forge servers
- alias domains, redirect rules, Composer and npm credentials, Octane, Reverb, Inertia SSR and a health check
- copying files that are not in git between real servers
- the visitor check when the proxy still points at the old server or refuses the request, and with any proxy other than Cloudflare. Only the "reached the new server" answer has been seen for real.
- whether creating a site runs a first deployment by itself
- creating a site with a supplied deploy key pair
- how Forge describes an isolated site, and one whose application sits in a subdirectory of the repository
- whether a background process may run as an isolated site's user, and whether start, stop and restart work on processes that belong to a site or an integration
- the state of an integration that is switched on or half-way. The tool reads true / false, on / off, enabled / disabled, active / inactive and running / stopped, and stops on anything else.
- whether `/etc/supervisor/conf.d/daemon-<id>.conf` is readable by the `forge` user. It is used to copy a process's stop wait, start seconds and stop signal; defaults are used and flagged if it is not.
- whether MySQL on Forge servers lets an ordinary user create triggers and stored functions (see [The database copy](#the-database-copy))

</details>

If you run a migration that covers one of these, an issue saying how it went is the most useful thing you can contribute.

## Contributing

Reports from real migrations are especially welcome, whether they went well or not. Include the log of the step that surprised you. Secrets the tool knows about are masked in logs, but read it through before you post it.

To work on the code:

```bash
composer setup
./vendor/bin/pest          # the test suite
./vendor/bin/pint --test   # code style
```

Where things are:

| Path | What lives there |
|---|---|
| `app/Forge/` | The Forge API client: pagination, throttling, waiting for Forge to finish |
| `app/Ssh/` | SSH connections and the scripts that run on servers: database copy, reading an application, Redis |
| `app/Migration/Steps/` | One class per step of a migration |
| `app/Migration/Pipelines.php` | Which steps make up a rehearsal, a final cutover and so on, and in which order |
| `app/Migration/Preflight.php` | The checks on the review screen |
| `tests/Support/` | The fake Forge and fake servers that the tests run against |

A change to a step should come with a test that runs the pipeline against the fakes. A test that makes a real request or starts a real process fails by design.

## License

Forge Migrator is open-source software released under the [MIT License](LICENSE).

Laravel, Laravel Forge and Cloudflare are trademarks of their respective owners. This project is not affiliated with any of them.
