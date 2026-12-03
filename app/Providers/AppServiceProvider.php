<?php

namespace App\Providers;

use App\Clients\Craftnet;
use App\Repositories\ConfigRepository;
use App\Support\Environment;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(ConfigRepository::class, function () {
            $config = new ConfigRepository($this->configPath());

            // Earlier versions kept the config in ~/.craft-console, so carry
            // it over to the new location instead of asking to log in again.
            if (! $this->env('CRAFT_CONSOLE_CONFIG')) {
                $config->migrateFrom($this->homePath().'/.craft-console/config.json');
            }

            return $config;
        });

        $this->app->singleton(Environment::class, function () {
            return new Environment(getcwd() ?: null);
        });

        $this->app->singleton(Craftnet::class, function () {
            return (new Craftnet)->resolveCredentialsUsing(function () {
                $config = $this->app->make(ConfigRepository::class);
                $environment = $this->app->make(Environment::class);

                // A username and key are only used as a pair, so a site that
                // sets just one can't mix with the saved credentials.
                $username = $environment->get('CRAFT_CONSOLE_USERNAME');
                $apiKey = $environment->get('CRAFT_CONSOLE_API_KEY');

                if ($username !== null && $apiKey !== null) {
                    return [$username, $apiKey];
                }

                return [$config->get('username'), $config->get('api_key')];
            });
        });
    }

    /**
     * Resolve where the CLI keeps its configuration file.
     */
    protected function configPath(): string
    {
        if ($path = $this->env('CRAFT_CONSOLE_CONFIG')) {
            return $path;
        }

        $base = $this->env('XDG_CONFIG_HOME') ?? $this->homePath().'/.config';

        return $base.'/craft-console/config.json';
    }

    /**
     * Get the current user's home directory.
     */
    protected function homePath(): string
    {
        return $_SERVER['HOME'] ?? $_SERVER['USERPROFILE'] ?? sys_get_temp_dir();
    }

    /**
     * Read an environment variable, treating empty values as missing.
     */
    protected function env(string $key): ?string
    {
        $value = $_SERVER[$key] ?? $_ENV[$key] ?? getenv($key);

        return is_string($value) && $value !== '' ? $value : null;
    }
}
