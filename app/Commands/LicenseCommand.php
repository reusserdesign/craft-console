<?php

namespace App\Commands;

use App\Exceptions\CraftnetException;
use App\Support\CraftProject;
use App\Support\UpdateEligibility;
use Illuminate\Support\Collection;

use function Laravel\Prompts\info;
use function Laravel\Prompts\search;
use function Laravel\Prompts\table;
use function Laravel\Prompts\warning;

class LicenseCommand extends Command
{
    use Concerns\ReportsPluginLicenses;

    /**
     * The signature of the command.
     *
     * @var string
     */
    protected $signature = 'license
        {path? : Path to a Craft project (defaults to the current directory)}
        {--org= : Only look in this organization}
        {--personal : Only look in your personal account}
        {--key : Only output the Craft license key}
        {--no-plugins : Skip plugin licenses}
        {--no-advisories : Skip checking Packagist for security advisories}
        {--check : Exit with an error if an installed version is newer than its license allows}
        {--constraints : Print a vendor/package:version pin for each package an expired license caps}
        {--json : Output raw JSON}';

    /**
     * The description of the command.
     *
     * @var string
     */
    protected $description = 'Show the Craft and plugin licenses for the project in the current directory';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $project = CraftProject::detect($this->argument('path') ?? getcwd());

        if ($project === null) {
            abort_unless($this->canSearch(), 1, 'No Craft project found. Run this inside a Craft project, or pass its path.');

            return $this->showSearchedLicense();
        }

        // Read CRAFT_CONSOLE_* settings from this project's .env, even when
        // it was passed as a path rather than being the working directory.
        $this->environment->useProject($project);

        $local = $project->licenseKey();

        abort_if($local === null, 1, sprintf(
            'No license key found in %s. Craft looks for CRAFT_LICENSE_KEY, CRAFT_LICENSE_KEY_PATH or config/license.key.',
            $project->path(),
        ));

        if ($this->option('key')) {
            $this->line($local['key']);

            return self::SUCCESS;
        }

        $quiet = $this->wantsJson() || $this->option('check') || $this->option('constraints');

        abort_if($this->option('check') && ! $project->hasLockedVersion(), 1, 'No composer.lock found. Run composer install or update first.');

        if (! $quiet) {
            $this->renderProject($project, $local);
        }

        $contexts = $this->searchContexts();

        [$license, $owner] = $this->spin(
            fn () => $this->findOwnedLicense($local['key'], $contexts, $this->craftnet->cmsLicenses(...)),
            'Looking up the Craft license in Craft Console',
        );

        // Plugin licenses usually live in the same account as the Craft one.
        $pluginContexts = $license ? $contexts->sortBy(fn ($org) => $org === $owner ? 0 : 1)->values() : $contexts;

        $releases = $this->spin(
            fn () => $this->craftnet->package('craftcms/cms', ['include' => 'releases'])['releases'] ?? [],
            'Retrieving Craft releases',
        );

        $eligibility = $license ? new UpdateEligibility($license, $releases) : null;
        $installed = $project->craftVersion();

        // Pins are about licenses alone, so they don't need advisories.
        $advisories = $this->option('constraints') ? null : $this->lookUpAdvisories([
            'craftcms/cms',
            ...($this->option('no-plugins') ? [] : array_column($project->plugins(), 'package')),
        ]);

        $craftAudit = $this->securityAudit('craftcms/cms', $installed, $releases, $advisories, $eligibility);

        $plugins = $this->option('no-plugins') ? collect() : $this->pluginReports($project, $pluginContexts, $license, $advisories);

        if ($this->wantsJson()) {
            $this->outputJson([
                ...$this->jsonSummary($project, $local, $license, $eligibility),
                'security' => [
                    'checked' => $advisories !== null,
                    'error' => $this->advisoryError,
                    'craft' => $craftAudit,
                ],
                'plugins' => $plugins->all(),
            ]);

            return $license ? self::SUCCESS : self::FAILURE;
        }

        if ($this->option('constraints')) {
            return $this->outputConstraints($license, $eligibility, $plugins);
        }

        if ($this->option('check')) {
            return $this->check($license, $eligibility, $installed, $plugins, $craftAudit);
        }

