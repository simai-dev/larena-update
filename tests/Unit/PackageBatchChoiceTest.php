<?php

declare(strict_types=1);

require_once __DIR__ . '/../Support/UpdateClientFakes.php';

use Larena\UpdateClient\Packages\InstalledPackages;
use Larena\UpdateClient\Packages\PackageBatchPlanner;
use Larena\UpdateClient\Packages\PackageList;
use Larena\UpdateClient\Packages\PackageRelease;
use Larena\UpdateClient\Packages\PackageUpdateLicence;
use Larena\UpdateClient\Tests\Support\UpdateClientTestKit as Kit;

// The batch planner's choice (matrix row 19): the highest release the licence covers AND that fits the site; newer
// releases that do not fit are reported as skipped, the batch is refused only when no covered release fits. A package
// built with the product release (dev-main, path dist, no source) counts at the product version.
(static function (): void {
    $release = static fn (string $package, string $version, string $released = '2026-11-20', string $larena = '>=1.7 <2.0', array $packages = []): PackageRelease
        => new PackageRelease($package, $version, null, new DateTimeImmutable($released . 'T10:00:00+00:00'), 'closed',
            str_replace('/', '-', $package) . '-' . $version . '.tar.gz', str_repeat('a', 64), 10, $larena, $packages, false, 'release.main', '{}', '{}');
    $list = static fn (PackageRelease ...$releases): PackageList => new PackageList('larena', 'stable', 7, new DateTimeImmutable('2026-11-25T00:00:00+00:00'),
        new DateTimeImmutable('2026-12-25T00:00:00+00:00'), 'list.main', str_repeat('b', 64), $releases);
    $site = sys_get_temp_dir() . '/larena-batch-choice-' . bin2hex(random_bytes(4));
    mkdir($site . '/vendor', 0755, true);
    $builtIn = ['name' => 'larena/storage', 'version' => 'dev-main', 'source' => null, 'dist' => ['type' => 'path', 'url' => '../packages/storage', 'reference' => str_repeat('c', 40)]];
    $installed = new InstalledPackages('1.7.5', ['larena/core' => '1.7.5', 'larena/storage' => 'dev-main'], ['larena/storage' => $builtIn], [], [], 0, null, false, [], $site);
    $licence = new class () implements PackageUpdateLicence {
        /** @var array<string,string> package => updates until (Y-m-d) */
        public array $until = [];

        public function refusal(string $package, DateTimeImmutable $releasedAt): ?string
        {
            $until = $this->until[$package] ?? null;

            return $until !== null && $releasedAt->format('Y-m-d') > $until ? 'updates_period_ended' : null;
        }
    };
    $planner = new PackageBatchPlanner($licence);

    try {
        // 0.1.0 and 0.1.1 fit, 0.1.2 needs a storage that does not exist: 0.1.1 is chosen, 0.1.2 is one skipped line.
        $chat = $list(
            $release('larena/chat', '0.1.0', '2026-10-01', packages: ['larena/storage' => '^1.7']),
            $release('larena/chat', '0.1.2', '2026-11-20', packages: ['larena/storage' => '>=99.0.0 <100.0.0']),
            $release('larena/chat', '0.1.1', '2026-11-01', packages: ['larena/storage' => '^1.7']),
        );
        $plan = $planner->plan($chat, $installed, ['larena/chat']);
        Kit::check(!$plan->refused() && $plan->selection() === ['larena/chat' => '0.1.1'], 'the newest compatible release is chosen: ' . json_encode($plan->refusals));
        Kit::check($plan->skipped === [['package' => 'larena/chat', 'version' => '0.1.2', 'reason' => 'update_batch_newer_incompatible',
            'requirement' => 'larena/storage >=99.0.0 <100.0.0 (would be 1.7.5)']] && $plan->held === [], 'one skipped line for 0.1.2: ' . json_encode($plan->skipped));
        Kit::check(!str_contains((string) json_encode($plan->skipped), 'dev-main'), 'the built-in storage is named at the product version, never dev-main');

        // Only incompatible releases: refused as before, with the rule of the newest one, and no skipped line.
        $future = $list(
            $release('larena/chat', '0.1.2', packages: ['larena/storage' => '>=99.0.0 <100.0.0']),
            $release('larena/chat', '0.1.1', larena: '>=2.0'),
        );
        $plan = $planner->plan($future, $installed, ['larena/chat']);
        Kit::check($plan->refused() && $plan->refusals === [['reason' => 'update_batch_incompatible', 'package' => 'larena/chat', 'requirement' => 'larena/storage >=99.0.0 <100.0.0 (would be 1.7.5)']]
            && $plan->skipped === [], 'no compatible release: update_batch_incompatible as today: ' . json_encode($plan->refusals));

        // The licence covers only up to 2026-10-15: 0.1.1 is not covered (held), 0.1.0 fits and is chosen.
        $licence->until = ['larena/chat' => '2026-10-15'];
        $plan = $planner->plan($chat, $installed, ['larena/chat']);
        Kit::check(!$plan->refused() && $plan->selection() === ['larena/chat' => '0.1.0'] && $plan->skipped === []
            && count($plan->held) === 1 && $plan->held[0]['version'] === '0.1.2' && $plan->held[0]['reason'] === 'update_batch_licence_ended',
            'a release the licence does not cover is never chosen; the next covered compatible one is: ' . json_encode([$plan->selection(), $plan->held, $plan->skipped]));
        // The licence covers only up to 2026-11-10: 0.1.2 held (licence), 0.1.1 chosen, no skipped line.
        $licence->until = ['larena/chat' => '2026-11-10'];
        $plan = $planner->plan($chat, $installed, ['larena/chat']);
        Kit::check($plan->selection() === ['larena/chat' => '0.1.1'] && $plan->skipped === [] && $plan->held[0]['version'] === '0.1.2', 'the licence hold is reported once, as before');
        // Covered only before every compatible release: nothing to choose, the newest is held, nothing refused.
        $licence->until = ['larena/chat' => '2026-01-01'];
        $plan = $planner->plan($chat, $installed, ['larena/chat']);
        Kit::check(!$plan->refused() && $plan->empty() && count($plan->held) === 1, 'no covered release: held, no refusal (licence rules)');
        // Covered up to 2026-11-10 with only the incompatible 0.1.1 and older: refused as before.
        $licence->until = ['larena/chat' => '2026-11-10'];
        $plan = $planner->plan($list($release('larena/chat', '0.1.2', '2026-11-20'), $release('larena/chat', '0.1.1', '2026-11-01', larena: '>=2.0')), $installed, ['larena/chat']);
        Kit::check($plan->refused() && $plan->refusals[0]['requirement'] === 'larena >=2.0 (the site runs 1.7.5)' && $plan->held[0]['version'] === '0.1.2' && $plan->skipped === [], 'the newest covered but incompatible release is refused');
        $licence->until = [];

        // A requirement on a built-in package is checked at the product version.
        $built = $planner->plan($list($release('larena/chat', '0.2.0', packages: ['larena/storage' => '>=1.7.5 <1.8'])), $installed, ['larena/chat']);
        Kit::check(!$built->refused() && $built->selection() === ['larena/chat' => '0.2.0'], 'the built-in storage counts at the product version 1.7.5');
        $branch = new InstalledPackages('1.7.5', ['larena/storage' => 'dev-main'], ['larena/storage' => ['source' => ['type' => 'git'], 'dist' => null] + $builtIn], [], [], 0, null, false, [], $site);
        $refused = $planner->plan($list($release('larena/chat', '0.2.0', packages: ['larena/storage' => '^1.7'])), $branch, ['larena/chat']);
        Kit::check($refused->refused() && $refused->refusals[0]['requirement'] === 'larena/storage ^1.7 (would be dev-main)', 'a dev-main branch is not the product version');

        // Within one batch: the dependency's own choice moves down, so the dependent moves down too (deterministic).
        $kept = new InstalledPackages('1.7.5', ['larena/core' => '1.7.5', 'larena/crm' => '1.0.0', 'larena/shop' => '1.0.0'], [], [], [], 0, null, false, [], $site);
        $pair = $list(
            $release('larena/shop', '1.2.0', larena: '>=2.0'),
            $release('larena/shop', '1.1.0'),
            $release('larena/crm', '1.2.0', packages: ['larena/shop' => '>=1.2']),
            $release('larena/crm', '1.1.0', packages: ['larena/shop' => '>=1.1']),
        );
        $plan = $planner->plan($pair, $kept);
        Kit::check(!$plan->refused() && $plan->selection() === ['larena/crm' => '1.1.0', 'larena/shop' => '1.1.0']
            && array_column($plan->skipped, 'version', 'package') === ['larena/crm' => '1.2.0', 'larena/shop' => '1.2.0']
            && $planner->plan($pair, $kept)->skipped === $plan->skipped, 'the batch settles on versions that fit each other: ' . json_encode([$plan->selection(), $plan->skipped]));

        // Words for the skipped line in both languages.
        foreach (['ru', 'en'] as $locale) {
            $words = require dirname(__DIR__, 2) . '/resources/lang/' . $locale . '/integrity.php';
            Kit::check(is_string($words['reasons']['update_batch_newer_incompatible'] ?? null) && str_contains((string) ($words['newer_incompatible'] ?? ''), ':version')
                && str_contains((string) $words['newer_incompatible'], ':requirement'), $locale . ' words for update_batch_newer_incompatible');
        }
    } finally {
        @rmdir($site . '/vendor');
        @rmdir($site);
    }
})();
