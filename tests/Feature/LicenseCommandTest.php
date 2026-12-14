<?php

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use LaravelZero\Framework\Exceptions\ConsoleException;

beforeEach(function () {
    CarbonImmutable::setTestNow('2026-11-25');

    $this->releases = Http::response(['name' => 'craftcms/cms', 'releases' => releases()]);
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

it('shows the license for an expired project and the version it can reach', function () {
    $path = fakeCraftProject('5.7.1');

    Http::fake([
        craftnet('licenses/cms*') => Http::response(licensePage([cmsLicense([
            'key' => str_repeat('K', 250),
            'expiresOn' => '2026-04-01T00:00:00+00:00',
            'expired' => true,
            'autoRenew' => false,
            'renewalPrice' => '99.00',
            'lastAllowedVersion' => '5.7.1',
        ])])),
        craftnet('package/craftcms/cms*') => $this->releases,
    ]);

    $this->artisan('license', ['path' => $path])
        ->expectsOutputToContain('2026-04-01 (expired)')
        ->expectsPromptsTable(
            ['Craft', 'Latest eligible', 'Latest release', 'Needs renewal'],
            [['5.x (installed)', '5.7.1', '5.12.3', 'Yes (3 newer releases)']],
        )
        ->expectsPromptsWarning('Updates ended 2026-04-01. This site can update as far as Craft 5.7.1. Renewing ($99.00/year) unlocks Craft 5.12.3.')
        ->expectsPromptsWarning('Expired licenses are capped at the last version they ran while licensed (5.7.1), not the last release before expiry (5.8.0). Installing anything newer than 5.7.1 needs a renewal.')
        ->assertSuccessful();

    Http::assertSent(fn (Request $request) => ($request->data()['search'] ?? null) === str_repeat('K', 250));
});

it('warns when the installed version is newer than the license allows', function () {
    $path = fakeCraftProject('5.12.0');

    Http::fake([
        craftnet('licenses/cms*') => Http::response(licensePage([cmsLicense([
            'key' => str_repeat('K', 250),
            'expiresOn' => '2026-04-01T00:00:00+00:00',
            'expired' => true,
            'lastAllowedVersion' => '5.8.0',
        ])])),
        craftnet('package/craftcms/cms*') => $this->releases,
    ]);

    $this->artisan('license', ['path' => $path])
        ->expectsPromptsWarning('Craft 5.12.0 is newer than this license allows (5.8.0). Renew ($99.00/year) or the control panel will flag it.')
        ->assertSuccessful();
});

it('estimates from release dates when an expired license has no last allowed version', function () {
    $path = fakeCraftProject('5.7.1');

    Http::fake([
        craftnet('licenses/cms*') => Http::response(licensePage([cmsLicense([
            'key' => str_repeat('K', 250),
            'expiresOn' => '2026-04-01T00:00:00+00:00',
            'expired' => true,
            'lastAllowedVersion' => null,
        ])])),
        craftnet('package/craftcms/cms*') => $this->releases,
    ]);

    $this->artisan('license', ['path' => $path])
        ->expectsPromptsWarning('Updates ended 2026-04-01. This site can update as far as Craft 5.8.0. Renewing ($99.00/year) unlocks Craft 5.12.3.')
        ->expectsPromptsWarning('Craft Console has no last allowed version on record for this license, so this is estimated from release dates. Craft Console may allow less.')
        ->assertSuccessful();
});

it('reports an active license', function () {
    $path = fakeCraftProject();

    Http::fake([
        craftnet('licenses/cms*') => Http::response(licensePage([cmsLicense(['key' => str_repeat('K', 250)])])),
        craftnet('package/craftcms/cms*') => $this->releases,
    ]);

    $this->artisan('license', ['path' => $path])
        ->expectsPromptsInfo('Updates are active until 2027-03-01, so every release so far (up to Craft 5.12.3) is covered. It renews automatically.')
        ->assertSuccessful();
});

it('searches the organizations you have used when the license is not personal', function () {
    $this->config->set('organizations', ['acme', 'globex']);
    $path = fakeCraftProject();

    Http::fake([
        craftnet('org/acme/licenses/cms*') => Http::response([], 403),
        craftnet('org/globex/licenses/cms*') => Http::response(licensePage([cmsLicense(['key' => str_repeat('K', 250), 'org' => 'globex', 'email' => null])])),
        craftnet('licenses/cms*') => Http::response(licensePage([])),
        craftnet('package/craftcms/cms*') => $this->releases,
    ]);

    $this->artisan('license', ['path' => $path, '--json' => true])
        ->expectsOutputToContain('"org": "globex"')
        ->assertSuccessful();
});

it('explains when nobody you can see owns the license', function () {
    $path = fakeCraftProject();

    Http::fake([
        craftnet('licenses/cms*') => Http::response(licensePage([])),
        craftnet('package/craftcms/cms*') => $this->releases,
    ]);

    $this->artisan('license', ['path' => $path])
        ->expectsPromptsWarning("The Craft license isn't owned by your personal account. Ask whoever owns it to add you to their organization, then run 'org:switch'.")
        ->assertFailed();
});

it('prints only the key without calling the API', function () {
    Http::fake();

    $this->artisan('license', ['path' => fakeCraftProject(), '--key' => true])
        ->expectsOutput(str_repeat('K', 250))
        ->assertSuccessful();

    Http::assertNothingSent();
});

it('fails outside a Craft project', function () {
    expect(fn () => $this->artisan('license', ['path' => sys_get_temp_dir()])->run())
        ->toThrow(ConsoleException::class, 'No Craft project found.');
});

it('fails outside a Craft project when nobody can pick a license', function () {
    expect(fn () => $this->artisan('license', ['--no-interaction' => true])->run())
        ->toThrow(ConsoleException::class, 'No Craft project found.');
});

it('searches your licenses when there is no Craft project', function () {
    $this->config->set('organizations', ['acme']);

    Http::fake([
        craftnet('org/acme/licenses/cms*') => Http::response(licensePage([cmsLicense([
            'id' => 7,
            'domain' => 'acme.com',
            'org' => 'acme',
            'expiresOn' => '2026-04-01T00:00:00+00:00',
            'expired' => true,
            'lastVersion' => '5.7.1',
            'lastAllowedVersion' => '5.7.1',
        ])])),
        craftnet('licenses/cms*') => Http::response(licensePage([])),
        // Two pages of plugin licenses: only seomatic is attached to license 7.
        craftnet('org/acme/licenses/plugins?*page=1*') => Http::response(licensePage([
            pluginLicense(['id' => 10, 'pluginHandle' => 'seomatic', 'cmsLicenseId' => 7, 'lastVersion' => '5.1.24', 'expiresOn' => '2026-04-01T00:00:00+00:00', 'expired' => true, 'lastAllowedVersion' => '5.1.0']),
            pluginLicense(['id' => 11, 'pluginHandle' => 'formie', 'cmsLicenseId' => 8]),
        ], total: 3, totalPages: 2)),
        craftnet('org/acme/licenses/plugins?*page=2*') => Http::response(licensePage([
            pluginLicense(['id' => 12, 'pluginHandle' => 'neo', 'cmsLicenseId' => 7, 'lastVersion' => null, 'renewalPrice' => '19.00']),
        ], total: 3, totalPages: 2)),
        craftnet('plugin-store/plugins-by-handles*') => Http::response([
            ['handle' => 'seomatic', 'packageName' => 'nystudio107/craft-seomatic'],
            ['handle' => 'neo', 'packageName' => 'spicyweb/craft-neo'],
        ]),
        craftnet('package/craftcms/cms*') => $this->releases,
        craftnet('package/nystudio107/craft-seomatic*') => Http::response(['releases' => [
            ['version' => '5.1.24', 'time' => '2026-11-24 05:54:35'],
            ['version' => '5.1.0', 'time' => '2026-01-01 00:00:00'],
        ]]),
        craftnet('package/spicyweb/craft-neo*') => Http::response(['releases' => [['version' => '5.4.0', 'time' => '2026-10-01 00:00:00']]]),
    ]);

    $this->artisan('license')
        ->expectsSearch('No Craft project here. Which license?', 'acme:7', 'acme', [
            'acme:7' => 'acme.com · Pro · updates until 2026-04-01 (expired) · acme',
        ])
        ->expectsPromptsTable(
            ['Craft', 'Latest eligible', 'Latest release', 'Needs renewal'],
            [['5.x (last seen)', '5.7.1', '5.12.3', 'Yes (3 newer releases)']],
        )
        ->expectsPromptsWarning('Updates ended 2026-04-01. This site can update as far as Craft 5.7.1. Renewing ($99.00/year) unlocks Craft 5.12.3.')
        ->expectsPromptsTable(
            ['Plugin', 'Last seen', 'Edition', 'Updates until', 'Latest eligible', 'Latest release', 'Renewal'],
            [
                ['neo', '—', 'standard', '2027-01-15', '5.4.0', '5.4.0', '$19.00/year'],
                ['seomatic', '5.1.24', 'standard', '2026-04-01 (expired)', '5.1.0', '5.1.24', '$39.00/year'],
            ],
        )
        ->expectsPromptsWarning('seomatic 5.1.24 (last seen running) is newer than its license allows (5.1.0).')
        ->expectsPromptsInfo('Renewing all 3 licenses costs $157.00/year. 2 have lapsed (Craft, seomatic): $138.00 to renew.')
        ->assertSuccessful();

    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'package/verbb'));

    Http::assertSent(fn (Request $request) => str_contains($request->url(), 'org/acme/licenses/cms')
        && $request['search'] === 'acme');
});

