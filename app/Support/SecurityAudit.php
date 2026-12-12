<?php

namespace App\Support;

use Composer\Semver\Semver;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Matches a package's installed version against its security advisories,
 * and finds the first release that fixes them.
 */
class SecurityAudit
{
    /**
     * Severities, most serious first.
     */
    public const SEVERITIES = ['critical', 'high', 'medium', 'low'];

    /**
     * @param  array<int, array<string, mixed>>  $advisories  Every advisory for the package, as Packagist returns them.
     * @param  array<int, string>  $releases  Known stable release versions.
     */
    public function __construct(protected array $advisories, protected array $releases = []) {}

    /**
     * Get the advisories that affect the given version, most serious first.
     *
     * @return Collection<int, array{id: ?string, title: ?string, cve: ?string, link: ?string, severity: ?string, affectedVersions: string, reportedAt: ?string}>
     */
    public function affecting(?string $version): Collection
    {
        if (! static::isVersion($version)) {
            return collect();
        }

        return collect($this->advisories)
            ->filter(fn ($advisory) => static::affects($advisory, $version))
            ->map(fn ($advisory) => [
                'id' => $advisory['advisoryId'] ?? null,
                'title' => $advisory['title'] ?? null,
                'cve' => $advisory['cve'] ?? null,
                'link' => $advisory['link'] ?? null,
                'severity' => filled($advisory['severity'] ?? null) ? strtolower($advisory['severity']) : null,
                'affectedVersions' => (string) $advisory['affectedVersions'],
                'reportedAt' => $advisory['reportedAt'] ?? null,
            ])
            ->sortBy(fn ($advisory) => static::rank($advisory['severity']))
            ->values();
    }

    /**
     * Get the oldest release newer than the given version that no advisory
     * affects, or null when none has been released yet.
     */
    public function fixedIn(?string $version): ?string
    {
        if (! static::isVersion($version)) {
            return null;
        }

        return collect($this->releases)
            ->filter(fn ($release) => preg_match('/^\d+(\.\d+)*$/', (string) $release) && version_compare($release, $version, '>'))
            ->sort(fn ($a, $b) => version_compare($a, $b))
            ->first(fn ($release) => collect($this->advisories)->doesntContain(fn ($advisory) => static::affects($advisory, $release)));
    }

    /**
     * Audit the given version: the advisories affecting it, the most
     * serious severity among them, and the release that fixes them.
     *
     * @return array{version: string, advisories: array<int, array<string, mixed>>, severity: ?string, fixedInVersion: ?string}|null
     */
    public function audit(?string $version): ?array
    {
        if (! static::isVersion($version)) {
            return null;
        }

        $affecting = $this->affecting($version);

        return [
            'version' => $version,
            'advisories' => $affecting->all(),
            'severity' => $affecting->first()['severity'] ?? null,
            'fixedInVersion' => $affecting->isEmpty() ? null : $this->fixedIn($version),
        ];
    }

    /**
     * Determine if an advisory affects the given version. A constraint
     * Composer can't parse is treated as not matching.
     *
     * @param  array<string, mixed>  $advisory
     */
    protected static function affects(array $advisory, string $version): bool
    {
        if (blank($advisory['affectedVersions'] ?? null)) {
            return false;
        }

        try {
            return Semver::satisfies($version, (string) $advisory['affectedVersions']);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Rank a severity for sorting: critical first, unknown last.
     */
    protected static function rank(?string $severity): int
    {
        $rank = array_search($severity, self::SEVERITIES, true);

        return $rank === false ? count(self::SEVERITIES) : $rank;
    }

    /**
     * Determine if the value is an exact version rather than a constraint
     * such as "^5.0".
     */
    protected static function isVersion(?string $version): bool
    {
        return $version !== null && (bool) preg_match('/^\d+(\.\d+)*(-[0-9A-Za-z.]+)?$/', $version);
    }
}