        if ($license === null) {
            warning(sprintf(
                "The Craft license isn't owned by %s. Ask whoever owns it to add you to their organization, then run 'org:switch'.",
                $contexts->map(fn ($org) => $this->contextLabel($org))->join(', ', ' or '),
            ));
        } else {
            $this->renderLicense($license, $eligibility, $installed);

            $this->renderVerdict($license, $eligibility, $project);
        }

        $this->renderAdvisoryStatus($craftAudit, $license);

        $this->renderPlugins($plugins);

        $this->renderRenewalSummary($license, $eligibility, $plugins);

        return $license ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Warn about advisories affecting Craft, or that they couldn't be checked.
     *
     * @param  array<string, mixed>|null  $audit
     * @param  array<string, mixed>|null  $license
     */
    protected function renderAdvisoryStatus(?array $audit, ?array $license, string $suffix = ''): void
    {
        if ($this->advisoryError !== null) {
            warning("Security advisories weren't checked: {$this->advisoryError}");
        }

        if ($audit['advisories'] ?? []) {
            warning($this->advisoryMessage('Craft', $audit, $license, $suffix));
        }
    }

    /**
     * Determine if a license can be picked by searching, instead of from a
     * project: only when someone is at the keyboard, no path was given, and
     * the output isn't meant for a script or for checking composer.lock.
     */
    protected function canSearch(): bool
    {
        return $this->input->isInteractive()
            && $this->argument('path') === null
            && ! $this->wantsJson()
            && ! $this->option('check')
            && ! $this->option('constraints');
    }

    /**
     * Let the user search their Craft licenses, then show the one picked.
     */
    protected function showSearchedLicense(): int
    {
        [$license, $owner] = $this->searchLicenses($this->searchContexts());

        if ($this->option('key')) {
            $this->line((string) ($license['key'] ?? ''));

            return self::SUCCESS;
        }

        $releases = $this->spin(
            fn () => $this->craftnet->package('craftcms/cms', ['include' => 'releases'])['releases'] ?? [],
            'Retrieving Craft releases',
        );

        $eligibility = new UpdateEligibility($license, $releases);

        $pluginLicenses = $this->option('no-plugins') ? collect() : $this->attachedPluginLicenses($license, $owner);
        $plugins = $this->pluginsFromLicenses($pluginLicenses);

        $advisories = $this->lookUpAdvisories(['craftcms/cms', ...$plugins->pluck('package')->all()]);
        $audit = $this->securityAudit('craftcms/cms', $license['lastVersion'] ?? null, $releases, $advisories, $eligibility);

        $reports = $plugins->isEmpty() ? collect() : $this->spin(
            fn () => $plugins->map(fn (array $plugin, int $i) => $this->pluginReport($plugin, collect(), $license, $advisories, $pluginLicenses[$i])),
            "Checking {$plugins->count()} plugins",
        );

        $this->renderLicense($license, $eligibility, null);
        $this->renderVerdict($license, $eligibility, null);
        $this->renderAdvisoryStatus($audit, $license, ' (last seen running)');
        $this->renderPlugins($reports, lastSeen: true);
        $this->renderRenewalSummary($license, $eligibility, $reports);

        $this->line('  <comment>License key</comment> (use --key to output only the key):');
        $this->line('  '.($license['key'] ?? '—'));
        $this->newLine();

        return self::SUCCESS;
    }

    /**
     * Search Craft licenses in the given accounts as the user types, and
     * return the license picked and the organization that owns it.
     *
     * @param  Collection<int, string|null>  $contexts
     * @return array{0: array<string, mixed>, 1: string|null}
     */
    protected function searchLicenses(Collection $contexts): array
    {
        $found = [];
        $cache = [];

        $choice = search(
            label: 'No Craft project here. Which license?',
            options: function (string $value) use ($contexts, &$found, &$cache) {
                $value = trim($value);

                return $cache[$value] ??= $contexts->flatMap(function (?string $org) use ($value, &$found) {
                    try {
                        $licenses = $this->craftnet->cmsLicenses($org, array_filter(['search' => $value, 'perPage' => 10]))['licenses'] ?? [];
                    } catch (CraftnetException $e) {
                        if ($e->isNotAccessible()) {
                            return [];
                        }

                        throw $e;
                    }

                    return collect($licenses)->mapWithKeys(function (array $license) use ($org, &$found) {
                        $id = ($org ?? '~').':'.$license['id'];
                        $found[$id] = [$license, $org];

                        return [$id => $this->searchLabel($license, $org)];
                    })->all();
                })->all();
            },
            placeholder: 'Search by domain, key, email or notes',
            scroll: 10,
            hint: 'Searching '.$contexts->map(fn ($org) => $this->contextLabel($org))->join(', ', ' and '),
        );

        return $found[$choice];
    }

