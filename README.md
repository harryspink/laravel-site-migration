# Forge Migrator

Moves a Laravel site from one Laravel Forge server to another in the same Forge organisation.

You pick the site and the server it should move to. The tool rebuilds the site on the new server through the Forge API, copies the MySQL database over SSH, and walks you through the cutover. It never deletes anything on the old server.

It is built for sites that:

- are Laravel applications deployed by Forge from a git repository (not Envoyer)
- keep their MySQL database on the same server as the site
- keep no uploaded files on the server (object storage or none)
- use Redis only for cache, sessions and queues that are safe to lose

## How a migration goes

| Stage | What happens | Downtime |
|---|---|---|
| **Review** | The tool reads the site from Forge and runs checks. Nothing is changed. Server checks (which install the tool's SSH key) start only when you ask for them; after that, **Check again** repeats them too. | none |
| **Rehearsal** | Creates the database, database user and site on the new server, writes the `.env` with the new database details, deploys, imports a trial copy of the data and clones the SSL certificate. The new site's scheduler, Horizon, workers, cron entries and push-to-deploy stay off. | none |
| **Final cutover** | Redeploys the new site, then puts the old site into maintenance mode, drains its queues, stops its workers, takes a fresh copy of the database, verifies it table by table, brings the new site up and switches its background work on. | from maintenance mode until DNS has moved |
| **DNS** | You send visitors to the new server: by pointing DNS at it or, behind Cloudflare or another proxy, by changing the address there. The tool checks where visitors end up and then issues Let's Encrypt certificates. | |
| **Complete** | Optionally switches off the old site's scheduler and Horizon. The old site and database stay in place for you to delete in Forge. | |

At any point before the new site starts going live you can **abort**, which brings the old site back up with everything restored. After that you can **roll back**, which stops the new site, saves a dump of its database to a file on the new server and brings the old site back up. Before cutover you can **discard**, which deletes only what the migration created on the new server.

Rehearsal can be run as often as you like.

### What is copied

Site settings (PHP version, web and root directory, isolation, zero-downtime deployments, shared paths, repository and branch), alias domains, the `.env`, the deployment script, Composer and npm credentials, redirect rules, Octane / Reverb / Inertia SSR, the SSL certificate, the database, and any files not in git that you tick on the review screen.

At the final cutover only: the scheduler, cron entries, Horizon, Pulse, background processes, push-to-deploy, deployment webhooks and heartbeats.

### The database copy

The dump runs on the old server and is piped straight into the import on the new one (`mysqldump … | gzip` over SSH into `gunzip | mysql`), under the new site's own database user. Nothing is written to disk on the way. `DEFINER` clauses are removed, so views, triggers, routines and scheduled events belong to the new user.

After every copy the tool compares both sides: tables, exact row counts, and the number of views, triggers, routines and events. At the final cutover it also checks that the old database did not change while it was being copied, and compares a checksum of every table when both servers run the same MySQL version.

If the database has **triggers or stored functions** and MySQL on the new server has binary logging on, MySQL refuses to let an ordinary user create them (error 1419). The rehearsal stops at the import and says so. The fix is one statement, run once on the new server as a MySQL administrator:

```sql
SET PERSIST log_bin_trust_function_creators = 1;
```

Then retry the step.

### Where the tool pauses and asks

A step that needs a person shows what it needs and waits. **Check again** runs it again; **Continue** goes on regardless where that is safe.

- **The site clones with a deploy key.** The rehearsal shows a new public key to add to the repository.
- **The old site is not on the latest commit**, so a deploy on the new server would be a release nobody has tried.
- **Jobs are still queued on the old site** after the drain ran out of time.
- **Forge's API refuses a background process.** Its description allows only `root` and `forge` as the user of a process, which would rule out the workers of an isolated site. If Forge refuses one at go-live, the tool starts everything else, then lists the processes for you to create by hand in Forge. The review screen warns about this beforehand.
- **Redis on the new server cannot be cleared** at cutover. You can go on and clear the new site's cache by hand afterwards.
- **The DNS TTL is longer than five minutes** (`MIGRATOR_MAX_DNS_TTL`) at the start of the final cutover, for a name that points straight at the old server. Behind a proxy the TTL plays no part and the cutover does not stop for it.
- **Visitors do not reach the new server yet** when you ask for certificates. The step says, name by name, what it found and what to change. **Continue** asks Forge for the certificates anyway.

It stops outright, before changing anything, if Forge describes an integration's state in a word it does not know. Guessing "off" could leave Horizon uncopied or count a busy site as dormant.

### Behind Cloudflare or another proxy

A name that resolves to neither server has something in front of it. If the addresses are in Cloudflare's published ranges the tool says Cloudflare; anything else it calls a proxy (a CDN or load balancer counts). The ranges are a list in `app/Support/Cloudflare.php`, copied from cloudflare.com/ips in December 2026.

For such a name the switch is made at the proxy, not in public DNS. In Cloudflare, change the A record to the new server's IP and leave it proxied. That takes effect within seconds, and public DNS goes on showing Cloudflare's addresses whichever server is behind them.

So DNS cannot show whether the switch has been made, and the tool asks directly instead. It places a file with a random name under the new site's web directory (`.well-known/forge-migrator/<random>.txt`), requests it through the public name over HTTP and then HTTPS, and removes it again. Only the new server has that file, so getting it back proves that visitors end up there. **Check where visitors go** on the migration's page does this, and so does the certificates step before it asks Forge for anything.

| A request through the name | The tool concludes |
|---|---|
| returns the file | visitors reach the new server |
| answers 503 | the proxy still sends visitors to the old server (its maintenance page) |
| answers anything else | not the new server |
| is refused with 401, 403 or 429, or gets no answer | it cannot tell: a firewall rule or bot protection at the proxy may have turned the tool away |

When it cannot tell, or you know better, **Continue** on the certificates step skips the check. Nothing is lost by that: if Let's Encrypt cannot reach the site either, Forge reports the certificate as failed and the step says so.

Let's Encrypt certificates are issued by HTTP request (HTTP-01), which passes through a proxy like any other request. The new site already answers HTTPS with the certificate cloned at the rehearsal, so a proxy that checks the origin's certificate (Cloudflare's "Full (strict)") has a valid one to check from the moment the address changes.

To roll back, change the address at the proxy back to the old server.

### Redis on another host

If the site's `REDIS_HOST` is not the server itself, the old and the new site use the same Redis, because the `.env` is copied as it is. The review screen warns about it. The tool then leaves that Redis alone: no clash check, no purge at cutover. Be careful with a rehearsed site in that setup: a job it queues is run by the live site's workers, and deploying it restarts the live site's Horizon.

### What is not copied

Forge's API does not expose these, so the tool lists them for you to do by hand:

- passwords of password-protected paths
- deployment notification channels (Slack, Discord, Telegram, email)
- the `.env` encryption key
- hand-made edits to the Nginx configuration
- the deploy hook URL and heartbeat URLs, which are new on the new site

## Requirements

- PHP 8.4, Composer, Node 20+
- `ssh` and `ssh-keygen` on the machine that runs the tool
- outbound SSH from that machine to every Forge server it should migrate between
- a Forge API token (API v2) and the organisation's slug

## Local setup

```bash
composer install
npm install && npm run build
cp .env.example .env && php artisan key:generate
touch database/database.sqlite && php artisan migrate

# in .env
FORGE_API_TOKEN=...
FORGE_ORGANIZATION=your-organisation-slug

php artisan migrator:install     # generates the tool's SSH key and checks the Forge connection
php artisan migrator:user        # creates a login (there is no sign-up page)

php artisan serve
php artisan queue:work --timeout=7200 --sleep=1    # in a second terminal: runs the migrations
```

`php artisan migrator:probe` is a read-only way to see what the tool sees:

```bash
php artisan migrator:probe                      # list servers
php artisan migrator:probe 123                  # list a server's sites
php artisan migrator:probe 123 456 --target=789 # one site, plus the Forge-only checks against server 789
```

## Deploying on Forge

1. Create a site for the tool on one of your servers and deploy this repository. Use MySQL or SQLite; set `APP_ENV=production`, `APP_DEBUG=false` and `APP_URL`.
2. Put `FORGE_API_TOKEN` and `FORGE_ORGANIZATION` in the site's environment.
3. Leave `QUEUE_CONNECTION=database`, `CACHE_STORE=database` and `DB_QUEUE_RETRY_AFTER=7500`. The retry time must stay above the job timeout of 7200 seconds, or a long migration would be started a second time.
4. Run once on the server, as the site's user: `php artisan migrator:install`, then `php artisan migrator:user`.
5. Switch on the **Laravel scheduler** for the site. It runs `migrator:watch` every five minutes, which checks that the old copy of each cut-over site is still down and marks runs whose worker died.
6. Add a **background process** for the site: `php artisan queue:work --timeout=7200 --sleep=1`, one process, with a stop wait of at least 60 seconds.
7. Do not put `queue:restart` in the tool's own deployment script while a migration is running: a run interrupted mid-step is marked as stopped and has to be continued by hand.

The **System** page shows whether Forge, the SSH key, the scheduler and the worker are all in place.

The private key stays in `storage/app/private/migrator/`. The public key is added to a server through Forge the first time a migration needs that server, under the name `forge-migrator`, and for the site's own unix user as `forge-migrator-<user>` when the site is isolated. Remove those keys in Forge when you no longer want the tool to reach a server.

Anyone who can sign in to the tool can take a site down. Keep the logins few and switch on two-factor authentication under Settings.

## Safety rules the code enforces

- The new site is made dormant as soon as it exists, before it is given the production `.env` or any data, and again at the end of the rehearsal.
- Nothing that does background work is switched on for the new site outside the last steps of the final cutover, and those steps refuse to run unless the old site is confirmed down (Forge reports maintenance mode **and** a request sent to the old server's IP returns 503; redirects are followed only within the site itself, such as a bare domain that redirects to `www`).
- The new database is only emptied when the migration has not gone live, the two MySQL servers report different server ids, and the new site is in maintenance mode or not yet deployed.
- The old database is fingerprinted (row count and checksum per table) before and after the final copy. If it changed, something is still writing and the run stops.
- Changes to the old site are limited to maintenance mode, push-to-deploy, stopping its processes, removing cron entries that call artisan directly, and a one-off worker to drain the queues. Abort and roll back restore all of them.
- Steps are safe to retry: each one first looks for what it already created. A failed run continues at the failed step.
- Database passwords are sent to servers on stdin into a temporary file readable only by its owner, never on a command line. The snapshot of the site (which holds its `.env`) and the migration's state are stored encrypted. Known secrets are masked in step logs.
- Requests to Forge are kept under 50 a minute and back off when Forge says to.

## Tests

```bash
./vendor/bin/pest
./vendor/bin/pint --test
```

No test talks to Forge or a server: HTTP, processes, DNS and sleeping are faked, and a stray request or process fails the test.

## What has and has not been tried for real

**Tried against real software, on a development machine** (through a stand-in for `ssh` that ran each remote command in a local container or directory):

- the database copy between two separate MySQL 8.0 servers: 200,000 rows, foreign keys, a view, a trigger, a procedure, a function and a scheduled event, emoji, binary data and awkward table names; row counts and checksums matched, and so did an independent hash of the contents; a second copy over an already filled database; a failure on either side failing the copy; a write or an in-place update on the old database being detected
- the dump kept by a rollback, taken as the site's own database user, and restoring it
- reading a real Laravel 13 application's configuration (Redis prefix and databases, queue settings, Horizon supervisors), its health and its queue sizes
- draining Redis queues of an application in maintenance mode, and what is left behind (delayed jobs)
- the Redis clash check and the purge by key prefix, with another site's keys in the same Redis left alone
- listing and copying files that are not in git, for a site deployed in place and for a zero-downtime site, where `storage/` is a link out of the release and git sees nothing behind it
- the "is this server answering 503?" request, pinned to an IP, including a bare domain that redirects to `www`

**Tried against real Forge: one site, from review to complete** (December 2026). It was a zero-downtime Laravel site on MySQL 8.4 behind Cloudflare, running as `forge`, cloned from GitHub over https, with its queue, cache and sessions in the database and no scheduler, Horizon, background processes, cron entries, alias domains or health check. Every run finished without a failed step:

- review: reading the site through the API, installing the tool's SSH key through Forge, SSH to both servers, the structure-only test dump
- rehearsal: creating the database user and database; creating the site with its directories given relative to the site (Forge then reported the same directories as the old site's, and had switched nothing on by itself); writing the `.env` and reading it back; the deployment script; a deployment; cloning the certificate to the site on the other server, after which an HTTPS request sent to the new server's IP answered 200
- final cutover: push-to-deploy off and maintenance mode on for the old site through Forge, confirmed by a 503 from a request sent to its IP; the final database copy with row counts and checksums matching on all 27 tables; the new site out of maintenance mode; push-to-deploy on
- after the A record was changed in Cloudflare: the test file came back through the public name, and Forge issued a Let's Encrypt certificate by HTTP request through Cloudflare's proxy in under a minute
- complete, with nothing on the old site to switch off

It also showed how Forge describes a site, which the tool had partly guessed wrong and now reads correctly:

- `root_directory` and `web_directory` are full paths on the server (`/home/forge/example.com/current/public`), not the `/` and `/public` that the form for a new site takes
- `repository.provider` is the provider's display name (`GitHub`), not the keyword a new site is created with (`github`); `repository.url` is an https URL
- `php_version` reads `PHP 8.5`; `shared_paths` is a map; an integration's state is a plain true or false
- `app_type` is `Custom` for a Laravel site installed from a repository

**Not tried against real Forge: whatever that one site did not need.** The Forge client was written from Forge's published OpenAPI description (API v2), and every pipeline is tested against fakes built from it and from the answers above. Try these with a throwaway site before relying on them:

- abort, roll back and discard
- switching on a scheduler, Horizon, Pulse, background processes, cron entries, webhooks and heartbeats at go-live, and stopping the old site's processes; draining Redis queues and clearing Redis on Forge servers
- alias domains, redirect rules, Composer and npm credentials, Octane, Reverb, Inertia SSR and a health check
- copying files that are not in git between real servers (none were selected in that run)
- the visitor check when the proxy still points at the old server or refuses the request, and with any proxy other than Cloudflare (only the "reached the new server" answer has been seen for real)
- whether creating a site runs a first deployment by itself
- creating a site with a supplied deploy key pair
- how Forge describes an isolated site, and one whose application sits in a subdirectory of the repository
- whether a background process may run as an isolated site's user (see "Where the tool pauses and asks"), and whether start / stop / restart work on processes that belong to a site or an integration
- the state of an integration that is switched on or half-way (the tool reads true / false, on / off, enabled / disabled, active / inactive, running / stopped, and stops on anything else)
- whether `/etc/supervisor/conf.d/daemon-<id>.conf` is readable by the `forge` user (used to copy a process's stop wait, start seconds and stop signal; defaults are used and flagged if not)
- whether MySQL on Forge servers lets an ordinary user create triggers and stored functions (see "The database copy" above)