it('reports plugin licenses alongside the Craft license', function () {
    $path = fakeCraftProject('5.7.1', [
        '.env' => "SEOMATIC_LICENSE=SEOKEY123\n",
        'composer.lock' => json_encode(['packages' => [
            ['name' => 'craftcms/cms', 'version' => '5.7.1'],
            ['name' => 'nystudio107/craft-seomatic', 'version' => 'v5.1.0', 'type' => 'craft-plugin', 'extra' => ['handle' => 'seomatic']],
            ['name' => 'verbb/formie', 'version' => '3.0.0', 'type' => 'craft-plugin', 'extra' => ['handle' => 'formie']],
            ['name' => 'acme/private-plugin', 'version' => '1.0.0', 'type' => 'craft-plugin', 'extra' => ['handle' => 'private-plugin']],
        ]]),
        'config/project/project.yaml' => <<<'YAML'
            system:
              edition: pro
            plugins:
              seomatic:
                edition: pro
                enabled: true
                licenseKey: $SEOMATIC_LICENSE
                settings:
                  pluginName: SEO
              formie:
                edition: standard
                enabled: true
                licenseKey: FORMIEKEY
              private-plugin:
                edition: standard
                enabled: false
            YAML,
    ]);

    Http::fake([
        craftnet('licenses/cms*') => Http::response(licensePage([cmsLicense([
            'key' => str_repeat('K', 250),
            'expiresOn' => '2026-04-01T00:00:00+00:00',
            'expired' => true,
            'renewalPrice' => '99.00',
        ])])),
        craftnet('licenses/plugins?*SEOKEY123*') => Http::response(licensePage([pluginLicense([
            'pluginHandle' => 'seomatic',
            'edition' => 'standard',
            'key' => 'SEOKEY123',
            'cmsLicenseId' => 1,
            'expiresOn' => '2026-12-31T00:00:00+00:00',
            'renewalPrice' => '39.00',
        ])])),
        craftnet('licenses/plugins*') => Http::response(licensePage([])),
        craftnet('package/craftcms/cms*') => $this->releases,
        craftnet('package/nystudio107/craft-seomatic*') => Http::response(['releases' => [
            ['version' => '5.1.24', 'time' => '2026-11-24 05:54:35'],
            ['version' => '5.1.0', 'time' => '2026-01-01 00:00:00'],
        ]]),
        craftnet('package/verbb/formie*') => Http::response(['releases' => [['version' => '3.1.0', 'time' => '2026-10-01 00:00:00']]]),
        craftnet('package/acme/private-plugin*') => Http::response(['message' => 'Invalid package name'], 404),
    ]);

    $this->artisan('license', ['path' => $path])
        ->expectsPromptsTable(
            ['Plugin', 'Installed', 'Edition', 'Updates until', 'Latest eligible', 'Latest release', 'Renewal'],
            [
                ['formie', '3.0.0', 'standard', 'Not in your accounts', '—', '3.1.0', '—'],
                ['private-plugin (disabled)', '1.0.0', 'standard', 'No license key', '—', 'Not on Packagist', '—'],
                ['seomatic', '5.1.0', 'standard', '2026-12-31', '5.1.24', '5.1.24', '$39.00/year'],
            ],
        )
        ->expectsPromptsWarning('seomatic runs the pro edition, but its license is for standard.')
        ->expectsPromptsWarning('Not found in your accounts: formie. They may belong to a client or another organization.')
        ->expectsPromptsInfo('Renewing all 2 licenses costs $138.00/year. 1 has lapsed (Craft): $99.00 to renew.')
        ->assertSuccessful();

    Http::assertSent(fn (Request $request) => str_contains($request->url(), 'licenses/plugins')
        && $request['search'] === 'SEOKEY123'
        && $request['pluginHandle'] === 'seomatic');
});

