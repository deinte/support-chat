<?php

declare(strict_types=1);

arch('the package never uses the host application')
    ->expect('Deinte\SupportChat')
    ->not->toUse('App');

arch('package tests never use the host application')
    ->expect('Deinte\SupportChat\Tests')
    ->not->toUse(['App', 'Tests']);

it('names no host class anywhere in the package files', function () {
    $root = dirname(__DIR__);
    $offenders = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
        $path = $file->getPathname();

        if (! str_ends_with($path, '.php') || str_contains($path, '/vendor/')) {
            continue;
        }

        if (preg_match('/(^|[\s\\\\(])App\\\\/m', (string) file_get_contents($path))) {
            $offenders[] = substr($path, strlen($root) + 1);
        }
    }

    expect($offenders)->toBe([]);
});