    /**
     * Describe a license in the search results.
     *
     * @param  array<string, mixed>  $license
     */
    protected function searchLabel(array $license, ?string $org): string
    {
        return collect([
            ($license['domain'] ?? null) ?: ($license['notes'] ?? null) ?: $this->shortKey($license['key'] ?? null),
            ucfirst((string) ($license['editionHandle'] ?? '')),
            'updates until '.$this->expiry($license),
            $org,
        ])->filter()->join(' · ');
    }

    /**
     * Print a pin for every package an expired license caps, one per line,
     * ready to pass to composer require.
     *
     * @param  array<string, mixed>|null  $license
     * @param  Collection<int, array<string, mixed>>  $plugins
     */
    protected function outputConstraints(?array $license, ?UpdateEligibility $eligibility, Collection $plugins): int
    {
        abort_if($license === null, 1, "The Craft license isn't in your accounts, so its cap is unknown.");

        $pins = collect();

        if ($eligibility->hasExpired() && $eligibility->latestEligibleVersion()) {
            $pins->push('craftcms/cms:'.$eligibility->latestEligibleVersion());
        }

        foreach ($plugins as $plugin) {
            if ($plugin['expired'] && $plugin['package'] && $plugin['latestEligibleVersion']) {
                $pins->push("{$plugin['package']}:{$plugin['latestEligibleVersion']}");
            }
        }

        $pins->each(fn ($pin) => $this->line($pin));

        return self::SUCCESS;
    }

    /**
     * Compare the versions in composer.lock against what each license
     * allows, and fail if any are newer.
     *
     * @param  array<string, mixed>|null  $license
     * @param  Collection<int, array<string, mixed>>  $plugins
     * @param  array<string, mixed>|null  $craftAudit
     */
    protected function check(?array $license, ?UpdateEligibility $eligibility, ?string $installed, Collection $plugins, ?array $craftAudit): int
    {
        abort_if($license === null, 1, "The Craft license isn't in your accounts, so it can't be checked.");

        $problems = collect();

        if ($eligibility->exceeds($installed)) {
            $problems->push("craftcms/cms {$installed} is newer than its license allows (".($eligibility->latestEligibleVersion() ?? 'none').').');
        }

        foreach ($plugins->where('exceedsLicense', true) as $plugin) {
            $problems->push(($plugin['package'] ?? $plugin['handle'])." {$plugin['version']} is newer than its license allows (".($plugin['latestEligibleVersion'] ?? 'none').').');
        }

        if ($craftAudit['advisories'] ?? []) {
            $problems->push($this->advisoryMessage('craftcms/cms', $craftAudit, $license));
        }

        foreach ($plugins as $plugin) {
            if ($plugin['security']['advisories'] ?? []) {
                $problems->push($this->advisoryMessage($plugin['package'] ?? $plugin['handle'], $plugin['security'], $plugin['license']));
            }
        }

        if ($this->advisoryError !== null) {
            warning("Security advisories weren't checked: {$this->advisoryError}");
        }

        $unchecked = $plugins->where('status', 'not-found')->pluck('handle');

        if ($unchecked->isNotEmpty()) {
            warning('Not checked, as their licenses aren\'t in your accounts: '.$unchecked->join(', ').'.');
        }

        if ($problems->isNotEmpty()) {
            $problems->each(fn ($problem) => warning($problem));

            return self::FAILURE;
        }

        info($this->option('no-advisories') || $this->advisoryError !== null
            ? 'Every installed version is within its license.'
            : 'Every installed version is within its license, with no known security advisories.');

        return self::SUCCESS;
    }

