<?php

declare(strict_types=1);

require_once __DIR__ . '/../Support/IntegritySiteKit.php';
require_once __DIR__ . '/../Support/UpdateClientFakes.php';

use Larena\Filesystem\Enums\FileLifecycleClass;
use Larena\Filesystem\Enums\FileVisibility;
use Larena\Filesystem\Runtime\ArrayLogicalFile;
use Larena\Filesystem\Runtime\ArrayStorageBlobReference;
use Larena\Licensing\Runtime\StaticCapability;
use Larena\UpdateClient\Contracts\ArtifactVerificationResult;
use Larena\UpdateClient\Contracts\EntitlementSnapshot;
use Larena\UpdateClient\Contracts\UpdateManifest;
use Larena\UpdateClient\Data\UpdateCycleRequest;
use Larena\UpdateClient\Enums\ArtifactVerificationStatus;
use Larena\UpdateClient\Enums\UpdateCycleState;
use Larena\UpdateClient\Integrity\FindingStore;
use Larena\UpdateClient\Integrity\IntegrityLayout;
use Larena\UpdateClient\Integrity\IntegrityScanner;
use Larena\UpdateClient\Integrity\SignedBaseline;
use Larena\UpdateClient\Packages\AddonCarry;
use Larena\UpdateClient\Packages\InstalledPackages;
use Larena\UpdateClient\Packages\PackageBatch;
use Larena\UpdateClient\Packages\PackageBatchCandidate;
use Larena\UpdateClient\Packages\PackageList;
use Larena\UpdateClient\Packages\PackageListVerifier;
use Larena\UpdateClient\Packages\PackageSource;
use Larena\UpdateClient\Packages\PackageUpdateLicence;
use Larena\UpdateClient\Release\RecordingReleaseActivation;
use Larena\UpdateClient\Release\RecordingUpdateSite;
use Larena\UpdateClient\Release\ReleaseArchiveExtractor;
use Larena\UpdateClient\Release\ReleasePointer;
use Larena\UpdateClient\Release\ReleaseSharedLinks;
use Larena\UpdateClient\Release\ReleaseSignatureVerifier;
use Larena\UpdateClient\Release\ReleaseUpdateCycle;
use Larena\UpdateClient\Runtime\InMemoryUpdateExecutionStore;
use Larena\UpdateClient\Runtime\RecordingUpdateLifecycleAudit;
use Larena\UpdateClient\Tests\Support\FakeUpdateHttpClient;
use Larena\UpdateClient\Tests\Support\IntegritySiteKit as Site;
use Larena\UpdateClient\Tests\Support\UpdateClientTestKit as Kit;