it('skips plugins with --no-plugins', function () {
    $path = fakeCraftProject('5.7.1', [
        'config/project/project.yaml' => "system:\n  edition: pro\nplugins:\n  formie:\n    licenseKey: FORMIEKEY\n",
    ]);

    Http::fake([
        craftnet('licenses/cms*') => Http::response(licensePage([cmsLicense(['key' => str_repeat('K', 250)])])),
        craftnet('package/craftcms/cms*') => $this->releases,
    ]);

    $this->artisan('license', ['path' => $path, '--no-plugins' => true])->assertSuccessful();

    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'licenses/plugins'));
});

it('words the renewal summary for a single license', function () {
    $path = fakeCraftProject();

    Http::fake([
        craftnet('licenses/cms*') => Http::response(licensePage([cmsLicense(['key' => str_repeat('K', 250)])])),
        craftnet('package/craftcms/cms*') => $this->releases,
    ]);

    $this->artisan('license', ['path' => $path])
        ->expectsPromptsInfo('Renewing this license costs $99.00/year.')
        ->assertSuccessful();
});

/**
 * A project updated past its expired licenses, as Craft Console sees it:
 * Craft and SEOmatic are capped at the versions they last ran while licensed.
 */
function fakeCappedProject(string $craft, string $seomatic): string
{
    Http::fake([
        craftnet('licenses/cms*') => Http::response(licensePage([cmsLicense([
            'key' => str_repeat('K', 250),
            'expiresOn' => '2026-11-27T00:00:00+00:00',
            'expired' => true,
            'lastAllowedVersion' => '5.12.0',
        ])])),
        craftnet('licenses/plugins?*SEOKEY123*') => Http::response(licensePage([pluginLicense([
            'key' => 'SEOKEY123',
            'expiresOn' => '2026-11-27T00:00:00+00:00',
            'expired' => true,
            'lastAllowedVersion' => '5.1.0',
        ])])),
        craftnet('package/craftcms/cms*') => Http::response(['releases' => releases()]),
        craftnet('package/nystudio107/craft-seomatic*') => Http::response(['releases' => [
            ['version' => '5.1.24', 'time' => '2026-11-24 05:54:35'],
            ['version' => '5.1.0', 'time' => '2026-01-01 00:00:00'],
        ]]),
    ]);

    return fakeCraftProject($craft, [
        'composer.lock' => json_encode(['packages' => [
            ['name' => 'craftcms/cms', 'version' => $craft],
            ['name' => 'nystudio107/craft-seomatic', 'version' => $seomatic, 'type' => 'craft-plugin', 'extra' => ['handle' => 'seomatic']],
        ]]),
        'config/project/project.yaml' => "system:\n  edition: pro\nplugins:\n  seomatic:\n    edition: standard\n    licenseKey: SEOKEY123\n",
    ]);
}

