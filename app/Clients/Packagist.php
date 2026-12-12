<?php

namespace App\Clients;

use App\Exceptions\PackagistException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * A client for Packagist's security advisory API, the database behind
 * composer audit.
 *
 * @see https://packagist.org/apidoc#list-security-advisories
 */
class Packagist
{
    public const ADVISORIES_URL = 'https://packagist.org/api/security-advisories/';

    /**
     * Get the security advisories for the given packages, keyed by package
     * name. Packages without advisories are left out.
     *
     * @param  array<int, string>  $packages
     * @return array<string, array<int, array<string, mixed>>>
     */
    public function securityAdvisories(array $packages): array
    {
        $packages = array_values(array_unique(array_filter($packages)));

        if ($packages === []) {
            return [];
        }

        try {
            // POST, so a project with many plugins can't outgrow the URL.
            $response = Http::asForm()
                ->acceptJson()
                ->timeout(30)
                ->withUserAgent('craft-console-cli/'.config('app.version'))
                ->post(self::ADVISORIES_URL, ['packages' => $packages]);
        } catch (ConnectionException $e) {
            throw new PackagistException('Could not reach Packagist: '.$e->getMessage());
        }

        if ($response->failed()) {
            throw new PackagistException("Packagist responded with HTTP {$response->status()}.");
        }

        return (array) ($response->json('advisories') ?? []);
    }
}
