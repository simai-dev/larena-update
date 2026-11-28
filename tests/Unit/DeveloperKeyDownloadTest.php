<?php

declare(strict_types=1);

require_once __DIR__ . '/../Support/UpdateClientFakes.php';

use Larena\Licensing\Site\DeveloperKeyAccess;
use Larena\Licensing\Site\DeveloperKeyStore;
use Larena\Licensing\Site\DevelopmentAccess;
use Larena\Licensing\Site\FileSnapshotStore;
use Larena\Licensing\Site\SiteLicensing;
use Larena\Licensing\Site\SnapshotStore;
use Larena\Licensing\Site\SnapshotVerifier;
use Larena\Licensing\Site\TrustedKeys;
use Larena\UpdateClient\Laravel\SiteUpdateClient;
use Larena\UpdateClient\Packages\PackageRelease;
use Larena\UpdateClient\Packages\PackageSource;
use Larena\UpdateClient\Packages\SiteDeveloperPackageKey;
use Larena\UpdateClient\Tests\Support\FakeArtisanRunner;
use Larena\UpdateClient\Tests\Support\FakeUpdateHttpClient;
use Larena\UpdateClient\Tests\Support\MemoryLogger;
use Larena\UpdateClient\Tests\Support\UpdateClientTestKit as Kit;

