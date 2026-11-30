<?php

declare(strict_types=1);

require_once __DIR__ . '/../Support/UpdateClientFakes.php';

use Larena\Licensing\Site\DevelopmentAccess;
use Larena\Licensing\Site\KeptSnapshot;
use Larena\Licensing\Site\SiteLicensing;
use Larena\Licensing\Site\SnapshotStore;
use Larena\Licensing\Site\SnapshotVerifier;
use Larena\Licensing\Site\TrustedKeys;
use Larena\UpdateClient\Laravel\Console\UpdatePackagesCommand;
use Larena\UpdateClient\Packages\AddonOffer;
use Larena\UpdateClient\Packages\InstalledPackages;
use Larena\UpdateClient\Packages\PackageArchiveCheck;
use Larena\UpdateClient\Packages\PackageBatchPlanner;
use Larena\UpdateClient\Packages\PackageList;
use Larena\UpdateClient\Packages\PackageRelease;
use Larena\UpdateClient\Packages\PackageSource;
use Larena\UpdateClient\Packages\SiteLicensingUpdateLicence;
use Larena\UpdateClient\Packages\VersionConstraint;
use Larena\UpdateClient\Release\ReleaseArchiveExtractor;
use Larena\UpdateClient\Tests\Support\FakeUpdateHttpClient;
use Larena\UpdateClient\Tests\Support\UpdateClientTestKit as Kit;

