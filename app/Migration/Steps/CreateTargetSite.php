<?php

namespace App\Migration\Steps;

use App\Forge\ForgeException;
use App\Migration\MigrationContext;
use App\Migration\NeedsAttention;
use App\Migration\Step;
use App\Ssh\SitePaths;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use RuntimeException;

class CreateTargetSite extends Step
{
    public function label(): string
    {
        return 'Create the site on the new server';
    }

    public function handle(MigrationContext $c): void
    {
        $server = $c->targetServerId();
        $name = $c->domain();

        $id = $this->existingSiteId($c, $server, $name);

        if (! $id) {
            $payload = $this->payload($c);

            $c->put('intent.site', true);
            $created = $c->forge->createSite($server, $payload)
                ?: collect($c->forge->sites($server))->firstWhere('name', $name);

            $id = (int) ($created['id'] ?? 0);

            if (! $id) {
                throw new RuntimeException("Forge accepted the site {$name} but it cannot be found on the new server.");
            }

            $c->put('target.site_id', $id);
            $c->migration->update(['target_site_id' => $id]);
            $c->log("Site {$name} requested on {$c->migration->target_server_name} (Forge id {$id}).");
        }

        $site = $c->wait(function () use ($c, $id) {
            $site = $c->forge->site($id);

            return match (true) {
                ($site['status'] ?? null) === 'failed' => throw new RuntimeException('Forge reports that creating the site failed. Check the site in Forge, delete it there if it is broken, then retry.'),
                in_array($site['status'] ?? null, ['creating', 'installing'], true) => null,
                in_array($site['repository']['status'] ?? 'installed', ['installing'], true) => null,
                default => $site,
            };
        }, 'site_install', 'the site to be created and its repository cloned');

        $this->assertSameLayout($c, $site);

        $c->log("Site is ready (status: {$site['status']}).");
    }

    /**
     * Everything the tool later does on the new server assumes the new site
     * is laid out like the old one. Forge reports both as full paths, so
     * they can simply be compared.
     *
     * @param  array<string, mixed>  $created
     */
    private function assertSameLayout(MigrationContext $c, array $created): void
    {
        $old = $c->sourceSite();

        foreach (['root_directory' => 'root directory', 'web_directory' => 'web directory'] as $key => $label) {
            $before = rtrim((string) ($old[$key] ?? ''), '/');
            $after = rtrim((string) ($created[$key] ?? ''), '/');

            if ($before !== '' && $after !== '' && $before !== $after) {
                throw new RuntimeException(
                    "Forge created the new site with the {$label} \"{$after}\", but the old site's is \"{$before}\". "
                    .'Nothing has been deployed or copied to it yet. Correct the directory on the new site in Forge and retry, or discard this migration.'
                );
            }
        }
    }

    /** The id of a site this migration already created, if it still exists. */
    private function existingSiteId(MigrationContext $c, int $server, string $name): ?int
    {
        if ($id = $c->state('target.site_id')) {
            try {
                $c->forge->site((int) $id);

                return (int) $id;
            } catch (ForgeException $e) {
                if (! $e->isNotFound()) {
                    throw $e;
                }

                // Forge removes a site whose first clone failed.
                $c->log('The site created earlier no longer exists on Forge (a failed first clone removes it). Creating it again.');
                $c->forget('target.site_id');
                $c->migration->update(['target_site_id' => null]);
            }
        }

        $existing = collect($c->forge->sites($server))->firstWhere('name', $name);

        if (! $existing) {
            return null;
        }

        if (! $c->state('intent.site')) {
            throw new RuntimeException("A site named {$name} already exists on the new server and was not created by this migration.");
        }

        $c->put('target.site_id', (int) $existing['id']);
        $c->migration->update(['target_site_id' => (int) $existing['id']]);

        return (int) $existing['id'];
    }

