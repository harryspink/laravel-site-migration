<?php

namespace App\Forge;

use App\Support\KeepAlive;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Sleep;

/**
 * A thin client for Forge API v2 (https://forge.laravel.com/api).
 *
 * Responses are JSON:API; every method here returns plain arrays with the
 * resource id merged into its attributes (see flatten()). Changes are
 * asynchronous on Forge's side: a 202 only means "accepted", so callers
 * poll the resource with waitUntil() to learn when it is really done.
 */
class ForgeClient
{
    private const THROTTLE_KEY = 'forge-api';

    public function __construct(
        private readonly string $baseUrl,
        private readonly ?string $token,
        private readonly ?string $organization,
        private readonly int $requestsPerMinute = 50,
        private readonly int $pollInterval = 5,
        private readonly int $timeout = 30,
    ) {}

    public static function fromConfig(): self
    {
        return new self(
            baseUrl: rtrim((string) config('migrator.forge.base_url'), '/'),
            token: config('migrator.forge.token'),
            organization: config('migrator.forge.organization'),
            requestsPerMinute: (int) config('migrator.forge.requests_per_minute', 50),
            pollInterval: (int) config('migrator.forge.poll_interval', 5),
            timeout: (int) config('migrator.forge.timeout', 30),
        );
    }

    public function isConfigured(): bool
    {
        return filled($this->token) && filled($this->organization);
    }

    public function organization(): ?string
    {
        return $this->organization;
    }

    // ------------------------------------------------------------------
    // Account
    // ------------------------------------------------------------------

    public function user(): array
    {
        return $this->one('/user');
    }

    public function organizations(): array
    {
        return $this->all('/orgs');
    }

    // ------------------------------------------------------------------
    // Servers
    // ------------------------------------------------------------------

    public function servers(): array
    {
        return $this->all($this->org().'/servers', ['sort' => 'name']);
    }

    public function server(int $server): array
    {
        return $this->one($this->serverPath($server));
    }

    /** Installed PHP versions, e.g. [['version' => '8.4', 'binary_name' => 'php8.4', …]]. */
    public function phpVersions(int $server): array
    {
        return $this->all($this->serverPath($server).'/php/versions');
    }

    public function sshKeys(int $server, array $filter = []): array
    {
        return $this->all($this->serverPath($server).'/ssh-keys', $this->filters($filter));
    }

    /** Accepted with no body: find the key afterwards with sshKeys(['name' => …, 'user' => …]). */
    public function createSshKey(int $server, string $name, string $publicKey, string $user = 'forge'): void
    {
        $this->send('POST', $this->serverPath($server).'/ssh-keys', [
            'name' => $name,
            'key' => $publicKey,
            'user' => $user,
        ]);
    }

    public function deleteSshKey(int $server, int $key): void
    {
        $this->send('DELETE', $this->serverPath($server).'/ssh-keys/'.$key);
    }

    // ------------------------------------------------------------------
    // Databases
    // ------------------------------------------------------------------

    public function databases(int $server, array $filter = []): array
    {
        return $this->all($this->serverPath($server).'/database/schemas', $this->filters($filter));
    }

    public function database(int $server, int $database): array
    {
        return $this->one($this->serverPath($server).'/database/schemas/'.$database);
    }

    public function createDatabase(int $server, string $name): array
    {
        return $this->created('POST', $this->serverPath($server).'/database/schemas', ['name' => $name]);
    }

    public function deleteDatabase(int $server, int $database): void
    {
        $this->send('DELETE', $this->serverPath($server).'/database/schemas/'.$database);
    }

    public function databaseUsers(int $server): array
    {
        return $this->all($this->serverPath($server).'/database/users');
    }

    public function databaseUser(int $server, int $user): array
    {
        return $this->one($this->serverPath($server).'/database/users/'.$user);
    }

    public function createDatabaseUser(int $server, string $name, string $password, array $databaseIds): array
    {
        return $this->created('POST', $this->serverPath($server).'/database/users', [
            'name' => $name,
            'password' => $password,
            'database_ids' => array_values($databaseIds),
        ]);
    }

    public function deleteDatabaseUser(int $server, int $user): void
    {
        $this->send('DELETE', $this->serverPath($server).'/database/users/'.$user);
    }

    // ------------------------------------------------------------------
    // Sites
    // ------------------------------------------------------------------

