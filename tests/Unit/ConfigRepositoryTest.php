<?php

use App\Repositories\ConfigRepository;

it('stores values in a file only the current user can read', function () {
    $config = resolve(ConfigRepository::class)->set('organizations', ['acme']);

    expect($config->get('organizations'))->toBe(['acme'])
        ->and(fileperms($config->path()) & 0777)->toBe(0600);

    $config->forget('organizations');

    expect($config->get('organizations', 'default'))->toBe('default');
});

it('moves a config file from its old location', function () {
    $dir = sys_get_temp_dir().'/craft-console-'.uniqid();
    mkdir($dir.'/.craft-console', 0700, true);
    file_put_contents($dir.'/.craft-console/config.json', '{"username":"jane"}');

    $config = (new ConfigRepository($dir.'/.config/craft-console/config.json'))
        ->migrateFrom($dir.'/.craft-console/config.json');

    expect($config->get('username'))->toBe('jane')
        ->and(fileperms($config->path()) & 0777)->toBe(0600)
        ->and(file_exists($dir.'/.craft-console'))->toBeFalse();

    unlink($config->path());
    rmdir(dirname($config->path()));
    rmdir($dir.'/.config');
    rmdir($dir);
});

it('keeps an existing config file over the old one', function () {
    $dir = sys_get_temp_dir().'/craft-console-'.uniqid();
    mkdir($dir.'/old', 0700, true);
    mkdir($dir.'/new', 0700, true);
    file_put_contents($dir.'/old/config.json', '{"username":"old"}');
    file_put_contents($dir.'/new/config.json', '{"username":"new"}');

    $config = (new ConfigRepository($dir.'/new/config.json'))
        ->migrateFrom($dir.'/old/config.json');

    expect($config->get('username'))->toBe('new')
        ->and(file_exists($dir.'/old/config.json'))->toBeTrue();

    array_map('unlink', [$dir.'/old/config.json', $dir.'/new/config.json']);
    rmdir($dir.'/old');
    rmdir($dir.'/new');
    rmdir($dir);
});
