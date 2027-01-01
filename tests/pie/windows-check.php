<?php

declare(strict_types=1);

use Composer\IO\IOInterface;
use Composer\Package\Loader\ArrayLoader;
use Php\Pie\Building\WindowsBuild;
use Php\Pie\Container;
use Php\Pie\DependencyResolver\Package;
use Php\Pie\Downloading\DownloadedPackage;
use Php\Pie\Installing\WindowsInstall;
use Php\Pie\Platform\TargetPhp\PhpBinaryPath;
use Php\Pie\Platform\TargetPlatform;
use Php\Pie\Platform\WindowsExtensionAssetName;

// Before publication, replace only the remote package metadata and ZIP download.
// Use the pinned PIE PHAR's own asset resolver, DLL checks, installer and INI setup.
require 'phar://' . getcwd() . '/pie.phar/vendor/autoload.php';
$metadata = json_decode(file_get_contents(__DIR__ . '/../../composer.json'), true, flags: JSON_THROW_ON_ERROR);
$metadata['version'] = 'v' . $argv[2];
$package = Package::fromComposerCompletePackage((new ArrayLoader())->load($metadata));
$platform = TargetPlatform::fromPhpBinaryPath(PhpBinaryPath::fromPhpBinaryPath(PHP_BINARY), 1, null);
$name = WindowsExtensionAssetName::zipNames($platform, $package)[0];
echo "Checking local PIE asset $name\n";
$archive = $argv[1] . '/' . $name;
$checksums = file($argv[1] . '/SHA256SUMS', FILE_IGNORE_NEW_LINES);
if (!in_array(hash_file('sha256', $archive) . '  ' . $name, $checksums, true)) {
    throw new RuntimeException("Checksum mismatch for $name");
}
$zip = new ZipArchive();
if ($zip->open($archive, ZipArchive::RDONLY) !== true || !$zip->extractTo('unpacked')) {
    throw new RuntimeException("Could not unpack $name");
}
$zip->close();

$downloaded = DownloadedPackage::fromPackageAndExtractedPath($package, realpath('unpacked'));
$container = Container::factory();
$io = $container->get(IOInterface::class);
$binary = $container->get(WindowsBuild::class)($downloaded, $platform, [], $io);
$container->get(WindowsInstall::class)($downloaded, $platform, $binary, $io, true);