    public function sites(int $server): array
    {
        return $this->all($this->serverPath($server).'/sites', ['sort' => 'name']);
    }

    /** Reading one site is organisation-level in API v2. */
    public function site(int $site): array
    {
        return $this->one($this->org().'/sites/'.$site);
    }

    public function createSite(int $server, array $data): array
    {
        return $this->created('POST', $this->serverPath($server).'/sites', $data);
    }

    public function deleteSite(int $server, int $site): void
    {
        $this->send('DELETE', $this->sitePath($server, $site));
    }

    public function domains(int $server, int $site): array
    {
        return $this->all($this->sitePath($server, $site).'/domains');
    }

    public function createDomain(int $server, int $site, array $data): array
    {
        return $this->created('POST', $this->sitePath($server, $site).'/domains', $data);
    }

    // ------------------------------------------------------------------
    // Environment, deployment script, deployments
    // ------------------------------------------------------------------

    public function environment(int $server, int $site): string
    {
        return (string) ($this->one($this->sitePath($server, $site).'/environment')['content'] ?? '');
    }

    public function updateEnvironment(int $server, int $site, string $content): void
    {
        $this->send('PUT', $this->sitePath($server, $site).'/environment', [
            'environment' => $content,
            'cache' => false,
            'queues' => false,
        ]);
    }

    public function deploymentScript(int $server, int $site): array
    {
        return $this->one($this->sitePath($server, $site).'/deployments/script');
    }

    public function updateDeploymentScript(int $server, int $site, string $content, ?bool $autoSource = null): void
    {
        $this->send('PUT', $this->sitePath($server, $site).'/deployments/script', array_filter([
            'content' => $content,
            'auto_source' => $autoSource,
        ], fn ($value) => $value !== null));
    }

    public function deploy(int $server, int $site): array
    {
        return $this->created('POST', $this->sitePath($server, $site).'/deployments');
    }

    public function deployments(int $server, int $site, int $limit = 1): array
    {
        $response = $this->get($this->sitePath($server, $site).'/deployments', [
            'sort' => '-created_at',
            'page[size]' => $limit,
        ]);

        return array_map(self::flatten(...), $response['data'] ?? []);
    }

    /** @return array{status: ?string, started_at?: ?string} */
    public function deploymentStatus(int $server, int $site): array
    {
        return $this->optional(fn () => $this->one($this->sitePath($server, $site).'/deployments/status')) ?? ['status' => null];
    }

    public function deployment(int $server, int $site, int $deployment): array
    {
        return $this->one($this->sitePath($server, $site).'/deployments/'.$deployment);
    }

    public function deploymentLog(int $server, int $site, int $deployment): string
    {
        return (string) ($this->one($this->sitePath($server, $site).'/deployments/'.$deployment.'/log')['output'] ?? '');
    }

    public function enablePushToDeploy(int $server, int $site): void
    {
        $this->send('POST', $this->sitePath($server, $site).'/deployments/push-to-deploy');
    }

    public function disablePushToDeploy(int $server, int $site): void
    {
        $this->send('DELETE', $this->sitePath($server, $site).'/deployments/push-to-deploy');
    }

    public function deployKey(int $server, int $site): ?string
    {
        return $this->optional(fn () => $this->one($this->sitePath($server, $site).'/deploy-key')['key'] ?? null);
    }

    // ------------------------------------------------------------------
    // Integrations: laravel-scheduler, horizon, octane, reverb, pulse,
    // inertia, laravel-maintenance
    // ------------------------------------------------------------------

    /**
     * @return array{enabled: bool, installed: bool, process_id: ?int, job_id: ?int, ...}
     */
    public function integration(int $server, int $site, string $name): array
    {
        $data = $this->optional(fn () => $this->one($this->sitePath($server, $site).'/integrations/'.$name)) ?? [];

        $installed = collect($data)->first(fn ($value, $key) => str_ends_with((string) $key, '_installed'));

        // Forge's API description types this as a string for some integrations without
        // listing its values. Guessing "off" for a word that means "on" would leave
        // Horizon uncopied, or count a busy site as dormant: stop instead.
        if (! self::recognised($data['enabled'] ?? false)) {
            throw new ForgeException(sprintf(
                'Forge describes the state of %s on site %d as "%s", which this tool does not understand. Nothing was changed.',
                $name,
                $site,
                is_scalar($data['enabled']) ? (string) $data['enabled'] : gettype($data['enabled']),
            ));
        }

        return [
            ...Arr::except($data, ['_rel', '_type', 'id']),
            'enabled' => self::truthy($data['enabled'] ?? false),
            'installed' => self::truthy($installed ?? false),
            'process_id' => self::relatedId($data, 'backgroundProcess'),
            'job_id' => self::relatedId($data, 'job'),
        ];
    }