// Matrix 17 on the site (audit 1.7.11): a closed package is offered only with its own «updates until» row in the signed
// snapshot (`*` is the product's releases), a running trial's included; without it the package is an addon to try or
// buy, and the server's `package_not_licensed` is said as «Нет права на дополнение «…»». And the compatibility check
// (msg-8fb6ef63): a requirement an installed package replaces or provides (laravel/framework → illuminate/*) is met.
(static function (): void {
    $release = static fn (string $package, string $version, string $distribution = 'closed', array $packages = [], string $archive = ''): PackageRelease
        => new PackageRelease($package, $version, null, new DateTimeImmutable('2026-11-20T10:00:00+00:00'), $distribution,
            str_replace('/', '-', $package) . '-' . $version . '.tar.gz', $archive === '' ? str_repeat('a', 64) : hash('sha256', $archive),
            $archive === '' ? 10 : strlen($archive), '>=1.7 <2.0', $packages, false, 'release.main', '{}', '{}');
    $list = static fn (PackageRelease ...$releases): PackageList => new PackageList('larena', 'stable', 7, new DateTimeImmutable('2026-11-25T00:00:00+00:00'),
        new DateTimeImmutable('2026-12-25T00:00:00+00:00'), 'list.main', str_repeat('b', 64), $releases);
    $root = Kit::temp('addon-right');
    mkdir($root . '/release/vendor', 0755, true);

    // The licence: a real larena/licensing answer over a throwaway snapshot — a main licence (`*`), the backup-remote
    // addon on a running 14-day trial (its own row, as the registration server writes it), no chat right.
    $pair = sodium_crypto_sign_keypair();
    $entitlement = (string) json_encode([
        'schema' => 'larena.entitlement', 'schema_version' => 1, 'snapshot_key' => 'snap.test', 'site' => 'site.test', 'product' => 'larena',
        'status' => 'active', 'capabilities' => ['larena.capability.backup.remote'],
        'trials' => ['larena.capability.backup.remote' => (new DateTimeImmutable('+13 days'))->format(DATE_ATOM)],
        'issued_at' => (new DateTimeImmutable('-1 day'))->format(DATE_ATOM), 'valid_until' => (new DateTimeImmutable('+300 days'))->format(DATE_ATOM),
        'updates_until' => ['*' => '2027-06-01T00:00:00+00:00', 'larena/backup-remote' => '2027-06-01T00:00:00+00:00'],
    ], JSON_UNESCAPED_SLASHES);
    $envelope = ['entitlement' => $entitlement, 'signature' => (string) json_encode(['key_id' => 'licence.test',
        'signature' => base64_encode(sodium_crypto_sign_detached($entitlement, sodium_crypto_sign_secretkey($pair)))])];
    $store = new class ($envelope) implements SnapshotStore {
        public function __construct(private array $envelope)
        {
        }

        public function load(): ?KeptSnapshot
        {
            return new KeptSnapshot($this->envelope, SnapshotStore::REFRESH, new DateTimeImmutable('-1 day'), new DateTimeImmutable('-1 day'));
        }

        public function keep(array $envelope, string $origin, DateTimeImmutable $now): void
        {
        }

        public function seen(DateTimeImmutable $now): void
        {
        }
    };
    $production = new class () implements DevelopmentAccess {
        public function reason(string $siteHost): ?string
        {
            return null;
        }
    };
    $licence = new SiteLicensingUpdateLicence(new SiteLicensing(
        new SnapshotVerifier(TrustedKeys::from([['licence.test' => base64_encode(sodium_crypto_sign_publickey($pair))]]), 'larena'),
        $store, $production, 'shop.example.com',
    ));
    $planner = new PackageBatchPlanner($licence);
    $released = new DateTimeImmutable('2026-11-20T10:00:00+00:00');

    $laravel = ['name' => 'laravel/framework', 'version' => 'v13.43.0', 'replace' => ['illuminate/database' => 'self.version', 'illuminate/support' => 'self.version'],
        'provide' => ['psr/log-implementation' => '1.0 || 2.0 || 3.0']];
    $installed = new InstalledPackages('1.7.11', ['larena/core' => '1.7.11', 'larena/storage' => '1.7.11', 'laravel/framework' => 'v13.43.0'],
        ['laravel/framework' => $laravel], [], [], 0, null, false, [], $root . '/release');

    try {
        // 1. The right is the package's own row: `*` never covers a closed package; the trial's own row does.
        Kit::check($licence->refusal('larena/chat', $released) === 'package_not_licensed', 'no own row: package_not_licensed, whatever `*` says');
        Kit::check($licence->refusal('larena/backup-remote', $released) === null, 'a running trial with its own row covers its package');

        $catalogue = $list(
            $release('larena/chat', '0.1.1', archive: str_repeat('x', 200)),
            $release('larena/backup-remote', '0.1.1'),
            $release('larena/storage', '1.8.0', 'open'),
        );
        $plan = $planner->plan($catalogue, $installed);
        Kit::check($plan->empty() && !$plan->refused(), 'nothing is installed by the plain list: ' . json_encode($plan->refusals));
        Kit::check($plan->available === [['package' => 'larena/backup-remote', 'version' => '0.1.1', 'how' => '--only=larena/backup-remote']],
            'the trial addon is offered: ' . json_encode($plan->available));
        Kit::check(array_column($plan->held, 'reason', 'package') === ['larena/chat' => AddonOffer::REASON],
            'chat is an addon to try or buy, not an install, and the open storage is never held: ' . json_encode($plan->held));

        // Asked by name: chat is still not offered; the trial addon is.
        $chat = $planner->plan($catalogue, $installed, ['larena/chat']);
        Kit::check($chat->selection() === [] && !$chat->refused() && array_column($chat->held, 'reason') === [AddonOffer::REASON], 'chat by name: held as an addon without a right');
        $trial = $planner->plan($catalogue, $installed, ['larena/backup-remote']);
        Kit::check($trial->selection() === ['larena/backup-remote' => '0.1.1'] && !$trial->refused(), 'the trial addon by name goes: ' . json_encode($trial->refusals));
        // The cycle's own check refuses a chat release too, before anything is copied.
        $refusals = $planner->check([$release('larena/chat', '0.1.1')], $installed);
        Kit::check(array_column($refusals, 'reason') === ['update_batch_licence_ended'] && str_starts_with($refusals[0]['requirement'], 'package_not_licensed'), 'verify refuses chat as well');
        // An open package is unaffected: never asked of the licence, still updated with the product.
        $open = $planner->plan($catalogue, $installed, ['larena/storage']);
        Kit::check(array_column($open->refusals, 'reason') === ['update_batch_open_package'] && $open->held === [], 'an open package keeps its own answer');

        // 2. The words: «Нет права на дополнение «Чат»» with «Попробовать 14 дней» and «Купить», in ru and en.
        $loader = new Illuminate\Translation\FileLoader(new Illuminate\Filesystem\Filesystem(), dirname(__DIR__, 2) . '/resources/lang');
        $loader->addNamespace('larena-update-client', dirname(__DIR__, 2) . '/resources/lang');
        $loader->addNamespace('larena-licensing', dirname(__DIR__, 2) . '/vendor/larena/licensing/resources/lang');
        $translator = new Illuminate\Translation\Translator($loader, 'ru');
        $offer = AddonOffer::of('larena/chat');
        Kit::check($offer !== null && $offer->capability === 'larena.capability.chat.base' && $offer->trialDays === 14, 'the catalog names the chat addon and its 14-day trial');
        $held = $plan->held[0];
        $ru = UpdatePackagesCommand::heldText($held, $translator);
        Kit::check($ru === 'larena/chat: Нет права на дополнение «Чат». Попробовать 14 дней: php artisan larena:licensing:trial larena.capability.chat.base. Купить: /admin/addons.', 'ru: ' . $ru);
        Kit::check(!str_contains(mb_strtolower($ru), 'лиценз'), 'never «нет лицензии»');
        $screen = $offer->toArray($translator);
        Kit::check($screen['text'] === 'Нет права на дополнение «Чат»' && $screen['trial'] !== null && $screen['trial']['route'] === 'larena.admin.addons.trial'
            && $screen['trial']['capability'] === 'larena.capability.chat.base' && $screen['trial']['label'] === 'Попробовать 14 дней'
            && $screen['buy'] === ['label' => 'Купить', 'path' => '/admin/addons'], 'the screen gets the admin trial route and «Дополнения»: ' . json_encode($screen, JSON_UNESCAPED_UNICODE));
        $translator->setLocale('en');
        $en = UpdatePackagesCommand::heldText($held, $translator);
        Kit::check($en === 'larena/chat: No right to the addon «Chat». Try 14 days: php artisan larena:licensing:trial larena.capability.chat.base. Buy: /admin/addons.', 'en: ' . $en);
        $translator->setLocale('ru');
        $plural = new AddonOffer('larena/x', 'larena.capability.x', 'missing.key', 1);
        Kit::check($plural->trialLabel($translator) === 'Попробовать 1 день' && $plural->title($translator) === 'larena/x', 'ru plural and a title fallback');
        $noTrial = new AddonOffer('larena/x', 'larena.capability.x', 'missing.key', null);
        Kit::check($noTrial->toArray($translator)['trial'] === null && !str_contains($noTrial->text($translator), 'Попробовать'), 'without trial_eligible only «Купить»');

        // The server's own refusal of the archive: `package_not_licensed` is the addon, not «нет лицензии».
        $source = 'https://update.example.test';
        $http = FakeUpdateHttpClient::serving([
            $source . '/packages/download/larena/chat/v0.1.1/larena-chat-0.1.1.tar.gz' => [403, '{"error":"license_required","reason":"package_not_licensed"}'],
            $source . '/packages/download/larena/backup-remote/v0.1.1/larena-backup-remote-0.1.1.tar.gz' => [403, '{"error":"license_required"}'],
        ]);
        $packages = new PackageSource($http, [$source], $root . '/downloads', siteKey: 'site_key_for_tests_0001');
        Kit::check(Kit::reason(fn () => $packages->download($release('larena/chat', '0.1.1', archive: str_repeat('x', 200)), $source)) === 'update_addon_not_licensed', 'package_not_licensed is the addon reason');
        Kit::check(Kit::reason(fn () => $packages->download($release('larena/backup-remote', '0.1.1', archive: str_repeat('x', 200)), $source)) === 'update_license_required', 'a plain licence refusal keeps its reason');

        // 3. Replaced and provided requirements, matched as Composer does.
        Kit::check($installed->provider('illuminate/database', '^13.0') === 'laravel/framework', 'laravel/framework replaces illuminate/database at its own version');
        Kit::check($installed->provider('illuminate/database', '^12.0') === null, 'a replacement in another version does not meet the rule');
        Kit::check($installed->provider('psr/log-implementation', '^3.0') === 'laravel/framework' && $installed->provider('psr/log-implementation', '^4.0') === null, 'provide with listed versions');
        Kit::check($installed->provider('league/flysystem-sftp-v3', '^3.0') === null, 'a package nobody provides is not installed');
        Kit::check(VersionConstraint::intersects('>1.0 <2.0', '^1.5') && !VersionConstraint::intersects('>=2.0', '<2.0') && VersionConstraint::intersects('*', '^3.0'), 'range overlap');
        Kit::check(VersionConstraint::fromComposer('^13.0|^14.0@dev') === '^13.0 || ^14.0' && VersionConstraint::satisfies('13.5.0', VersionConstraint::fromComposer('^12.0|^13.0')), 'Composer syntax');

        $composer = static fn (array $require): string => (string) json_encode(['name' => 'larena/backup-remote', 'require' => $require,
            'autoload' => ['psr-4' => ['Larena\\BackupRemote\\' => 'src/']]], JSON_UNESCAPED_SLASHES);
        $tar = static function (string $composerJson) use ($root): string {
            $entry = static function (string $name, string $type, string $data): string {
                $header = str_pad($name, 100, "\0") . sprintf('%07o', 0644) . "\0" . sprintf('%07o', 0) . "\0" . sprintf('%07o', 0) . "\0"
                    . sprintf('%011o', strlen($data)) . "\0" . sprintf('%011o', 1763337600) . "\0" . '        ' . $type . str_repeat("\0", 100) . "ustar\0" . '00';
                $header = str_pad($header, 512, "\0");
                $header = substr_replace($header, sprintf('%06o', array_sum(array_map('ord', str_split($header)))) . "\0 ", 148, 8);

                return $header . ($data === '' ? '' : str_pad($data, (int) (ceil(strlen($data) / 512) * 512), "\0"));
            };
            $bytes = (string) gzencode($entry('src/', '5', '') . $entry('composer.json', '0', $composerJson) . $entry('src/Remote.php', '0', "<?php\n") . str_repeat("\0", 1024));
            $path = $root . '/archive-' . hash('crc32b', $composerJson) . '.tar.gz';
            file_put_contents($path, $bytes);

            return $path;
        };
        $extractor = new ReleaseArchiveExtractor();
        $replaced = $tar($composer(['php' => '^8.3', 'ext-sodium' => '*', 'illuminate/database' => '^13.0', 'illuminate/support' => '^13.0']));
        $met = PackageArchiveCheck::check($extractor, $release('larena/backup-remote', '0.1.1', archive: (string) file_get_contents($replaced)), $replaced, $installed, ['larena/backup-remote']);
        Kit::check($met === [], 'a requirement laravel/framework replaces passes: ' . json_encode($met));
        $missing = $tar($composer(['illuminate/database' => '^13.0', 'league/flysystem-sftp-v3' => '^3.0', 'illuminate/support' => '^12.0']));
        $blocked = PackageArchiveCheck::check($extractor, $release('larena/backup-remote', '0.1.1', archive: (string) file_get_contents($missing)), $missing, $installed, ['larena/backup-remote']);
        Kit::check(array_column($blocked, 'requirement') === ['requires league/flysystem-sftp-v3 ^3.0 (not installed)', 'requires illuminate/support ^12.0 (not installed, the installed replacement is another version)'],
            'a truly missing package still blocks, and so does a replacement in another version: ' . json_encode($blocked));
        // The same rule for the signed `requires.packages`.
        $rules = $planner->check([$release('larena/backup-remote', '0.1.1', packages: ['illuminate/database' => '^13.0'])], $installed);
        Kit::check($rules === [], 'requires.packages met through replace: ' . json_encode($rules));

        // 4. The list runs that check too: the command's archive step blocks the package with the reason (see archives()).
        $command = new ReflectionMethod(UpdatePackagesCommand::class, 'archives');
        $serving = FakeUpdateHttpClient::serving([
            $source . '/packages/download/larena/backup-remote/v0.1.1/larena-backup-remote-0.1.1.tar.gz' => [200, (string) file_get_contents($missing)],
            $source . '/packages/download/larena/chat/v0.1.1/larena-chat-0.1.1.tar.gz' => [403, '{"error":"license_required","reason":"package_not_licensed"}'],
        ]);
        $listing = (new ReflectionClass(UpdatePackagesCommand::class))->newInstanceWithoutConstructor();
        $batch = new Larena\UpdateClient\Packages\PackageBatchPlan($catalogue, [
            $release('larena/backup-remote', '0.1.1', archive: (string) file_get_contents($missing)),
            $release('larena/chat', '0.1.1', archive: str_repeat('x', 200)),
        ], [], []);
        [$archives, $shown] = $command->invoke($listing, $batch, $installed, new PackageSource($serving, [$source], $root . '/downloads-list', siteKey: 'site_key_for_tests_0001'), $source);
        Kit::check(array_keys($archives) === ['larena/backup-remote'] && array_column($shown, 'reason') === ['update_batch_incompatible', 'update_batch_incompatible', 'update_addon_not_licensed'],
            'the list shows the blocks verify would raise: ' . json_encode($shown, JSON_UNESCAPED_UNICODE));
        $addon = $shown[2];
        Kit::check($addon['package'] === 'larena/chat' && $addon['addon']['capability'] === 'larena.capability.chat.base' && str_contains($addon['text'], '/admin/addons'),
            'the refused archive names the addon with try and buy: ' . json_encode($addon, JSON_UNESCAPED_UNICODE));
    } finally {
        Kit::remove($root);
    }

    echo "AddonRightAndReplacedPackagesTest passed.\n";
})();