// A closed package download with the partner developer key (Specs §5.6, Larena Server contract S5 of 2026-11-28):
// the key goes as Bearer only for closed packages its signed access lists and the site's licence does not cover; open
// packages, unlisted packages and licensed packages keep the site key; an ended or revoked access refuses before any
// request, and the server's developer refusals have their own codes and words. Throwaway sodium keys; nothing real.
(static function (): void {
    $root = Kit::temp('developer-key');
    try {
        $pair = sodium_crypto_sign_keypair();
        $trusted = TrustedKeys::from([['larena-entitlement-test' => base64_encode(sodium_crypto_sign_publickey($pair))]]);
        $sign = static fn (string $bytes): string => json_encode(['key_id' => 'larena-entitlement-test',
            'signature' => base64_encode(sodium_crypto_sign_detached($bytes, sodium_crypto_sign_secretkey($pair)))], JSON_THROW_ON_ERROR);
        $answer = static function (array $fields = []) use ($sign): string {
            $bytes = json_encode(array_merge([
                'schema' => 'larena.developer-access', 'schema_version' => 1, 'developer_id' => 'dev_00000000000000ab', 'client' => 'client_partner',
                'product' => 'larena', 'packages' => ['larena/telephony'], 'state' => 'active',
                'issued_at' => '2026-11-25T10:00:00+00:00', 'valid_until' => '2026-12-25T10:00:00+00:00',
            ], $fields), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

            return json_encode(['access' => $bytes, 'signature' => $sign($bytes)], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        };
        $now = '2026-11-26T12:00:00+00:00';
        $clock = static function () use (&$now): DateTimeImmutable {
            return new DateTimeImmutable($now);
        };
        $developerKey = 'ldk_' . substr(strtr(base64_encode(random_bytes(48)), '+/', '-_'), 0, 48);
        $siteKey = 'site_key_for_tests_0001';
        $store = new DeveloperKeyStore($root . '/developer-key');
        $store->save($developerKey);
        $access = new DeveloperKeyAccess($trusted, 'larena', $store, $root . '/developer-access.json', $clock);
        $access->accept($answer());
        Kit::check($access->status()->active(), 'the developer access is active');

        // The site's licence: a snapshot with «updates until» for larena/backup only (a paid licence for it).
        $licensing = static function (string $snapshotPath, array $updatesUntil) use ($trusted, $sign, $clock): SiteLicensing {
            $site = new SiteLicensing(new SnapshotVerifier($trusted, 'larena'), new FileSnapshotStore($snapshotPath),
                new class implements DevelopmentAccess {
                    public function reason(string $siteHost): ?string
                    {
                        return null;
                    }
                }, 'partner.example.com', [], $clock);
            $bytes = json_encode(['schema' => 'larena.entitlement', 'schema_version' => 1, 'snapshot_key' => 'entitlement.e1', 'site' => 'site_00000000000000aa',
                'product' => 'larena', 'status' => 'active', 'capabilities' => ['update.install'], 'issued_at' => '2026-11-25T10:00:00+00:00',
                'valid_until' => '2026-12-25T10:00:00+00:00', 'updates_until' => $updatesUntil], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            $site->accept(json_encode(['entitlement' => $bytes, 'signature' => $sign($bytes)], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), SnapshotStore::REFRESH);

            return $site;
        };
        $site = $licensing($root . '/snapshot.json', ['larena/backup' => '2027-11-25T00:00:00+00:00']);

        $archive = 'archive-bytes-' . bin2hex(random_bytes(64));
        $release = static fn (string $package, string $distribution): PackageRelease => new PackageRelease(
            $package, '1.2.0', null, new DateTimeImmutable('2026-11-20T00:00:00+00:00'), $distribution,
            str_replace('/', '-', $package) . '-1.2.0.tar.gz', hash('sha256', $archive), strlen($archive), '>=1.0.0', [], false, 'release.test', '{}', '{}',
        );
        $source = 'https://updates.example.test/r/larena/stable';
        $url = static fn (string $package): string => $source . '/packages/download/' . $package . '/v1.2.0/' . str_replace('/', '-', $package) . '-1.2.0.tar.gz';
        $answers = [];
        $http = new FakeUpdateHttpClient(static function ($request) use (&$answers, $archive): array {
            return $answers[$request->url] ?? [200, $archive];
        });
        $bearer = static fn (): ?string => $http->requests === [] ? null : (end($http->requests)->headers['Authorization'] ?? null);
        $packages = new PackageSource($http, [$source], $root . '/downloads', siteKey: $siteKey, developerKey: new SiteDeveloperPackageKey($access, $site));
        // Each download afresh: a kept archive would be taken without a request.
        $get = static function (PackageRelease $release) use ($packages, $source): string {
            $packages->forget();

            return $packages->download($release, $source);
        };

        // A closed package the access lists and the licence does not cover: the developer key, never in the address.
        $path = $get($release('larena/telephony', 'closed'));
        Kit::check(hash_file('sha256', $path) === hash('sha256', $archive), 'the closed package came');
        Kit::check($bearer() === 'Bearer ' . $developerKey && !str_contains(end($http->requests)->url, $developerKey), 'a listed closed package goes with the developer key');
        // A closed package the site's licence covers: the site key, though the developer key would list it too.
        $get($release('larena/backup', 'closed'));
        Kit::check($bearer() === 'Bearer ' . $siteKey, 'a licensed closed package goes with the site key');
        // A closed package the access does not list, and an open package: the site key.
        $get($release('partner/crm', 'closed'));
        Kit::check($bearer() === 'Bearer ' . $siteKey, 'an unlisted closed package goes with the site key');
        $get($release('larena/storage', 'open'));
        Kit::check($bearer() === 'Bearer ' . $siteKey, 'an open package goes with the site key');
        Kit::check(count(array_filter($http->requests, static fn ($r): bool => ($r->headers['Authorization'] ?? null) === 'Bearer ' . $developerKey)) === 1,
            'the developer key went exactly once, for the listed package');
        // `*` lists every closed package.
        $access->accept($answer(['packages' => ['*'], 'issued_at' => '2026-11-26T10:00:00+00:00']));
        $get($release('partner/crm', 'closed'));
        Kit::check($bearer() === 'Bearer ' . $developerKey, '`*` sends the developer key for any closed package');
        $get($release('larena/backup', 'closed'));
        Kit::check($bearer() === 'Bearer ' . $siteKey, 'a licensed package keeps the site key under `*` too');

        // The server's developer refusals have their own codes.
        foreach ([
            [403, 'developer_key_expired', 'update_developer_access_expired'],
            [403, 'developer_key_revoked', 'update_developer_access_revoked'],
            [404, 'developer_key_unknown', 'update_developer_access_missing'],
            [401, 'developer_key_required', 'update_developer_access_missing'],
            [403, 'package_not_in_developer_key', 'update_developer_package_missing'],
        ] as [$status, $code, $reason]) {
            $answers[$url('larena/telephony')] = [$status, '{"error":"' . $code . '"}'];
            $got = Kit::reason(fn () => $get($release('larena/telephony', 'closed')));
            Kit::check($got === $reason && !str_contains($got, $developerKey), 'the server refusal ' . $code . ' is ' . $reason . ', got ' . $got);
        }
        unset($answers[$url('larena/telephony')]);

        // An ended or revoked access refuses a package that needs it before any request; a licensed one still goes.
        $now = '2026-12-26T12:00:00+00:00';
        $asked = count($http->requests);
        Kit::check(Kit::reason(fn () => $get($release('larena/telephony', 'closed'))) === 'update_developer_access_expired'
            && count($http->requests) === $asked, 'an expired access refuses before asking');
        $get($release('larena/backup', 'closed'));
        Kit::check($bearer() === 'Bearer ' . $siteKey, 'a licensed package still goes with the site key');
        $now = '2026-11-27T12:00:00+00:00';
        $access->accept($answer(['state' => 'revoked', 'issued_at' => '2026-11-27T10:00:00+00:00']));
        $asked = count($http->requests);
        Kit::check(Kit::reason(fn () => $get($release('larena/telephony', 'closed'))) === 'update_developer_access_revoked'
            && count($http->requests) === $asked, 'a revoked access refuses before asking');
        $access->refused('developer_key_unknown');
        Kit::check(Kit::reason(fn () => $get($release('larena/telephony', 'closed'))) === 'update_developer_access_missing', 'an unknown key: access missing');
        $get($release('larena/storage', 'open'));
        Kit::check($bearer() === 'Bearer ' . $siteKey, 'an open package is never refused for the developer key');
        // Without a developer key nothing changes: the site key goes and the server decides.
        $access->forget();
        $get($release('larena/telephony', 'closed'));
        Kit::check($bearer() === 'Bearer ' . $siteKey, 'without a developer key the site key goes as before');

        // The Laravel composition hands the developer key to the package source; without licensing there is none.
        $config = ['trusted_keys' => [], 'sources' => [$source], 'site_key' => $siteKey];
        $plain = new SiteUpdateClient($config, $root . '/releases/1.0.0', 'https://partner.example.com', static fn (): PDO => new PDO('sqlite::memory:'),
            new MemoryLogger(), $http, new FakeArtisanRunner(static fn (): string => ''));
        Kit::check($plain->packageDeveloperKey() === null, 'no larena/licensing developer key: none');
        $withKey = new SiteUpdateClient($config, $root . '/releases/1.0.0', 'https://partner.example.com', static fn (): PDO => new PDO('sqlite::memory:'),
            new MemoryLogger(), $http, new FakeArtisanRunner(static fn (): string => ''), null, static fn (): SiteLicensing => $site, static fn (): DeveloperKeyAccess => $access);
        Kit::check($withKey->packageDeveloperKey() instanceof SiteDeveloperPackageKey, 'the site client composes the developer key');

        // Words for every new reason in ru and en.
        foreach (['ru', 'en'] as $lang) {
            $words = require dirname(__DIR__, 2) . '/resources/lang/' . $lang . '/integrity.php';
            foreach (['update_developer_access_missing', 'update_developer_access_expired', 'update_developer_access_revoked', 'update_developer_package_missing'] as $code) {
                Kit::check(is_string($words['reasons'][$code] ?? null), $lang . ' words for ' . $code);
            }
        }
    } finally {
        Kit::remove($root);
    }
    echo "DeveloperKeyDownloadTest passed.\n";
})();