    public function enableIntegration(int $server, int $site, string $name, array $data = []): void
    {
        $this->send('POST', $this->sitePath($server, $site).'/integrations/'.$name, $data);
    }

    public function disableIntegration(int $server, int $site, string $name): void
    {
        $this->send('DELETE', $this->sitePath($server, $site).'/integrations/'.$name);
    }

    // ------------------------------------------------------------------
    // Cron entries and background processes
    // ------------------------------------------------------------------

    public function siteScheduledJobs(int $server, int $site): array
    {
        return $this->all($this->sitePath($server, $site).'/scheduled-jobs');
    }

    public function createSiteScheduledJob(int $server, int $site, array $data): array
    {
        return $this->created('POST', $this->sitePath($server, $site).'/scheduled-jobs', $data);
    }

    public function deleteSiteScheduledJob(int $server, int $site, int $job): void
    {
        $this->send('DELETE', $this->sitePath($server, $site).'/scheduled-jobs/'.$job);
    }

    public function serverScheduledJobs(int $server): array
    {
        return $this->all($this->serverPath($server).'/scheduled-jobs');
    }

    /** Processes are server-level; pass a site id to get the ones linked to that site. */
    public function backgroundProcesses(int $server, ?int $site = null): array
    {
        return $this->all(
            $this->serverPath($server).'/background-processes',
            $site ? ['filter[site_id]' => $site] : [],
        );
    }

    public function backgroundProcess(int $server, int $process): array
    {
        return $this->one($this->serverPath($server).'/background-processes/'.$process);
    }

    public function createBackgroundProcess(int $server, array $data): array
    {
        return $this->created('POST', $this->serverPath($server).'/background-processes', $data);
    }

    public function deleteBackgroundProcess(int $server, int $process): void
    {
        $this->send('DELETE', $this->serverPath($server).'/background-processes/'.$process);
    }

    /** @param  'restart'|'stop'|'start'  $action */
    public function backgroundProcessAction(int $server, int $process, string $action): void
    {
        $this->send('POST', $this->serverPath($server).'/background-processes/'.$process.'/actions', ['action' => $action]);
    }

    // ------------------------------------------------------------------
    // Certificates
    // ------------------------------------------------------------------

    public function activeCertificate(int $server, int $site, int $domain): ?array
    {
        return $this->optional(fn () => $this->one($this->sitePath($server, $site).'/domains/'.$domain.'/certificates/active'));
    }

    public function certificate(int $server, int $site, int $domain, int $certificate): array
    {
        return $this->one($this->sitePath($server, $site).'/domains/'.$domain.'/certificates/'.$certificate);
    }

    public function createCertificate(int $server, int $site, int $domain, array $data): array
    {
        return $this->created('POST', $this->sitePath($server, $site).'/domains/'.$domain.'/certificates', $data);
    }

    /** @param  'enable'|'disable'  $action */
    public function certificateAction(int $server, int $site, int $domain, int $certificate, string $action): void
    {
        $this->send(
            'POST',
            $this->sitePath($server, $site).'/domains/'.$domain.'/certificates/'.$certificate.'/actions',
            ['action' => $action],
        );
    }

    // ------------------------------------------------------------------
    // Everything else that hangs off a site
    // ------------------------------------------------------------------

    /**
     * List a simple site sub-resource: redirect-rules, security-rules,
     * webhooks, heartbeats, composer/credentials, npm/credentials.
     */
    public function siteList(int $server, int $site, string $resource): array
    {
        return $this->optional(fn () => $this->all($this->sitePath($server, $site).'/'.$resource)) ?? [];
    }

    public function siteCreate(int $server, int $site, string $resource, array $data): array
    {
        return $this->created('POST', $this->sitePath($server, $site).'/'.$resource, $data);
    }

    public function siteDelete(int $server, int $site, string $resource, int|string $id): void
    {
        $this->send('DELETE', $this->sitePath($server, $site).'/'.$resource.'/'.$id);
    }