    /**
     * The accounts to search for licenses: the current organization, your
     * personal account and every organization you've switched to, or just
     * the one picked with --org or --personal.
     *
     * @return Collection<int, string|null>
     */
    protected function searchContexts(): Collection
    {
        return match (true) {
            (bool) $this->option('personal') => collect([null]),
            filled($this->option('org')) => collect([$this->option('org')]),
            default => collect([$this->defaultOrganization(), null])
                ->merge($this->config->get('organizations', []))
                ->unique()
                ->values(),
        };
    }

    /**
     * Search the given accounts, in order, for a license with this exact
     * key. Returns the license and the organization that owns it.
     *
     * @param  Collection<int, string|null>  $contexts
     * @param  callable(?string, array<string, mixed>): array{licenses?: array<int, array<string, mixed>>}  $search
     * @param  array<string, mixed>  $query
     * @return array{0: array<string, mixed>|null, 1: string|null}
     */
    protected function findOwnedLicense(string $key, Collection $contexts, callable $search, array $query = []): array
    {
        foreach ($contexts as $org) {
            try {
                $matches = $search($org, [...$query, 'search' => $key, 'perPage' => 10])['licenses'] ?? [];
            } catch (CraftnetException $e) {
                // An organization you've lost access to shouldn't stop the
                // search, but anything else (such as bad credentials) should.
                if ($e->isNotAccessible()) {
                    continue;
                }

                throw $e;
            }

            foreach ($matches as $license) {
                if (hash_equals(strtoupper((string) ($license['key'] ?? '')), strtoupper($key))) {
                    return [$license, $org];
                }
            }
        }

        return [null, null];
    }

    /**
     * Show what was found in the project.
     *
     * @param  array{key: string, source: string}  $local
     */
    protected function renderProject(CraftProject $project, array $local): void
    {
        $version = $project->craftVersion();

        table(['Project', ''], [
            ['Path', $project->path()],
            ['Craft version', $version ? ($project->hasLockedVersion() ? $version : "{$version} (from composer.json; no composer.lock)") : '—'],
            ['Edition in project config', $this->displayValue($project->edition())],
            ['License key from', $local['source']],
        ]);
    }

    /**
     * Show the license and the versions it can install.
     *
     * @param  array<string, mixed>  $license
     */
    protected function renderLicense(array $license, UpdateEligibility $eligibility, ?string $installed): void
    {
        table(['License', ''], [
            ['ID', (string) $license['id']],
            ['Edition', $this->displayValue($license['editionHandle'] ?? null)],
            ['Domain', $this->displayValue($license['domain'] ?? null)],
            ['Owner', $this->owner($license)],
            ['Notes', $this->displayValue($license['notes'] ?? null)],
            ['Updates until', $this->expiry($license)],
            ['Renewal price', $this->renewalPrice($license)],
            ['Auto-renew', $this->displayValue($license['autoRenew'] ?? null)],
            ['Installed version', $this->displayValue($installed)],
            ['Last seen running', $this->displayValue($license['lastVersion'] ?? null)],
            ['Last activity', $this->date($license['lastActivityOn'] ?? null)],
        ]);

        // Without a project, the version Craft Console last saw stands in.
        $running = $installed ?? $license['lastVersion'] ?? null;
        $installedMajor = UpdateEligibility::majorOf($running);

        table(
            ['Craft', 'Latest eligible', 'Latest release', 'Needs renewal'],
            $eligibility->majors($running)
                ->map(fn ($row) => [
                    $row['major'].'.x'.($row['major'] === $installedMajor ? ($installed ? ' (installed)' : ' (last seen)') : ''),
                    $row['latestEligibleVersion'] ?? 'None',
                    $row['latestVersion'],
                    match (true) {
                        $row['versionsNeedingRenewal'] === 0 => 'No',
                        $row['latestEligibleVersion'] === null => 'Yes (every release)',
                        default => "Yes ({$row['versionsNeedingRenewal']} newer ".str('release')->plural($row['versionsNeedingRenewal']).')',
                    },
                ])
                ->all(),
        );
    }

