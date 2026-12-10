<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Works out which releases a license can install. An active or perpetual
 * license covers every release. Once a license expires, Craft Console caps it
 * at its lastAllowedVersion: the newest version it saw running while the
 * license was active, not the newest release published before expiry. When
 * that isn't known, the release date is the best estimate.
 */
class UpdateEligibility
{
    /**
     * Stable releases, newest first.
     *
     * @var Collection<int, array{version: string, time: CarbonImmutable}>
     */
    protected Collection $releases;

    /**
     * @param  array<string, mixed>  $license
     * @param  array<int, array<string, mixed>>  $releases
     */
    public function __construct(protected array $license, array $releases, protected ?CarbonImmutable $now = null)
    {
        $this->now ??= CarbonImmutable::now();

        $this->releases = collect($releases)
            ->filter(fn ($release) => isset($release['version'], $release['time'])
                && preg_match('/^\d+(\.\d+)*$/', (string) $release['version']))
            ->map(fn ($release) => [
                'version' => (string) $release['version'],
                'time' => CarbonImmutable::parse($release['time'], 'UTC'),
            ])
            ->sort(fn ($a, $b) => version_compare($b['version'], $a['version']))
            ->values();
    }

    /**
     * Determine if the license gets every update, with no expiry.
     */
    public function isPerpetual(): bool
    {
        return ! ($this->license['expirable'] ?? false) || blank($this->license['expiresOn'] ?? null);
    }

    /**
     * Get the date updates stop, or null for a perpetual license.
     */
    public function expiresOn(): ?CarbonImmutable
    {
        return $this->isPerpetual() ? null : CarbonImmutable::parse($this->license['expiresOn']);
    }

    /**
     * Determine if the update period has already ended.
     */
    public function hasExpired(): bool
    {
        $expiresOn = $this->expiresOn();

        return $expiresOn !== null && $expiresOn->lte($this->now);
    }

    /**
     * Get the version an expired license is capped at, as Craft Console
     * enforces it, or null when there is no cap or it isn't known.
     */
    public function ceiling(): ?string
    {
        $version = $this->license['lastAllowedVersion'] ?? null;

        return $this->hasExpired() && filled($version) ? (string) $version : null;
    }

    /**
     * Describe where the eligible versions come from: "perpetual", "active",
     * "lastAllowedVersion" (Craft Console's cap for an expired license), or
     * "releaseDate" (an estimate, when an expired license has no cap on record).
     */
    public function basis(): string
    {
        return match (true) {
            $this->isPerpetual() => 'perpetual',
            ! $this->hasExpired() => 'active',
            $this->ceiling() !== null => 'lastAllowedVersion',
            default => 'releaseDate',
        };
    }

    /**
     * Get the newest release published before the license expired, which
     * is what the license would allow if Craft Console capped it by date.
     */
    public function latestReleasedBeforeExpiry(): ?string
    {
        $expiresOn = $this->expiresOn();

        return $expiresOn === null
            ? $this->latestVersion()
            : $this->releases->first(fn ($release) => $release['time']->lte($expiresOn))['version'] ?? null;
    }

    /**
     * Determine if the license can install the given release.
     *
     * @param  array{version: string, time: CarbonImmutable}  $release
     */
    protected function allows(array $release): bool
    {
        return match ($this->basis()) {
            'perpetual', 'active' => true,
            'lastAllowedVersion' => version_compare($release['version'], $this->ceiling(), '<='),
            default => $release['time']->lte($this->expiresOn()),
        };
    }

    /**
     * Get the newest stable release.
     */
    public function latestVersion(): ?string
    {
        return $this->releases->first()['version'] ?? null;
    }

    /**
     * Get the newest release the license can install: the newest overall
     * while it is active or never expires, otherwise the newest release at
     * or below its cap.
     */
    public function latestEligibleVersion(): ?string
    {
        return $this->releases->first(fn ($release) => $this->allows($release))['version'] ?? null;
    }

    /**
     * Get the releases that need a renewal to install.
     *
     * @return Collection<int, string>
     */
    public function lockedVersions(): Collection
    {
        return $this->releases
            ->reject(fn ($release) => $this->allows($release))
            ->pluck('version')
            ->values();
    }

    /**
     * Break eligibility down by major version, from the installed major
     * (or the oldest known one) up to the newest.
     *
     * @return Collection<int, array{major: int, latestEligibleVersion: ?string, latestVersion: string, versionsNeedingRenewal: int}>
     */
    public function majors(?string $installedVersion = null): Collection
    {
        $from = static::majorOf($installedVersion);

        return $this->releases
            ->groupBy(fn ($release) => static::majorOf($release['version']))
            ->filter(fn ($releases, $major) => $from === null || $major >= $from)
            ->map(function (Collection $releases, int $major) {
                $eligible = $releases->filter(fn ($release) => $this->allows($release));

                return [
                    'major' => $major,
                    'latestEligibleVersion' => $eligible->first()['version'] ?? null,
                    'latestVersion' => $releases->first()['version'],
                    'versionsNeedingRenewal' => $releases->count() - $eligible->count(),
                ];
            })
            ->sortKeys()
            ->values();
    }

    /**
     * Get the major version from a version string or constraint, such as
     * "3.9.15" or "^3.6.0".
     */
    public static function majorOf(?string $version): ?int
    {
        return $version !== null && preg_match('/(\d+)/', $version, $matches) ? (int) $matches[1] : null;
    }

    /**
     * Determine if the given version is newer than the license allows.
     */
    public function exceeds(?string $version): bool
    {
        if (blank($version) || ! preg_match('/^\d+(\.\d+)*$/', $version)) {
            return false;
        }

        if ($this->ceiling() !== null) {
            return version_compare($version, $this->ceiling(), '>');
        }

        // Compare within the same major: a 3.x patch released after expiry is
        // still off-limits even if an older-dated 4.x release is covered.
        $row = $this->majors($version)->firstWhere('major', static::majorOf($version));

        if ($row === null) {
            return false;
        }

        return $row['latestEligibleVersion'] === null
            || version_compare($version, $row['latestEligibleVersion'], '>');
    }
}