    public function healthcheck(int $server, int $site): ?string
    {
        return $this->optional(fn () => $this->one($this->sitePath($server, $site).'/healthcheck')['healthcheck_endpoint'] ?? null);
    }

    public function updateHealthcheck(int $server, int $site, ?string $endpoint): void
    {
        $this->send('PUT', $this->sitePath($server, $site).'/healthcheck', ['healthcheck_endpoint' => $endpoint]);
    }

    public function nginx(int $server, int $site): ?string
    {
        return $this->optional(fn () => $this->one($this->sitePath($server, $site).'/nginx')['content'] ?? null);
    }

    // ------------------------------------------------------------------
    // Waiting for asynchronous work
    // ------------------------------------------------------------------

    /**
     * Poll until $check returns something other than null/false, and return it.
     *
     * @template T
     *
     * @param  callable(): (T|null|false)  $check
     * @return T
     */
    public function waitUntil(callable $check, int $timeout, string $what, ?int $interval = null): mixed
    {
        $deadline = now()->addSeconds($timeout);

        while (true) {
            // A wait on Forge can last many minutes; show that the worker is alive.
            KeepAlive::tick();

            $result = $check();

            if ($result !== null && $result !== false) {
                return $result;
            }

            if (now()->greaterThanOrEqualTo($deadline)) {
                throw new ForgeTimeoutException("Timed out after {$timeout}s waiting for {$what}.");
            }

            Sleep::for($interval ?? $this->pollInterval)->seconds();
        }
    }

    /** Poll until a resource disappears (Forge answers 404 once a delete has finished). */
    public function waitUntilGone(callable $fetch, int $timeout, string $what): void
    {
        $this->waitUntil(function () use ($fetch) {
            try {
                $fetch();
            } catch (ForgeException $e) {
                if ($e->isNotFound()) {
                    return true;
                }

                throw $e;
            }

            return false;
        }, $timeout, $what.' to be removed');
    }

    // ------------------------------------------------------------------
    // Transport
    // ------------------------------------------------------------------

    /** GET and decode. */
    public function get(string $path, array $query = []): array
    {
        return $this->request('GET', $path, $query)->json() ?? [];
    }

    /** GET a single resource, flattened. */
    public function one(string $path, array $query = []): array
    {
        $data = $this->get($path, $query)['data'] ?? [];

        return is_array($data) ? self::flatten($data) : [];
    }

    /** GET a whole list, following pagination, each item flattened. */
    public function all(string $path, array $query = []): array
    {
        $items = [];
        $seen = [];

        do {
            $response = $this->get($path, $query);

            foreach ($response['data'] ?? [] as $item) {
                $items[] = self::flatten($item);
            }

            $cursor = $response['meta']['next_cursor'] ?? null;
            $next = $response['links']['next'] ?? null;

            if ($cursor) {
                $query['page[cursor]'] = $cursor;
            } elseif ($next && isset($response['meta']['current_page'])) {
                $query['page'] = $response['meta']['current_page'] + 1;
            } else {
                break;
            }

            // A cursor that repeats would otherwise loop for ever.
            $marker = $cursor ?? 'page:'.$query['page'];
        } while (! isset($seen[$marker]) && ($seen[$marker] = true));

        return $items;
    }

    /** Send a change; returns the decoded body, which is often empty for a 202. */
    public function send(string $method, string $path, array $data = []): array
    {
        return $this->request($method, $path, $data)->json() ?? [];
    }

    /** Send a change that answers with the new resource, flattened ([] when Forge sends no body). */
    public function created(string $method, string $path, array $data = []): array
    {
        $data = $this->send($method, $path, $data)['data'] ?? [];

        return is_array($data) && $data !== [] ? self::flatten($data) : [];
    }

    public function request(string $method, string $path, array $data = []): Response
    {
        if (! $this->isConfigured()) {
            throw new ForgeException('Forge is not configured: set FORGE_API_TOKEN and FORGE_ORGANIZATION.', 0);
        }

        $method = strtoupper($method);
        $attempts = 0;

        while (true) {
            $attempts++;
            $this->throttle();

            try {
                $response = $method === 'GET'
                    ? $this->http()->get($path, $data)
                    : $this->http()->send($method, $path, $data === [] ? [] : ['json' => $data]);
            } catch (ConnectionException $e) {
                // Only reads are repeated blindly; a change might have been applied.
                if ($method === 'GET' && $attempts < 3) {
                    Sleep::for(2 * $attempts)->seconds();

                    continue;
                }

                throw new ForgeException('Could not reach Forge: '.$e->getMessage(), 0, previous: $e);
            }

            if ($response->status() === 429 && $attempts < 6) {
                Sleep::for($this->retryAfter($response))->seconds();

                continue;
            }

            if ($response->serverError() && $method === 'GET' && $attempts < 3) {
                Sleep::for(2 * $attempts)->seconds();

                continue;
            }

            if ($response->failed()) {
                throw ForgeException::fromResponse($method, $path, $response);
            }

            return $response;
        }
    }

