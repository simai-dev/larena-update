<?php

declare(strict_types=1);

require_once __DIR__ . '/../Support/UpdateClientFakes.php';

use Larena\UpdateClient\Packages\PackageAutoload;

// An addon installed by a batch carries the revision its signed release was built from, where a backup reads it:
// Composer's installed.php `reference` and installed.json `extra.larena-distribution.source_revision` (as every
// distribution package). Without it every backup of the site refused the addon (audit 1.7.13, msg-476ca922).
(static function (): void {
    $originals = [
        PackageAutoload::INSTALLED_JSON => json_encode(['packages' => [['name' => 'larena/core', 'version' => '1.0.0']]]),
        PackageAutoload::INSTALLED_PHP => "<?php return array(\n    'root' => array(),\n    'versions' => array(\n    ),\n);\n",
        PackageAutoload::CLASSMAP => "<?php\n\nreturn array(\n);\n",
    ];
    $revision = str_repeat('ab', 20);
    $added = static fn (?string $revision): array => [[
        'package' => 'larena/backup-remote', 'version' => '0.1.2', 'revision' => $revision,
        'composer' => json_decode('{"name":"larena/backup-remote","type":"library","extra":{"laravel":{"providers":["P"]}},"autoload":{"psr-4":{"Larena\\\\BackupRemote\\\\":"src/"}}}'),
        'classes' => ['Larena\\BackupRemote\\P' => 'src/P.php'],
    ]];

    $out = PackageAutoload::render($originals, $added($revision));
    $php = (static fn (string $code): array => eval('?>' . $code))($out[PackageAutoload::INSTALLED_PHP]);
    assert($php['versions']['larena/backup-remote']['reference'] === $revision, 'installed.php names the revision');
    $json = json_decode($out[PackageAutoload::INSTALLED_JSON], true);
    $entry = array_column($json['packages'], null, 'name')['larena/backup-remote'];
    assert($entry['extra']['larena-distribution']['source_revision'] === $revision, 'installed.json names the revision');
    assert($entry['extra']['laravel'] === ['providers' => ['P']], 'the package keeps its own extra');

    // A release without a revision (an old one) writes none and invents none.
    $out = PackageAutoload::render($originals, $added(null));
    $php = (static fn (string $code): array => eval('?>' . $code))($out[PackageAutoload::INSTALLED_PHP]);
    assert($php['versions']['larena/backup-remote']['reference'] === null);
    $entry = array_column(json_decode($out[PackageAutoload::INSTALLED_JSON], true)['packages'], null, 'name')['larena/backup-remote'];
    assert(!isset($entry['extra']['larena-distribution']));

    echo "AddedPackageRevisionTest passed.\n";
})();