it('caps expired licenses at their last allowed version, not the last release before expiry', function () {
    CarbonImmutable::setTestNow('2026-12-10');

    $path = fakeCappedProject('5.12.0', '5.1.0');

    $this->withoutMockingConsoleOutput()->artisan('license', ['path' => $path, '--json' => true]);

    $json = json_decode(Artisan::output(), true);

    expect($json['updates'])->toMatchArray([
        'latestEligibleVersion' => '5.12.0',
        'latestEligibleBasis' => 'lastAllowedVersion',
        'versionsNeedingRenewal' => ['5.12.3'],
        'installedExceedsLicense' => false,
    ])->and($json['plugins'][0])->toMatchArray([
        'latestEligibleVersion' => '5.1.0',
        'latestEligibleBasis' => 'lastAllowedVersion',
        'exceedsLicense' => false,
    ]);
});

it('prints a pin for each package an expired license caps', function () {
    CarbonImmutable::setTestNow('2026-12-10');

    $this->artisan('license', ['path' => fakeCappedProject('5.12.0', '5.1.0'), '--constraints' => true])
        ->expectsOutput('craftcms/cms:5.12.0')
        ->expectsOutput('nystudio107/craft-seomatic:5.1.0')
        ->assertSuccessful();
});

it('fails the check when composer.lock has versions past the license cap', function () {
    CarbonImmutable::setTestNow('2026-12-10');

    $this->artisan('license', ['path' => fakeCappedProject('5.12.3', '5.1.24'), '--check' => true])
        ->expectsPromptsWarning('craftcms/cms 5.12.3 is newer than its license allows (5.12.0).')
        ->expectsPromptsWarning('nystudio107/craft-seomatic 5.1.24 is newer than its license allows (5.1.0).')
        ->assertFailed();
});