// A set update keeps the addons a package batch installed (audit 1.7.13 → 1.7.15, msg-5f054937: the addon was silently
// left out of the new release). Site 1.3.0 with the addon larena/addon from a batch → set release 1.4.0: the addon goes
// along in the same cycle, or a compatible newer version of it does, or the update is refused before anything switches.
// Keys are throwaway pairs made here; sources are folders; nothing leaves the machine.
(static function (): void {
    $pair = sodium_crypto_sign_keypair();
    $secret = sodium_crypto_sign_secretkey($pair);
    $keys = ['release.test' => base64_encode(sodium_crypto_sign_publickey($pair))];
    $verifier = new ReleaseSignatureVerifier($keys);
    $sign = static fn (string $bytes): string => (string) json_encode(['key_id' => 'release.test', 'signature' => base64_encode(sodium_crypto_sign_detached($bytes, $secret))]);
    $root = Kit::temp('addon-carry');
    $now = new DateTimeImmutable('2026-11-26T12:00:00+00:00');

    $composer = static fn (string $package, string $namespace, array $extra = []): string => (string) json_encode(
        ['name' => $package, 'type' => 'library', 'autoload' => ['psr-4' => [$namespace . '\\' => 'src/']]] + $extra, JSON_UNESCAPED_SLASHES);
    $installed = static fn (string $package, string $version, string $namespace): array => ['name' => $package, 'version' => $version,
        'type' => 'library', 'autoload' => ['psr-4' => [$namespace . '\\' => 'src/']], 'install-path' => '../' . $package];
    $versionEntry = static fn (string $package, string $version): string => "        '{$package}' => array(\n"
        . "            'pretty_version' => '{$version}',\n            'version' => '{$version}.0',\n            'reference' => null,\n"
        . "            'type' => 'library',\n            'install_path' => __DIR__ . '/../{$package}',\n            'aliases' => array(),\n"
        . "            'dev_requirement' => false,\n        ),\n";

    /** The files of set release `$version` as the distribution builds it (authoritative class map). */
    $setFiles = static function (string $version) use ($composer, $installed, $versionEntry): array {
        $files = [
            'artisan' => "<?php // {$version}\n",
            'bootstrap/app.php' => "<?php return 'app';\n",
            'public/index.php' => "<?php echo 'site';\n",
            'vendor/autoload.php' => "<?php // autoload\n",
            'vendor/composer/autoload_classmap.php' => "<?php\n\n\$vendorDir = dirname(__DIR__);\n\$baseDir = dirname(\$vendorDir);\n\nreturn array(\n"
                . "    'Larena\\\\Core\\\\Core' => \$vendorDir . '/larena/core/src/Core.php',\n);\n",
            'vendor/composer/autoload_real.php' => "<?php\n// \$loader->setClassMapAuthoritative(true);\n",
            'vendor/composer/autoload_static.php' => "<?php\n\nnamespace Composer\\Autoload;\n\nclass ComposerStaticInitAddonCarryTest\n{\n"
                . "    public static \$classMap = array (\n"
                . "        'Larena\\\\Core\\\\Core' => __DIR__ . '/..' . '/larena/core/src/Core.php',\n    );\n}\n",
            'vendor/composer/installed.json' => (string) json_encode(['packages' => [$installed('larena/core', $version, 'Larena\\Core')],
                'dev' => false, 'dev-package-names' => []], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n",
            'vendor/composer/installed.php' => "<?php return array(\n    'root' => array(\n        'name' => 'simai/larena',\n    ),\n    'versions' => array(\n"
                . $versionEntry('larena/core', $version) . "    ),\n);\n",
            'vendor/larena/core/composer.json' => $composer('larena/core', 'Larena\\Core'),
            'vendor/larena/core/src/Core.php' => "<?php\nnamespace Larena\\Core;\nfinal class Core { public const VERSION = '{$version}'; }\n",
        ];
        ksort($files, SORT_STRING);

        return $files;
    };
    /** A signed set release with its file list in a download folder: [release.json, signature, archive path]. */
    $set = static function (string $version, string $folder) use ($setFiles, $sign): array {
        $files = $setFiles($version);
        $archive = Site::tar($files);
        $entries = [];
        foreach ($files as $path => $data) {
            $entries[$path] = ['path' => $path, 'type' => 'file', 'bytes' => strlen($data), 'sha256' => hash('sha256', $data)];
            $parts = explode('/', $path);
            array_pop($parts);
            for ($i = 1; $i <= count($parts); $i++) {
                $dir = implode('/', array_slice($parts, 0, $i));
                $entries[$dir] = ['path' => $dir, 'type' => 'dir', 'bytes' => 0];
            }
        }
        ksort($entries, SORT_STRING);
        $list = (string) json_encode(['schema' => 'larena.release-files', 'schema_version' => 1, 'product' => 'larena', 'version' => $version,
            'archive_sha256' => hash('sha256', $archive), 'entries' => array_values($entries),
            'core_files' => ['bootstrap/app.php', 'public/index.php', 'vendor/autoload.php']], JSON_UNESCAPED_SLASHES);
        $bytes = (string) json_encode(['schema' => 'larena.release', 'schema_version' => 1, 'product' => 'larena', 'version' => $version,
            'channel' => 'stable', 'minimum_version' => '1.0.0', 'php' => '^8.3',
            'archive' => ['file' => 'larena-' . $version . '.tar.gz', 'sha256' => hash('sha256', $archive), 'bytes' => strlen($archive)],
            'files' => ['file' => 'files.json', 'sha256' => hash('sha256', $list), 'bytes' => strlen($list)],
            'packages' => ['larena/core' => str_repeat('a', 40)], 'backward_incompatible_migrations' => false, 'notes' => []], JSON_UNESCAPED_SLASHES);
        if (!is_dir($folder)) {
            mkdir($folder, 0755, true);
        }
        file_put_contents($folder . '/larena-' . $version . '.tar.gz', $archive);
        file_put_contents($folder . '/files.json', $list);

        return [$bytes, $sign($bytes), $folder . '/larena-' . $version . '.tar.gz'];
    };
    /** A site on set 1.3.0 with its cycle. */
    $world = static function (string $name) use ($root, $set, $verifier): array {
        $site = $root . '/' . $name;
        foreach (['app/public', 'framework/cache', 'framework/sessions', 'framework/views', 'logs'] as $folder) {
            mkdir($site . '/storage/' . $folder, 0755, true);
        }
        file_put_contents($site . '/.env', "APP_KEY=test\n");
        [$bytes, $signature, $archive] = $set('1.3.0', $root . '/' . $name . '-set-1.3.0');
        (new ReleaseArchiveExtractor())->extract($verifier->verify($bytes, $signature, '1.0.0'), $archive, $site, null, $bytes, $signature);
        ReleaseSharedLinks::link($site, '1.3.0');
        (new ReleasePointer($site))->switchTo('1.3.0');
        $fake = new RecordingUpdateSite('1.3.0', ['page:1']);
        $cycle = new ReleaseUpdateCycle($site, $verifier, new ReleaseArchiveExtractor(), $fake, $fake, $fake, $fake, $fake, $fake,
            [$fake, new RecordingReleaseActivation()], new InMemoryUpdateExecutionStore(), new RecordingUpdateLifecycleAudit());

        return ['site' => $site, 'fake' => $fake, 'cycle' => $cycle, 'pointer' => new ReleasePointer($site)];
    };
    $revision = str_repeat('c', 40);
    /** The addon release `$version` (closed), its rule on the product, its archive. */
    $addon = static function (string $version, string $larena) use ($sign, $composer, $revision): array {
        $files = [
            'composer.json' => $composer('larena/addon', 'Larena\\Addon', ['extra' => ['laravel' => ['providers' => ['Larena\\Addon\\AddonServiceProvider']]]]),
            'src/Addon.php' => "<?php\nnamespace Larena\\Addon;\nfinal class Addon { public const VERSION = '{$version}'; }\n",
        ];
        $archive = Site::tar($files);
        $release = (string) json_encode([
            'schema' => 'larena.package-release', 'schema_version' => 1, 'product' => 'larena', 'package' => 'larena/addon', 'version' => $version,
            'revision' => $revision, 'released_at' => '2026-11-20T10:00:00+00:00', 'distribution' => 'closed',
            'archive' => ['file' => 'larena-addon-' . $version . '.tar.gz', 'sha256' => hash('sha256', $archive), 'bytes' => strlen($archive)],
            'requires' => ['larena' => $larena, 'packages' => ['larena/core' => '^1.3']], 'backward_incompatible_migrations' => false,
        ], JSON_UNESCAPED_SLASHES);

        return ['release' => $release, 'signature' => $sign($release), 'archive' => $archive, 'version' => $version];
    };
    $list = static function (array $packages, int $version = 7) use ($sign): array {
        $bytes = (string) json_encode([
            'schema' => 'larena.package-list', 'schema_version' => 1, 'product' => 'larena', 'channel' => 'stable', 'list_version' => $version,
            'issued_at' => '2026-11-26T11:00:00+00:00', 'expires_at' => '2026-12-03T11:00:00+00:00',
            'packages' => array_map(static fn (array $p): array => ['release' => $p['release'], 'signature' => json_decode($p['signature'], true)], $packages),
        ], JSON_UNESCAPED_SLASHES);

        return [$bytes, $sign($bytes)];
    };
    $licence = static fn (bool $covers): PackageUpdateLicence => new class ($covers) implements PackageUpdateLicence {
        public function __construct(private bool $covers)
        {
        }

        public function refusal(string $package, DateTimeImmutable $releasedAt): ?string
        {
            return $this->covers ? null : 'updates_period_ended';
        }

        public function updatesUntil(string $package): ?DateTimeImmutable
        {
            return null;
        }

        public function packages(): array
        {
            return [];
        }
    };
    $request = static function (string $key): UpdateCycleRequest {
        $manifest = new UpdateManifest('release.v1_4_0', 'stable', ['larena/core'], 'signature:release', true);
        $artifact = new ArtifactVerificationResult('release.archive', 'sha256:' . str_repeat('e', 64), 'signature:release', $manifest->manifestKey, ArtifactVerificationStatus::Verified, true, true);

        return new UpdateCycleRequest('user:1', 'correlation:' . $key, $key, 'update.plan.release', $manifest,
            new EntitlementSnapshot('site.entitlement', 'site-fixture', ['update.install'], true, true, true),
            new StaticCapability('update.install', 'larena/update'), $artifact,
            new ArrayLogicalFile('logical:release', 'release', new ArrayStorageBlobReference($artifact->checksum, 'fixture', 10, 'application/gzip'), FileVisibility::Internal, FileLifecycleClass::Temporary),
            ReleaseUpdateCycle::STEPS,
        );
    };
    /** Installs the addon on a 1.3.0 site through a batch, as `larena:update:packages --only=… --apply` does. */
    $install = static function (array $w, array $package) use ($root, $verifier, $list, $licence, $request, $now): void {
        $path = $root . '/batch-' . basename($w['site']) . '.tar.gz';
        file_put_contents($path, $package['archive']);
        $signed = $list([$package]);
        $done = $w['cycle']->applyCandidate($request('install:' . basename($w['site'])), new PackageBatchCandidate($verifier, new ReleaseArchiveExtractor(), $licence(true),
            new PackageBatch($signed[0], $signed[1], ['larena/addon' => $package['version']], ['larena/addon' => $path]), 'stable', static fn (): DateTimeImmutable => $now));
        Kit::check($done->state === UpdateCycleState::Completed, 'the addon installs through a batch: ' . $done->reasonCode);
    };
    /** The carry with a folder source serving the signed list and the archives. */
    $carry = static function (string $name, array $listed, ?PackageUpdateLicence $covers = null) use ($root, $verifier, $list, $licence, $now): AddonCarry {
        $folder = $root . '/' . $name . '-source';
        mkdir($folder . '/packages', 0755, true);
        [$bytes, $signature] = $list($listed, 8);
        file_put_contents($folder . '/packages/packages.json', $bytes);
        file_put_contents($folder . '/packages/packages.json.sig', $signature);
        foreach ($listed as $p) {
            mkdir($folder . '/packages/download/larena/addon/v' . $p['version'], 0755, true);
            file_put_contents($folder . '/packages/download/larena/addon/v' . $p['version'] . '/larena-addon-' . $p['version'] . '.tar.gz', $p['archive']);
        }
        $source = new PackageSource(new FakeUpdateHttpClient(static fn () => throw new RuntimeException('no network')), ['file://' . $folder], $root . '/' . $name . '-downloads');

        return new AddonCarry($verifier, new ReleaseArchiveExtractor(), $covers ?? $licence(true), static function () use ($source, $verifier, $now): array {
            [$bytes, $signature, $from] = $source->list();

            return [(new PackageListVerifier($verifier))->verify($bytes, $signature, 'stable', $now), $from];
        }, $source);
    };
    $scan = static function (string $site) use ($keys): array {
        $layout = new IntegrityLayout((string) realpath($site . '/current'), $site . '/storage/app/larena/integrity', IntegrityLayout::storageRoots($site . '/storage'));
        $scanner = new IntegrityScanner($layout, static fn (): SignedBaseline => SignedBaseline::load($layout, $keys), new FindingStore($layout));
        $scanner->start('test', true);

        return (array) ($scanner->runToEnd()['current'] ?? []);
    };
    $addonEntry = static function (string $release): array {
        $json = json_decode((string) file_get_contents($release . '/vendor/composer/installed.json'), true);

        return array_column($json['packages'], null, 'name')['larena/addon'] ?? [];
    };

    try {
        // 1. N with an added package → apply N+1: the addon is in the new release with its revision and record.
        $w = $world('carry');
        $one = $addon('1.0.0', '>=1.3 <2.0');
        $install($w, $one);
        $before = (string) $w['pointer']->current();
        [$bytes, $signature, $archive] = $set('1.4.0', $root . '/carry-set-1.4.0');
        $done = $w['cycle']->apply($request('carry:apply'), $bytes, $signature, $archive, 'stable', $carry('carry', [$one]));
        Kit::check($done->state === UpdateCycleState::Completed, 'the set update completes with the addon: ' . $done->reasonCode);
        $current = (string) realpath($w['site'] . '/current');
        Kit::check($w['pointer']->currentVersion() === '1.4.0' && str_starts_with((string) $w['pointer']->current(), '1.4.0-p'), 'the site runs 1.4.0 in a release with the addon: ' . $w['pointer']->current());
        Kit::check(file_get_contents($current . '/vendor/larena/core/src/Core.php') === $setFiles('1.4.0')['vendor/larena/core/src/Core.php']
            && str_contains((string) file_get_contents($current . '/vendor/larena/addon/src/Addon.php'), "'1.0.0'"), 'the new set and the addon\'s code are both in it');
        $entry = $addonEntry($current);
        Kit::check(($entry['version'] ?? null) === '1.0.0' && ($entry['extra']['larena-distribution']['source_revision'] ?? null) === $revision
            && ($entry['extra']['laravel']['providers'][0] ?? null) === 'Larena\\Addon\\AddonServiceProvider', 'installed.json names the addon with its revision');
        $versions = require $current . '/vendor/composer/installed.php';
        Kit::check(($versions['versions']['larena/addon']['reference'] ?? null) === $revision && ($versions['versions']['larena/core']['pretty_version'] ?? null) === '1.4.0',
            'installed.php has the new core and the addon with its revision');
        Kit::check(str_contains((string) file_get_contents($current . '/vendor/composer/autoload_classmap.php'), "'Larena\\\\Addon\\\\Addon' =>"), 'the addon\'s class is in the class map');
        $record = InstalledPackages::read($current, '1.4.0');
        Kit::check($record->added === ['larena/addon'] && ($record->kept['larena/addon']['version'] ?? null) === '1.0.0'
            && is_file($current . '/.larena-packages/larena/addon/larena-addon-1.0.0.tar.gz'), 'the record keeps the addon as added, with its signed release and archive');
        Kit::check(!is_dir($w['site'] . '/releases/1.4.0') && is_dir($w['site'] . '/releases/' . $before), 'cleanup removed the bare set folder; the previous release stays');
        $run = $scan($w['site']);
        Kit::check($run['result'] === IntegrityScanner::UNCHANGED, 'integrity of the new release accepts the carried addon: ' . $run['result'] . ' ' . $run['reason']);
        Kit::check(count(preg_grep('/\Aactivate:/', $w['fake']->journal)) === 2, 'one switch for the set update (one for the batch before)');

        // 1b. The kept archive is gone: it is fetched again through the package download path.
        $w = $world('carry-fetch');
        $install($w, $one);
        $kept = (string) realpath($w['site'] . '/current') . '/.larena-packages/larena/addon/larena-addon-1.0.0.tar.gz';
        unlink($kept);
        [$bytes, $signature, $archive] = $set('1.4.0', $root . '/carry-fetch-set-1.4.0');
        $done = $w['cycle']->apply($request('carry:fetch'), $bytes, $signature, $archive, 'stable', $carry('carry-fetch', [$one]));
        Kit::check($done->state === UpdateCycleState::Completed && is_file((string) realpath($w['site'] . '/current') . '/.larena-packages/larena/addon/larena-addon-1.0.0.tar.gz'),
            'a missing kept archive is downloaded again: ' . $done->reasonCode);

        // 2. An incompatible addon without a compatible version: refused before activation, the current release untouched.
        $w = $world('refuse');
        $old = $addon('1.0.0', '>=1.3 <1.4');
        $install($w, $old);
        $before = (string) $w['pointer']->current();
        $journal = count($w['fake']->journal);
        [$bytes, $signature, $archive] = $set('1.4.0', $root . '/refuse-set-1.4.0');
        $refusing = $carry('refuse', [$old]);
        $refused = $w['cycle']->apply($request('refuse:apply'), $bytes, $signature, $archive, 'stable', $refusing);
        Kit::check($refused->state === UpdateCycleState::Blocked && $refused->reasonCode === AddonCarry::REASON, 'the update is refused: ' . $refused->state->value . ' ' . $refused->reasonCode);
        $named = $refusing->refusals();
        Kit::check(count($named) === 1 && $named[0]['package'] === 'larena/addon' && str_contains($named[0]['requirement'], 'larena >=1.3 <1.4')
            && str_contains($named[0]['requirement'], 'no compatible version'), 'the refusal names the addon and its unmet rule');
        Kit::check($w['pointer']->current() === $before && preg_grep('/\A(backup|maintenance|activate)/', array_slice($w['fake']->journal, $journal)) === []
            && !file_exists($w['site'] . '/releases/1.4.0'), 'nothing was copied, switched or unpacked');
        Kit::check(is_dir($w['site'] . '/current/vendor/larena/addon'), 'the addon keeps running on the current release');
        // A newer version the licence does not cover is not taken either.
        $newer = $addon('1.1.0', '>=1.4 <2.0');
        $refused = $w['cycle']->apply($request('refuse:licence'), $bytes, $signature, $archive, 'stable', $carry('refuse-licence', [$old, $newer], $licence(false)));
        Kit::check($refused->reasonCode === AddonCarry::REASON && $w['pointer']->current() === $before, 'a newer version outside the licence is not carried');

        // 3. An addon with a compatible newer version: that version is carried in the same cycle.
        $done = $w['cycle']->apply($request('upgrade:apply'), $bytes, $signature, $archive, 'stable', $carry('upgrade', [$old, $newer]));
        Kit::check($done->state === UpdateCycleState::Completed, 'the update completes with the newer addon: ' . $done->reasonCode);
        $current = (string) realpath($w['site'] . '/current');
        Kit::check($w['pointer']->currentVersion() === '1.4.0' && ($addonEntry($current)['version'] ?? null) === '1.1.0'
            && str_contains((string) file_get_contents($current . '/vendor/larena/addon/src/Addon.php'), "'1.1.0'")
            && (InstalledPackages::read($current, '1.4.0')->kept['larena/addon']['version'] ?? null) === '1.1.0'
            && InstalledPackages::read($current, '1.4.0')->keptListVersion === 8, 'the compatible version 1.1.0 is carried, record and list version included');
        Kit::check($scan($w['site'])['result'] === IntegrityScanner::UNCHANGED, 'and the checks accept it');

        // 4. A site without addons updates exactly as before: `releases/<version>`.
        $w = $world('plain');
        [$bytes, $signature, $archive] = $set('1.4.0', $root . '/plain-set-1.4.0');
        $done = $w['cycle']->apply($request('plain:apply'), $bytes, $signature, $archive, 'stable', $carry('plain', []));
        Kit::check($done->state === UpdateCycleState::Completed && $w['pointer']->current() === '1.4.0', 'no addon: the plain set release');
    } finally {
        Kit::remove($root);
    }
    echo "AddonCarryTest passed.\n";
})();