    /** @return array<string, mixed> */
    private function payload(MigrationContext $c): array
    {
        $site = $c->sourceSite();
        $paths = $c->sourcePaths();
        $primary = collect($c->snap('domains', []))->firstWhere('type', 'primary') ?? [];
        $repository = (array) ($site['repository'] ?? []);
        $provider = self::provider($repository['provider'] ?? null);

        if (filled($repository['url'] ?? null) && $provider === null) {
            throw new RuntimeException('Forge names the provider of the site\'s repository "'.($repository['provider'] ?? '').'", which this tool does not recognise, so it cannot ask Forge to clone it on the new server.');
        }

        $payload = [
            'type' => 'laravel',
            'domain_mode' => 'custom',
            'name' => $site['name'],
            'www_redirect_type' => $primary['www_redirect_type'] ?? 'none',
            'allow_wildcard_subdomains' => (bool) ($primary['allow_wildcard_subdomains'] ?? $site['wildcards'] ?? false),
            // Relative to the site, as in Forge's own form. Forge reports them as full paths.
            'web_directory' => $paths->webDirectory,
            'is_isolated' => (bool) ($site['isolated'] ?? false),
            'php_version' => SitePaths::forgeEnum($site['php_version'] ?? $c->sourceServer()['php_version'] ?? null),
            // Always explicit: Forge's own default for new sites is "on".
            'zero_downtime_deployments' => (bool) ($site['zero_downtime_deployments'] ?? false),
            'source_control_provider' => $provider,
            'repository' => self::repositoryName($repository['url'] ?? null, $provider),
            'branch' => $repository['branch'] ?? null,
            'database_id' => (int) $c->state('target.database_id'),
            'database_user_id' => (int) $c->state('target.database_user_id'),
            'install_composer_dependencies' => true,
            // The new site must not deploy by itself until cutover.
            'push_to_deploy' => false,
        ];

        if ($paths->rootDirectory !== '/') {
            $payload['root_directory'] = $paths->rootDirectory;
        }

        if ($payload['is_isolated']) {
            $payload['isolated_user'] = $site['user'];
        }

        if ($shared = self::sharedPaths($site['shared_paths'] ?? null)) {
            $payload['shared_paths'] = $shared;
        }

        if (filled($c->snap('deploy_key'))) {
            $payload += $this->deployKey($c, (string) ($repository['url'] ?? 'the repository'));
        }

        return array_filter($payload, fn ($value) => $value !== null);
    }

    /**
     * The old site clones with its own deploy key, which cannot be read back
     * from Forge. A new pair is made here; the public half has to be added
     * to the repository by a person before the site can be cloned.
     *
     * @return array{public_deploy_key: string, private_deploy_key: string}
     */
    private function deployKey(MigrationContext $c, string $repository): array
    {
        $key = $c->state('target.deploy_key');

        if (! is_array($key)) {
            $directory = storage_path('app/private/migrator/tmp-'.Str::lower(Str::random(12)));
            File::ensureDirectoryExists($directory, 0700);

            try {
                Process::run(['ssh-keygen', '-q', '-t', 'ed25519', '-N', '', '-C', 'forge-'.$c->domain(), '-f', $directory.'/key'])->throw();

                $key = [
                    'public' => trim((string) file_get_contents($directory.'/key.pub')),
                    'private' => (string) file_get_contents($directory.'/key'),
                ];
            } finally {
                File::deleteDirectory($directory);
            }

            $c->put('target.deploy_key', $key);
        }

        $c->redactor->add($key['private']);

        if (! $c->acknowledged()) {
            throw new NeedsAttention(
                "The old site clones {$repository} with a deploy key. Add this new deploy key to the repository (read access is enough), then press Continue:\n\n{$key['public']}",
                acknowledgeable: true,
            );
        }

        return ['public_deploy_key' => $key['public'], 'private_deploy_key' => $key['private']];
    }

    /**
     * Forge reports a repository's provider by its display name ("GitHub")
     * and takes it as a keyword ("github") when a site is created.
     * Null for one this tool does not know.
     */
    public static function provider(?string $name): ?string
    {
        $key = strtolower((string) preg_replace('/[^A-Za-z0-9]/', '', (string) $name));

        return match (true) {
            $key === 'github' => 'github',
            $key === 'bitbucket' => 'bitbucket',
            $key === 'gitlab' => 'gitlab',
            // "gitlab-custom", "GitLab Custom", "GitLab (self-hosted)", "Self-hosted GitLab".
            str_contains($key, 'gitlab') => 'gitlab-custom',
            $key === 'custom' => 'custom',
            default => null,
        };
    }

    /** "git@github.com:acme/app.git" or "https://github.com/acme/app" → "acme/app". */
    public static function repositoryName(?string $url, ?string $provider): ?string
    {
        $provider = self::provider($provider);

        if (blank($url) || $provider === 'custom') {
            return $url;
        }

        if (preg_match('#^(?:git@[^:]+:|https?://[^/]+/|ssh://[^/]+/)(.+?)(?:\.git)?/?$#', $url, $m)) {
            return $m[1];
        }

        return preg_replace('/\.git$/', '', $url);
    }

    /**
     * Forge returns shared paths as a map or a list; creating a site wants [{from, to}].
     *
     * @return array<int, array{from: string, to: string}>
     */
    public static function sharedPaths(mixed $paths): array
    {
        if (! is_array($paths) || $paths === []) {
            return [];
        }

        $list = [];

        foreach ($paths as $key => $value) {
            if (is_array($value) && isset($value['from'], $value['to'])) {
                $list[] = ['from' => (string) $value['from'], 'to' => (string) $value['to']];
            } elseif (is_string($key) && is_string($value)) {
                $list[] = ['from' => $key, 'to' => $value];
            } elseif (is_string($value)) {
                $list[] = ['from' => $value, 'to' => $value];
            }
        }

        return $list;
    }
}
