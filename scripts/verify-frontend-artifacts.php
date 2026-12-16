<?php

declare(strict_types=1);

try {
    $root = dirname(__DIR__);
    $build = realpath($root.'/public/build');
    if ($build === false || ! is_file($build.'/manifest.json')) {
        throw new RuntimeException('The Vite build manifest is missing.');
    }
    $manifest = json_decode((string) file_get_contents($build.'/manifest.json'), true, flags: JSON_THROW_ON_ERROR);
    foreach (['resources/css/app.css', 'resources/js/app.js'] as $entry) {
        if (! is_array($manifest[$entry] ?? null) || ! is_string($manifest[$entry]['file'] ?? null)) {
            throw new RuntimeException('A required browser entry is absent from the Vite manifest.');
        }
    }

    $files = [];
    foreach ($manifest as $entry) {
        foreach (array_merge([$entry['file'] ?? null], $entry['css'] ?? [], $entry['assets'] ?? []) as $path) {
            if (! is_string($path) || $path === '' || str_starts_with($path, '/')) {
                throw new RuntimeException('The Vite manifest contains an invalid file reference.');
            }
            $resolved = realpath($build.'/'.$path);
            if ($resolved === false || ! str_starts_with($resolved, $build.'/')
                || ! is_file($resolved) || filesize($resolved) === 0) {
                throw new RuntimeException('A referenced browser file is missing, empty, or outside the Vite build.');
            }
            $files[$path] = true;
        }
        foreach (array_merge($entry['imports'] ?? [], $entry['dynamicImports'] ?? []) as $import) {
            if (! is_string($import) || ! array_key_exists($import, $manifest)) {
                throw new RuntimeException('A browser import has no Vite manifest entry.');
            }
        }
    }

    foreach (['filament' => 'app', 'support' => 'support'] as $package => $published) {
        $locked = $root.'/vendor/filament/'.$package.'/dist/index.js';
        $asset = $root.'/public/js/filament/'.$package.'/'.$published.'.js';
        if (! is_file($locked) || ! is_file($asset) || hash_file('sha256', $locked) !== hash_file('sha256', $asset)) {
            throw new RuntimeException('A published Filament runtime asset differs from the locked package.');
        }
    }

    fwrite(STDOUT, 'Verified '.count($files).' Vite files and the locked Filament runtimes.'.PHP_EOL);
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->getMessage().PHP_EOL);
    exit(1);
}