    /**
     * Sum up what the license means for this project.
     *
     * @param  array<string, mixed>  $license
     */
    protected function renderVerdict(array $license, UpdateEligibility $eligibility, ?CraftProject $project): void
    {
        $installed = $project?->craftVersion() ?? $license['lastVersion'] ?? null;
        $major = UpdateEligibility::majorOf($installed);
        $current = $eligibility->majors($installed)->firstWhere('major', $major);
        $eligible = $current['latestEligibleVersion'] ?? $eligibility->latestEligibleVersion();
        $latest = $eligibility->latestVersion();
        $price = $this->renewalPrice($license);

        // Without a project, the version Craft Console last saw stands in.
        $seen = $project === null ? ' (last seen running)' : '';

        if ($eligibility->exceeds($installed) && ($project === null || $project->hasLockedVersion())) {
            warning($eligible
                ? "Craft {$installed}{$seen} is newer than this license allows ({$eligible}). Renew ({$price}) or the control panel will flag it."
                : "No Craft {$major} release is covered by this license. Renew ({$price}) or the control panel will flag it.");
        }

        $edition = $project?->edition();

        if ($edition && filled($license['editionHandle'] ?? null) && strcasecmp($edition, $license['editionHandle']) !== 0) {
            warning("The project runs Craft {$edition}, but the license is for Craft {$license['editionHandle']}.");
        }

        if ($eligibility->isPerpetual()) {
            info("This license gets every update. Craft {$latest} is the latest.");

            return;
        }

        $expiresOn = $eligibility->expiresOn()?->format('Y-m-d');

        if ($eligibility->hasExpired()) {
            $reach = $eligible ? "This site can update as far as Craft {$eligible}." : "No Craft {$major} release is covered.";

            warning("Updates ended {$expiresOn}. {$reach} Renewing ({$price}) unlocks Craft {$latest}.");

            $this->explainCap($eligibility);

            return;
        }

        $renewal = ($license['autoRenew'] ?? false) ? 'It renews automatically' : "Renewal is {$price}";

        info("Updates are active until {$expiresOn}, so every release so far (up to Craft {$latest}) is covered. {$renewal}.");

        if (! ($license['autoRenew'] ?? false)) {
            info('If it lapses, Craft Console caps it at the last version this site ran while licensed, so update before then.');
        }
    }

    /**
     * Explain where an expired license's cap comes from.
     */
    protected function explainCap(UpdateEligibility $eligibility): void
    {
        if ($eligibility->basis() === 'releaseDate') {
            warning('Craft Console has no last allowed version on record for this license, so this is estimated from release dates. Craft Console may allow less.');

            return;
        }

        $ceiling = $eligibility->ceiling();
        $byDate = $eligibility->latestReleasedBeforeExpiry();

        if ($byDate !== null && version_compare($byDate, $ceiling, '>')) {
            warning("Expired licenses are capped at the last version they ran while licensed ({$ceiling}), not the last release before expiry ({$byDate}). Installing anything newer than {$ceiling} needs a renewal.");
        }
    }

    /**
     * Format a license's renewal price.
     *
     * @param  array<string, mixed>  $license
     */
    protected function renewalPrice(array $license): string
    {
        $price = $license['renewalPrice'] ?? null;

        if (blank($price)) {
            return '—';
        }

        return is_numeric($price) ? '$'.number_format((float) $price, 2).'/year' : (string) $price;
    }

    /**
     * Build the --json output.
     *
     * @param  array{key: string, source: string}  $local
     * @param  array<string, mixed>|null  $license
     * @return array<string, mixed>
     */
    protected function jsonSummary(CraftProject $project, array $local, ?array $license, ?UpdateEligibility $eligibility): array
    {
        return [
            'project' => [
                'path' => $project->path(),
                'craftVersion' => $project->craftVersion(),
                'edition' => $project->edition(),
                'licenseKeySource' => $local['source'],
            ],
            'license' => $license,
            'updates' => $eligibility ? [
                'perpetual' => $eligibility->isPerpetual(),
                'expired' => $eligibility->hasExpired(),
                'expiresOn' => $eligibility->expiresOn()?->toIso8601String(),
                'latestEligibleVersion' => $eligibility->latestEligibleVersion(),
                'latestEligibleBasis' => $eligibility->basis(),
                'latestVersion' => $eligibility->latestVersion(),
                'versionsNeedingRenewal' => $eligibility->lockedVersions()->all(),
                'majors' => $eligibility->majors($project->craftVersion())->all(),
                'installedExceedsLicense' => $eligibility->exceeds($project->craftVersion()),
            ] : null,
        ];
    }
}
