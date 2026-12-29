<?php

declare(strict_types=1);

/**
 * Build a versioned GitHub Release ZIP for wp-seo-ai.
 *
 * Usage:
 *   php bin/build-plugin-release.php 1.0.84
 *   php bin/build-plugin-release.php 1.0.84 --dist=D:/work/build
 *   php bin/build-plugin-release.php 1.0.84 --source-sha=<git commit> --manifest
 *
 * Default output: D:/work/build/wp-seo-ai-{version}.zip (never inside the plugin repo).
 * --manifest writes wp-seo-ai-{version}.manifest.json (ZIP + per-file SHA-256) next to the ZIP.
 * Does not commit, push, or create a GitHub Release.
 */

$root = dirname(__DIR__);
$versionArg = $argv[1] ?? '';
$distRoot = null;
$sourceSha = '';
$writeManifest = false;
foreach ($argv as $arg) {
    if (str_starts_with($arg, '--dist=')) {
        $distRoot = substr($arg, 7);
    }
    if (str_starts_with($arg, '--source-sha=')) {
        $sourceSha = strtolower(substr($arg, 13));
    }
    if ($arg === '--manifest') {
        $writeManifest = true;
    }
}

if ($versionArg === '' || str_starts_with($versionArg, '--')) {
    fwrite(STDERR, "Usage: php bin/build-plugin-release.php {version} [--dist=path] [--source-sha=sha] [--manifest]\n");
    fwrite(STDERR, "Example: php bin/build-plugin-release.php 1.0.84\n");
    exit(1);
}
if ($sourceSha !== '' && preg_match('/^[0-9a-f]{40}$/', $sourceSha) !== 1) {
    fwrite(STDERR, "--source-sha must be a full 40-character commit SHA\n");
    exit(1);
}

if (! defined('ABSPATH')) {
    define('ABSPATH', $root.DIRECTORY_SEPARATOR);
}

require_once $root.'/includes/class-github-release-client.php';
require_once $root.'/includes/class-release-package.php';

use OmiSeoAiBridge\Release_Package;

$result = Release_Package::build($root, $versionArg, $distRoot);

if (! ($result['ok'] ?? false)) {
    fwrite(STDERR, "RELEASE PACKAGE FAILED\n");
    foreach ($result['errors'] ?? [] as $error) {
        fwrite(STDERR, ' - '.$error."\n");
    }
    exit(1);
}

$manifest = Release_Package::manifest((string) $result['zip']);

echo "RELEASE PACKAGE OK\n";
echo 'version: '.($result['version'] ?? '')."\n";
echo 'asset: '.($result['asset_name'] ?? '')."\n";
echo 'zip: '.($result['zip'] ?? '')."\n";
echo 'sha256: '.$manifest['zip_sha256']."\n";
echo 'folder: '.($result['plugin_folder'] ?? '')."/\n";
echo 'main: '.($result['main_file'] ?? '')."\n";
foreach ($result['warnings'] ?? [] as $warning) {
    echo 'warning: '.$warning."\n";
}

if ($writeManifest) {
    $manifestPath = preg_replace('/\.zip$/', '.manifest.json', (string) $result['zip']);
    $document = [
        'plugin' => Release_Package::PLUGIN_FOLDER,
        'version' => $result['version'],
        'asset' => $result['asset_name'],
        'source_sha' => $sourceSha !== '' ? $sourceSha : null,
        'zip_mtime' => gmdate('c', Release_Package::zip_mtime()),
        'php' => PHP_VERSION,
    ] + $manifest;
    file_put_contents((string) $manifestPath, json_encode($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
    echo 'manifest: '.$manifestPath."\n";
}

exit(0);