it('passes the check when every version is within its license', function () {
    CarbonImmutable::setTestNow('2026-12-10');

    $this->artisan('license', ['path' => fakeCappedProject('5.12.0', '5.1.0'), '--check' => true])
        ->expectsPromptsInfo('Every installed version is within its license, with no known security advisories.')
        ->assertSuccessful();
});

/**
 * Packagist advisories: a critical Craft one fixed in 5.12.3, after the
 * 5.12.0 cap in fakeCappedProject(), and a SEOmatic one fixed in 5.1.24.
 */
function advisories(): array
{
    return [
        'craftcms/cms' => [[
            'advisoryId' => 'PKSA-1',
            'title' => 'Unauthenticated SQL injection via GraphQL',
            'cve' => 'CVE-2026-0001',
            'link' => 'https://example.com/PKSA-1',
            'affectedVersions' => '>=5.0.0,<5.12.3|>=4.0.0,<4.16.9',
            'severity' => 'critical',
            'reportedAt' => '2026-12-10 18:03:22',
        ], [
            'advisoryId' => 'PKSA-2',
            'title' => 'An old XSS',
            'cve' => null,
            'affectedVersions' => '<3.4.0',
            'severity' => 'medium',
        ]],
        'nystudio107/craft-seomatic' => [[
            'advisoryId' => 'PKSA-3',
            'title' => 'Cross-site scripting in SEOmatic',
            'cve' => null,
            'affectedVersions' => '>=5.0.0,<5.1.24',
            'severity' => 'high',
        ]],
    ];
}

it('warns about security advisories and whether the fix needs a renewal', function () {
    CarbonImmutable::setTestNow('2026-12-10');
    $this->advisories = advisories();

    $this->artisan('license', ['path' => fakeCappedProject('5.12.0', '5.1.0')])
        ->expectsPromptsWarning('Craft 5.12.0 is affected by 1 critical security advisory: Unauthenticated SQL injection via GraphQL (CVE-2026-0001). Fixed in 5.12.3, which needs a license renewal ($99.00/year).')
        ->expectsPromptsWarning('seomatic 5.1.0 is affected by 1 high security advisory: Cross-site scripting in SEOmatic. Fixed in 5.1.24, which needs a license renewal ($39.00/year).')
        ->assertSuccessful();

    Http::assertSent(fn (Request $request) => str_starts_with($request->url(), 'https://packagist.org/api/security-advisories/')
        && $request['packages'] === ['craftcms/cms', 'nystudio107/craft-seomatic']);
});

it('reports security advisories in JSON', function () {
    CarbonImmutable::setTestNow('2026-12-10');
    $this->advisories = advisories();

    $this->withoutMockingConsoleOutput()->artisan('license', ['path' => fakeCappedProject('5.12.0', '5.1.0'), '--json' => true]);

    $json = json_decode(Artisan::output(), true);

    expect($json['security'])->toMatchArray(['checked' => true, 'error' => null])
        ->and($json['security']['craft'])->toMatchArray([
            'version' => '5.12.0',
            'severity' => 'critical',
            'fixedInVersion' => '5.12.3',
            'fixNeedsRenewal' => true,
        ])
        ->and($json['security']['craft']['advisories'])->toHaveCount(1)
        ->and($json['plugins'][0]['security'])->toMatchArray(['severity' => 'high', 'fixedInVersion' => '5.1.24']);
});

it('fails the check when an installed version has a security advisory', function () {
    CarbonImmutable::setTestNow('2026-12-10');
    $this->advisories = advisories();

    $this->artisan('license', ['path' => fakeCappedProject('5.12.0', '5.1.0'), '--check' => true])
        ->expectsPromptsWarning('craftcms/cms 5.12.0 is affected by 1 critical security advisory: Unauthenticated SQL injection via GraphQL (CVE-2026-0001). Fixed in 5.12.3, which needs a license renewal ($99.00/year).')
        ->expectsPromptsWarning('nystudio107/craft-seomatic 5.1.0 is affected by 1 high security advisory: Cross-site scripting in SEOmatic. Fixed in 5.1.24, which needs a license renewal ($39.00/year).')
        ->assertFailed();
});

it('skips security advisories with --no-advisories', function () {
    CarbonImmutable::setTestNow('2026-12-10');
    $this->advisories = advisories();

    $this->artisan('license', ['path' => fakeCappedProject('5.12.0', '5.1.0'), '--check' => true, '--no-advisories' => true])
        ->expectsPromptsInfo('Every installed version is within its license.')
        ->assertSuccessful();

    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'packagist.org'));
});
