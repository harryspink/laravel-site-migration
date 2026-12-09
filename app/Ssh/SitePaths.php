<?php

namespace App\Ssh;

/**
 * Where a Forge site lives on its server, and which PHP binary it uses.
 *
 *   normal site          /home/forge/{domain}
 *   isolated site        /home/{user}/{domain}
 *   zero-downtime site   …/{domain}/current -> releases/…   (.env stays in the site root)
 *
 * Forge reports a site's root and web directory as full paths on the server
 * ("/home/forge/example.com/current/public"). The form for a new site takes
 * them relative to the site ("/", "/public"), and that is what the tool sends
 * when it creates one. Both forms are kept here.
 */
class SitePaths
{
    public function __construct(
        public readonly string $user,
        /** The site's directory: where .env and, for zero-downtime sites, releases/ live. */
        public readonly string $root,
        /** The application: where artisan is. */
        public readonly string $app,
        public readonly string $php,
        /** The application's directory inside the repository, as Forge wants it when creating a site: "/" or "/backend". */
        public readonly string $rootDirectory = '/',
        /** The served directory inside the application, as Forge wants it when creating a site: "/public". */
        public readonly string $webDirectory = '/public',
    ) {}

    /** @param  array<string, mixed>  $site  a Forge site resource */
    public static function for(array $site, ?string $fallbackPhp = null): self
    {
        $user = (string) ($site['user'] ?? 'forge') ?: 'forge';
        $zeroDowntime = (bool) ($site['zero_downtime_deployments'] ?? false);
        $conventional = '/home/'.$user.'/'.$site['name'];

        $given = rtrim((string) ($site['root_directory'] ?? ''), '/');

        if (self::within($given, '/home/'.$user)) {
            // A full path, which is what Forge reports.
            $app = $given;
            $root = match (true) {
                self::within($app, $conventional) => $conventional,
                $zeroDowntime && preg_match('#^(.+?)/current(?:/|$)#', $app, $m) === 1 => $m[1],
                default => $app,
            };
        } else {
            // Relative to the site: "/", "/backend", or nothing at all.
            $root = $conventional;
            $app = $root.($zeroDowntime ? '/current' : '').($given !== '' ? '/'.ltrim($given, '/') : '');
        }

        $checkout = $root.($zeroDowntime ? '/current' : '');

        return new self(
            $user,
            $root,
            $app,
            self::phpBinary($site['php_version'] ?? $fallbackPhp),
            self::within($app, $checkout) ? self::relative($app, $checkout) : '/',
            self::webDirectory((string) ($site['web_directory'] ?? ''), $app, $checkout),
        );
    }

    /** The served directory relative to the application: "/public". */
    private static function webDirectory(string $given, string $app, string $checkout): string
    {
        $given = rtrim($given, '/');

        return match (true) {
            $given === '' => '/public',
            self::within($given, $app) => self::relative($given, $app),
            self::within($given, $checkout) => self::relative($given, $checkout),
            default => '/'.ltrim($given, '/'),
        };
    }

    /** Is $path the directory $parent, or somewhere inside it? */
    private static function within(string $path, string $parent): bool
    {
        return $path === $parent || str_starts_with($path, $parent.'/');
    }

    private static function relative(string $path, string $parent): string
    {
        return '/'.ltrim(substr($path, strlen($parent)), '/');
    }

    /** "php84", "8.4" or "php8.4" → "php8.4"; anything unrecognised → "php". */
    public static function phpBinary(mixed $version): string
    {
        $dotted = self::dotted($version);

        return $dotted ? 'php'.$dotted : 'php';
    }

    /** "php84", "8.4" or "php8.4" → "8.4". */
    public static function dotted(mixed $version): ?string
    {
        if (! is_string($version) && ! is_numeric($version)) {
            return null;
        }

        if (preg_match('/(\d)\.?(\d)/', (string) $version, $m)) {
            return $m[1].'.'.$m[2];
        }

        return null;
    }

    /** "8.4" → "php84", the form Forge expects when creating a site. */
    public static function forgeEnum(mixed $version): ?string
    {
        $dotted = self::dotted($version);

        return $dotted ? 'php'.str_replace('.', '', $dotted) : null;
    }
}