    /**
     * Turn a JSON:API resource into a plain array: attributes, plus `id`,
     * `_type`, and `_rel` (relationship name => related id or ids).
     */
    public static function flatten(array $resource): array
    {
        if (! array_key_exists('attributes', $resource) && ! array_key_exists('type', $resource)) {
            return $resource;
        }

        $id = $resource['id'] ?? null;

        $relationships = [];
        foreach ($resource['relationships'] ?? [] as $name => $relationship) {
            $data = $relationship['data'] ?? null;

            $relationships[$name] = match (true) {
                $data === null => null,
                array_is_list($data) => array_map(fn ($related) => self::castId($related['id'] ?? null), $data),
                default => self::castId($data['id'] ?? null),
            };
        }

        return [
            ...($resource['attributes'] ?? []),
            'id' => self::castId($id),
            '_type' => $resource['type'] ?? null,
            '_rel' => $relationships,
        ];
    }

    /** Forge types some booleans as strings. */
    private const ON = ['enabled', 'active', 'running'];

    private const OFF = ['disabled', 'inactive', 'stopped'];

    public static function truthy(mixed $value): bool
    {
        if (is_string($value) && in_array(strtolower(trim($value)), self::ON, true)) {
            return true;
        }

        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    /** Is this a way of saying on or off that truthy() reads correctly? */
    public static function recognised(mixed $value): bool
    {
        if ($value === null || is_bool($value) || is_int($value)) {
            return true;
        }

        return is_string($value)
            && in_array(strtolower(trim($value)), ['', '1', '0', 'true', 'false', 'on', 'off', 'yes', 'no', ...self::ON, ...self::OFF], true);
    }

    private static function relatedId(array $resource, string $relationship): ?int
    {
        $id = $resource['_rel'][$relationship] ?? null;

        return is_int($id) ? $id : null;
    }

    private static function castId(mixed $id): int|string|null
    {
        return is_string($id) && ctype_digit($id) ? (int) $id : $id;
    }

    /** Run a read that may legitimately not exist; a 404 becomes null. */
    private function optional(callable $callback): mixed
    {
        try {
            return $callback();
        } catch (ForgeException $e) {
            if ($e->isNotFound()) {
                return null;
            }

            throw $e;
        }
    }

    private function filters(array $filter): array
    {
        return collect($filter)->mapWithKeys(fn ($value, $key) => ["filter[{$key}]" => $value])->all();
    }

    private function org(): string
    {
        return '/orgs/'.$this->organization;
    }

    private function serverPath(int $server): string
    {
        return $this->org().'/servers/'.$server;
    }

    private function sitePath(int $server, int $site): string
    {
        return $this->serverPath($server).'/sites/'.$site;
    }

    private function http(): PendingRequest
    {
        return Http::baseUrl($this->baseUrl)
            ->withToken((string) $this->token)
            ->acceptJson()
            ->asJson()
            ->timeout($this->timeout)
            ->connectTimeout(10);
    }

    /** Stay under Forge's per-user limit instead of running into it. */
    private function throttle(): void
    {
        while (RateLimiter::tooManyAttempts(self::THROTTLE_KEY, $this->requestsPerMinute)) {
            KeepAlive::tick();
            Sleep::for(max(1, RateLimiter::availableIn(self::THROTTLE_KEY)))->seconds();
        }

        RateLimiter::hit(self::THROTTLE_KEY, 60);
    }

    private function retryAfter(Response $response): int
    {
        if (is_numeric($retryAfter = $response->header('Retry-After'))) {
            return max(1, (int) $retryAfter);
        }

        if (is_numeric($reset = $response->header('X-RateLimit-Reset'))) {
            return max(1, min(60, (int) $reset - now()->getTimestamp()));
        }

        return 10;
    }
}
