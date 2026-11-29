<?php

declare(strict_types=1);

require_once __DIR__ . '/../Support/UpdateClientFakes.php';

use Larena\UpdateClient\Data\UpdateCycleRequest;
use Larena\UpdateClient\Enums\UpdateCycleState;
use Larena\UpdateClient\Laravel\ArtisanCommandFailed;
use Larena\UpdateClient\Laravel\ArtisanSolutionContent;
use Larena\UpdateClient\Laravel\LarenaBackupSiteCopy;
use Larena\UpdateClient\Laravel\ReleaseInstall;
use Larena\UpdateClient\Laravel\SiteUpdateClient;
use Larena\UpdateClient\Packages\InstalledPackages;
use Larena\UpdateClient\Packages\PackageBatch;
use Larena\UpdateClient\Packages\PackageBatchCandidate;
use Larena\UpdateClient\Packages\PackageBatchPlanner;
use Larena\UpdateClient\Packages\PackageList;
use Larena\UpdateClient\Packages\PackageListVerifier;
use Larena\UpdateClient\Packages\PackageUpdateLicence;
use Larena\UpdateClient\Release\RecordingUpdateSite;
use Larena\UpdateClient\Release\ReleaseArchiveExtractor;
use Larena\UpdateClient\Release\ReleasePointer;
use Larena\UpdateClient\Release\ReleaseSharedLinks;
use Larena\UpdateClient\Release\ReleaseSignatureVerifier;
use Larena\UpdateClient\Release\ReleaseUpdateCycle;
use Larena\UpdateClient\Runtime\PdoUpdateExecutionStore;
use Larena\UpdateClient\Runtime\RecordingUpdateLifecycleAudit;
use Larena\UpdateClient\Solutions\InstalledSolutions;
use Larena\UpdateClient\Solutions\SolutionCandidate;
use Larena\UpdateClient\Solutions\SolutionCheck;
use Larena\UpdateClient\Solutions\SolutionContent;
use Larena\UpdateClient\Solutions\SolutionFolder;
use Larena\UpdateClient\Solutions\SolutionPlan;
use Larena\UpdateClient\Solutions\SolutionRights;
use Larena\UpdateClient\Solutions\SolutionSiteContent;
use Larena\UpdateClient\Solutions\SolutionVerifier;
use Larena\UpdateClient\Tests\Support\FakeArtisanRunner;
use Larena\UpdateClient\Tests\Support\FakeUpdateHttpClient;
use Larena\UpdateClient\Tests\Support\MemoryLogger;
use Larena\UpdateClient\Tests\Support\UpdateClientTestKit as Kit;

// A solution installed and taken back (§14 stage 4, S3–S4, matrix 34 and 36): one recorded cycle — the site copy, the
// packages as one batch (a new release folder), the storage SitePack (dry run, then import) and the declared settings
// from the new release, the health check — and on a failure the automatic rollback naming the step; the rollback of
// an installed solution puts code, database and files back from the copy. The outside world is a recording fake;
// keys are throwaway pairs made here.
(static function (): void {
    /** A gzip tar of the given files. @param array<string,string> $files */
    $tar = static function (array $files): string {
        $entry = static function (string $name, string $type, string $data): string {
            $header = str_pad($name, 100, "\0") . sprintf('%07o', 0644) . "\0" . sprintf('%07o', 0) . "\0" . sprintf('%07o', 0) . "\0"
                . sprintf('%011o', strlen($data)) . "\0" . sprintf('%011o', 1763337600) . "\0" . '        ' . $type . str_repeat("\0", 100) . "ustar\0" . '00';
            $header = str_pad($header, 512, "\0");
            $header = substr_replace($header, sprintf('%06o', array_sum(array_map('ord', str_split($header)))) . "\0 ", 148, 8);

            return $header . ($data === '' ? '' : str_pad($data, (int) (ceil(strlen($data) / 512) * 512), "\0"));
        };
        $out = '';
        $dirs = [];
        foreach ($files as $path => $data) {
            $parts = explode('/', $path);
            array_pop($parts);
            $prefix = '';
            foreach ($parts as $part) {
                $prefix .= $part . '/';
                if (!isset($dirs[$prefix])) {
                    $dirs[$prefix] = true;
                    $out .= $entry($prefix, '5', '');
                }
            }
            $out .= $entry($path, '0', $data);
        }

        return (string) gzencode($out . str_repeat("\0", 1024));
    };
    $pair = sodium_crypto_sign_keypair();
    $secret = sodium_crypto_sign_secretkey($pair);
    $public = base64_encode(sodium_crypto_sign_publickey($pair));
    $verifier = new ReleaseSignatureVerifier(['release.test' => $public]);
    $sign = static fn (string $bytes): string => (string) json_encode(['key_id' => 'release.test', 'signature' => base64_encode(sodium_crypto_sign_detached($bytes, $secret))]);
    $root = Kit::temp('solution-install');
    $clock = static fn (): DateTimeImmutable => new DateTimeImmutable('2026-11-28T12:00:00+00:00');
    $composer = static fn (string $package, string $namespace): string => (string) json_encode(['name' => $package, 'autoload' => ['psr-4' => [$namespace . '\\' => 'src/']]], JSON_UNESCAPED_SLASHES);
    $entry = static fn (string $package, string $version, string $namespace): array => ['name' => $package, 'version' => $version, 'autoload' => ['psr-4' => [$namespace . '\\' => 'src/']]];

    // The set release 1.3.0: core and storage 1.2.0.
    $setFiles = [
        'artisan' => "<?php // 1.3.0\n",
        'public/index.php' => "<?php echo 'site';\n",
        'vendor/composer/installed.json' => (string) json_encode(['packages' => [
            $entry('larena/core', '1.3.0', 'Larena\\Core'), $entry('larena/storage', '1.2.0', 'Larena\\Storage'),
        ]], JSON_UNESCAPED_SLASHES),
        'vendor/larena/core/composer.json' => $composer('larena/core', 'Larena\\Core'),
        'vendor/larena/core/src/Core.php' => "<?php // core 1.3.0\n",
        'vendor/larena/storage/composer.json' => $composer('larena/storage', 'Larena\\Storage'),
        'vendor/larena/storage/src/Storage.php' => "<?php // storage 1.2.0\n",
    ];
    // The signed package list: storage 1.3.0, which declares the setting storage.page_size.
    $storageArchive = $tar(['composer.json' => $composer('larena/storage', 'Larena\\Storage'), 'src/Storage.php' => "<?php // storage 1.3.0\n"]);
    $storageRelease = (string) json_encode([
        'schema' => 'larena.package-release', 'schema_version' => 1, 'product' => 'larena', 'package' => 'larena/storage', 'version' => '1.3.0',
        'released_at' => '2026-11-20T10:00:00+00:00', 'distribution' => 'closed',
        'archive' => ['file' => 'larena-storage-1.3.0.tar.gz', 'sha256' => hash('sha256', $storageArchive), 'bytes' => strlen($storageArchive)],
        'requires' => ['larena' => '>=1.3 <2.0', 'packages' => ['larena/core' => '^1.3']], 'backward_incompatible_migrations' => false,
        'settings' => ['storage.page_size'],
    ], JSON_UNESCAPED_SLASHES);
    $listBytes = (string) json_encode([
        'schema' => 'larena.package-list', 'schema_version' => 1, 'product' => 'larena', 'channel' => 'stable', 'list_version' => 7,
        'issued_at' => '2026-11-27T11:00:00+00:00', 'expires_at' => '2026-12-05T12:00:00+00:00',
        'packages' => [['release' => $storageRelease, 'signature' => json_decode($sign($storageRelease), true)]],
    ], JSON_UNESCAPED_SLASHES);
    $listSignature = $sign($listBytes);
    $list = (new PackageListVerifier($verifier))->verify($listBytes, $listSignature, 'stable', $clock());
    $licence = new class () implements PackageUpdateLicence {
        public function refusal(string $package, DateTimeImmutable $releasedAt): ?string
        {
            return null;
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
    $rights = new class () implements SolutionRights {
        public function allows(string $capability): bool
        {
            return true;
        }

        public function offer(string $capability, string $package): array
        {
            return [];
        }
    };
    $clean = new class () implements SolutionSiteContent {
        public function blockers(string $sitepackPath): array
        {
            return [];
        }
    };

    /** A solution folder signed with the test key. @param array<string,mixed> $overrides */
    $folder = static function (string $name, array $overrides = []) use ($root, $sign): string {
        $directory = $root . '/' . $name;
        mkdir($directory, 0755, true);
        file_put_contents($directory . '/shop.sitepack.zip', 'sitepack of ' . $name);
        $bytes = (string) json_encode($overrides + [
            'schema' => 'larena.solution', 'schema_version' => 1, 'id' => 'shop-demo', 'version' => '1.0.0', 'product' => 'larena', 'product_version' => '>=1.3 <2.0',
            'packages' => [['name' => 'larena/storage', 'version' => '^1.3', 'capability' => null]],
            'sitepack' => ['ref' => 'shop.sitepack.zip', 'sha256' => hash('sha256', 'sitepack of ' . $name)],
            'settings' => ['storage.page_size' => 50],
        ], JSON_UNESCAPED_SLASHES);
        file_put_contents($directory . '/solution.json', $bytes);
        file_put_contents($directory . '/solution.json.sig', $sign($bytes));

        return $directory;
    };

    /** The content seam as a recording fake over the pretend database. */
    $content = static fn (RecordingUpdateSite $site): SolutionContent => new class ($site) implements SolutionContent {
        /** @var list<string> */
        public array $calls = [];
        /** @var array<string,string> */
        public array $fail = [];

        public function __construct(private RecordingUpdateSite $site)
        {
        }

        public function importSitePack(string $releaseDirectory, string $archivePath, string $actor): void
        {
            $this->calls[] = 'sitepack:' . basename($releaseDirectory) . ':' . basename($archivePath) . ':' . $actor;
            // A real import that fails half-way has already written part of it.
            $this->site->database['records'][] = 'shop:page';
            if (isset($this->fail['sitepack'])) {
                throw new RuntimeException($this->fail['sitepack']);
            }
        }

        public function applySettings(string $releaseDirectory, string $solutionDirectory, array $keys, string $actor): void
        {
            $this->calls[] = 'settings:' . basename($releaseDirectory) . ':' . implode(',', $keys);
            $this->site->database['records'][] = 'setting:' . implode(',', $keys);
            if (isset($this->fail['settings'])) {
                throw new RuntimeException($this->fail['settings']);
            }
        }
    };

    /** A clean site on the set release 1.3.0 with its fakes, a journal (update_cycles in SQLite) and the client. */
    $world = static function (string $name) use ($root, $verifier, $secret, $public, $tar, $setFiles, $content): array {
        $site = $root . '/' . $name;
        mkdir($site . '/storage/app/public', 0755, true);
        file_put_contents($site . '/.env', "APP_KEY=test\n");
        $archive = $tar($setFiles);
        [$bytes, $signature] = Kit::release('1.3.0', $secret, archive: $archive);
        file_put_contents($root . '/' . $name . '-set.tar.gz', $archive);
        (new ReleaseArchiveExtractor())->extract($verifier->verify($bytes, $signature, '1.0.0'), $root . '/' . $name . '-set.tar.gz', $site, null, $bytes, $signature);
        ReleaseSharedLinks::link($site, '1.3.0');
        (new ReleasePointer($site))->switchTo('1.3.0');
        $fake = new RecordingUpdateSite('1.3.0', ['page:home']);
        $database = $root . '/' . $name . '.sqlite';
        $pdo = new PDO('sqlite:' . $database);
        $pdo->exec(PdoUpdateExecutionStore::schema('sqlite'));
        $store = new PdoUpdateExecutionStore($pdo);
        $audit = new RecordingUpdateLifecycleAudit();
        $cycle = new ReleaseUpdateCycle($site, $verifier, new ReleaseArchiveExtractor(), $fake, $fake, $fake, $fake, $fake, $fake, [$fake], $store, $audit);
        $client = new SiteUpdateClient(['trusted_keys' => ['release.test' => $public], 'site_root' => $site, 'sources' => []],
            $site . '/releases/1.3.0', 'https://shop.example.test', static fn (): PDO => $pdo, new MemoryLogger(),
            FakeUpdateHttpClient::serving([]), new FakeArtisanRunner(static fn (): string => ''));

        return ['site' => $site, 'fake' => $fake, 'store' => $store, 'audit' => $audit, 'cycle' => $cycle, 'client' => $client,
            'pointer' => new ReleasePointer($site), 'content' => $content($fake)];
    };
    $check = new SolutionCheck(new SolutionVerifier($verifier), new PackageBatchPlanner($licence), $rights, $clean);
    $plan = static fn (array $w, string $directory): SolutionPlan => $check->check($directory, InstalledPackages::read($w['site'] . '/releases/1.3.0', '1.3.0'),
        static fn (): PackageList => $list);
    /** The candidate as larena:solution:install builds it: the kept copy, the batch of the packages, the content seam. */
    $candidate = static function (array $w, SolutionPlan $plan, string $directory, string $key) use ($root, $verifier, $licence, $clock, $storageArchive, $listBytes, $listSignature): array {
        $request = $w['client']->solutionRequest($plan->solution, 'user:admin_identity:1', $key);
        $batch = null;
        if ($plan->install !== []) {
            $archive = $root . '/' . basename($w['site']) . '-storage.tar.gz';
            file_put_contents($archive, $storageArchive);
            $batch = new PackageBatchCandidate($verifier, new ReleaseArchiveExtractor(), $licence,
                new PackageBatch($listBytes, $listSignature, ['larena/storage' => '1.3.0'], ['larena/storage' => $archive]), 'stable', $clock);
        }
        $kept = SolutionFolder::keep($plan->solution, $directory, $w['site'], $request->cycleId());

        return [$request, new SolutionCandidate(new SolutionVerifier($verifier), $kept, $plan->solution->sha256, $batch, $w['content'], 'user:admin_identity:1', $plan->declared), $kept];
    };
    $events = static fn (RecordingUpdateLifecycleAudit $audit): array => array_column($audit->events(), 'event');
    $releases = static fn (string $site): array => array_values(array_filter(scandir($site . '/releases') ?: [], static fn (string $n): bool => $n[0] !== '.'));

    try {
        // 1. Happy path: packages + SitePack + settings in one cycle → installed, in the journal.
        $w = $world('happy');
        $directory = $folder('happy-solution');
        $planned = $plan($w, $directory);
        Kit::check(array_map(static fn ($r): string => $r->key(), $planned->install) === ['larena/storage@1.3.0'] && $planned->declared === ['storage.page_size'], 'the check plans storage 1.3.0 and its declared key');
        [$request, $solution, $kept] = $candidate($w, $planned, $directory, 'solution:shop-demo:happy');
        Kit::check($request->steps === ReleaseUpdateCycle::SOLUTION_STEPS && $request->planKey === InstalledSolutions::PLAN
            && $request->correlationRef === 'solution:shop-demo:1.0.0:' . substr($planned->solution->sha256, 0, 16), 'the request names the solution and runs the solution steps');
        Kit::check(str_starts_with($kept, $w['site'] . '/' . SolutionFolder::DIRECTORY . '/') && is_file($kept . '/shop.sitepack.zip') && is_file($kept . '/solution.json.sig'), 'the checked files are kept on the site');
        $done = $w['cycle']->applyCandidate($request, $solution);
        $new = (string) $w['pointer']->current();
        Kit::check($done->state === UpdateCycleState::Completed && $done->completedSteps === ReleaseUpdateCycle::SOLUTION_STEPS, 'the solution completes every step: ' . $done->reasonCode);
        Kit::check(preg_match('/\A1\.3\.0-p7-[a-f0-9]{8}\z/D', $new) === 1 && $done->release?->from === '1.3.0' && $done->release->to === $new
            && str_contains((string) file_get_contents($w['site'] . '/current/vendor/larena/storage/src/Storage.php'), 'storage 1.3.0'), 'the packages are in one new release folder');
        Kit::check($w['content']->calls === ['sitepack:' . $new . ':shop.sitepack.zip:user:admin_identity:1', 'settings:' . $new . ':storage.page_size'], 'SitePack then settings, from the new release, with the kept files and only the declared key');
        $order = array_map(static fn (string $call): string => explode(':', $call)[0], $w['fake']->journal);
        Kit::check(array_search('backup', $order, true) < array_search('migrate', $order, true) && count(preg_grep('/\Abackup:/', $w['fake']->journal)) === 1
            && $w['fake']->journal[count($w['fake']->journal) - 1] === 'maintenance.leave:' . $new && !$w['fake']->isDown(), 'one copy first, one maintenance window, health, maintenance off');
        Kit::check($w['fake']->database['records'] === ['page:home', 'shop:page', 'setting:storage.page_size'], 'the content and the settings are on the site');
        $installedEvent = array_values(array_filter($w['audit']->events(), static fn (array $e): bool => $e['event'] === 'update.solution.installed'))[0] ?? null;
        Kit::check($installedEvent !== null && $installedEvent['facts']['solution'] === 'shop-demo' && $installedEvent['facts']['solution_version'] === '1.0.0'
            && $installedEvent['facts']['kind'] === 'solution', 'the journal says «Решение shop-demo 1.0.0 установлено»');
        $shown = ReleaseInstall::cycle($done);
        Kit::check($shown['solution'] === 'shop-demo' && $shown['solution_version'] === '1.0.0', 'the installation journal names the solution');
        $installed = InstalledSolutions::from($w['store']->latest(100));
        Kit::check(count($installed) === 1 && $installed[0]['id'] === 'shop-demo' && $installed[0]['version'] === '1.0.0' && $installed[0]['actor'] === 'user:admin_identity:1'
            && $installed[0]['installed_at'] !== '' && $installed[0]['backup_ref'] !== null, 'the installed solution: id, version, date, who, its copy');
        Kit::check($w['cycle']->applyCandidate($request, $solution)->cycleId === $done->cycleId && count($w['content']->calls) === 2, 'the same request runs nothing again');

        // 2. S4: the rollback restores code, database and files from the copy; the solution is no longer installed.
        $outcome = $w['cycle']->rollback($installed[0]['cycle_id'], $installed[0]['revision'], true);
        Kit::check($outcome->snapshot->state === UpdateCycleState::RolledBack && $w['pointer']->current() === '1.3.0'
            && $w['fake']->database === ['schema' => '1.3.0', 'records' => ['page:home']], 'the rollback puts the site back as it was');
        Kit::check(in_array('records_after_update_lost', $outcome->warnings, true) && InstalledSolutions::from($w['store']->latest(100)) === [], 'it says records after the install are lost; nothing is installed any more');
        Kit::check(Kit::reason(static fn () => $w['cycle']->rollback($installed[0]['cycle_id'], $outcome->snapshot->revision, true)) === 'update_rollback_not_available', 'a solution taken back cannot be taken back twice');

        // 3. A failure in the SitePack step → automatic rollback → the site unchanged, the refusal names the step.
        $w = $world('sitepack-fails');
        $directory = $folder('fails-solution');
        [$request, $solution] = $candidate($w, $plan($w, $directory), $directory, 'solution:shop-demo:fails');
        $w['content']->fail['sitepack'] = 'solution_sitepack_plan_failed';
        $before = $w['fake']->database;
        $failed = $w['cycle']->applyCandidate($request, $solution);
        Kit::check($failed->state === UpdateCycleState::RecoverableFailed && $failed->failedStep === 'sitepack' && $failed->reasonCode === 'solution_sitepack_plan_failed', 'the failed step is named: ' . $failed->state->value);
        Kit::check($w['pointer']->current() === '1.3.0' && $w['fake']->database === $before && !$w['fake']->isDown()
            && count(preg_grep('/\Arestore:/', $w['fake']->journal)) === 1, 'code back, database and files from the copy, maintenance off: the site is unchanged');
        Kit::check(count($w['content']->calls) === 1 && in_array('update.cycle.rollback_confirmed', $events($w['audit']), true)
            && !in_array('update.solution.installed', $events($w['audit']), true) && InstalledSolutions::from($w['store']->latest(100)) === [], 'no settings, no «установлено», nothing installed');
        Kit::check(ReleaseInstall::cycle($failed)['failed_step'] === 'sitepack', 'the journal shows the step');

        // The same for the settings step.
        $w = $world('settings-fails');
        $directory = $folder('settings-solution');
        [$request, $solution] = $candidate($w, $plan($w, $directory), $directory, 'solution:shop-demo:settings');
        $w['content']->fail['settings'] = 'solution_settings_failed';
        $failed = $w['cycle']->applyCandidate($request, $solution);
        Kit::check($failed->state === UpdateCycleState::RecoverableFailed && $failed->failedStep === 'settings' && $w['pointer']->current() === '1.3.0'
            && $w['fake']->database === ['schema' => '1.3.0', 'records' => ['page:home']], 'a failed settings step rolls back the SitePack too');

        // 4. Refusals stop before any write: a kept copy that changed, a solution other than the checked one.
        $w = $world('refused');
        $directory = $folder('refused-solution');
        [$request, $solution, $kept] = $candidate($w, $plan($w, $directory), $directory, 'solution:shop-demo:refused');
        file_put_contents($kept . '/solution.json', str_replace('"storage.page_size":50', '"storage.page_size":500', (string) file_get_contents($kept . '/solution.json')));
        $blocked = $w['cycle']->applyCandidate($request, $solution);
        Kit::check($blocked->state === UpdateCycleState::Blocked && $blocked->reasonCode === 'solution_signature_invalid', 'a changed copy is refused before the copy: ' . $blocked->reasonCode);
        Kit::check(preg_grep('/\A(backup|maintenance|migrate)/', $w['fake']->journal) === [] && $w['content']->calls === [] && $releases($w['site']) === ['1.3.0'], 'nothing was written for a refused solution');
        $other = $folder('other-solution', ['version' => '1.0.1']);
        $otherPlan = $plan($w, $other);
        $changed = new SolutionCandidate(new SolutionVerifier($verifier), SolutionFolder::keep($otherPlan->solution, $other, $w['site'], str_repeat('a', 32)),
            str_repeat('0', 64), null, $w['content'], 'user:admin_identity:1', $otherPlan->declared);
        $blocked = $w['cycle']->applyCandidate($w['client']->solutionRequest($otherPlan->solution, 'user:admin_identity:1', 'solution:shop-demo:other'), $changed);
        Kit::check($blocked->state === UpdateCycleState::Blocked && $blocked->reasonCode === 'solution_changed' && $w['content']->calls === [], 'another solution than the checked one is refused');
        $undeclared = new SolutionCandidate(new SolutionVerifier($verifier), SolutionFolder::of($w['site'], str_repeat('a', 32)),
            $otherPlan->solution->sha256, null, $w['content'], 'user:admin_identity:1', []);
        $blocked = $w['cycle']->applyCandidate($w['client']->solutionRequest($otherPlan->solution, 'user:admin_identity:1', 'solution:shop-demo:undeclared'), $undeclared);
        Kit::check($blocked->state === UpdateCycleState::Blocked && $blocked->reasonCode === 'solution_setting_undeclared' && preg_grep('/\Abackup/', $w['fake']->journal) === [], 'only declared keys: refused before the copy');
        $plain = $w['client']->solutionRequest($otherPlan->solution, 'user:admin_identity:1', 'solution:wrong:steps');
        $plain = new UpdateCycleRequest($plain->actorRef, $plain->correlationRef, $plain->idempotencyKey, $plain->planKey, $plain->manifest, $plain->entitlement,
            $plain->capability, $plain->artifact, $plain->artifactFile, ReleaseUpdateCycle::STEPS);
        Kit::check(Kit::reason(static fn () => $w['cycle']->applyCandidate($plain, $undeclared)) === 'update_cycle_plan_invalid', 'a solution never runs the plain update steps');

        // 5. A solution of installed packages: the running release stays, only the content changes; nothing is pruned.
        $w = $world('content-only');
        $directory = $folder('content-solution', ['packages' => [['name' => 'larena/core', 'version' => '^1.3', 'capability' => null]], 'settings' => []]);
        $contentPlan = $plan($w, $directory);
        mkdir($w['site'] . '/releases/1.2.9', 0755);
        [$request, $solution] = $candidate($w, $contentPlan, $directory, 'solution:shop-demo:content');
        $done = $w['cycle']->applyCandidate($request, $solution);
        Kit::check($contentPlan->install === [] && $done->state === UpdateCycleState::Completed && $done->release?->to === '1.3.0' && $w['pointer']->current() === '1.3.0', 'the release stays: ' . $done->reasonCode);
        Kit::check($w['content']->calls === ['sitepack:1.3.0:shop.sitepack.zip:user:admin_identity:1'] && $releases($w['site']) === ['1.2.9', '1.3.0'], 'only the SitePack (no settings to write); no release folder removed');
        $outcome = $w['cycle']->rollback($done->cycleId, $done->revision, true);
        Kit::check($outcome->snapshot->state === UpdateCycleState::RolledBack && $w['fake']->database['records'] === ['page:home'], 'a content-only solution is taken back from its copy');

        // The real content seam: storage's import command with a dry run first, the settings command with keys only.
        $calls = [];
        $answers = ['plan' => '{"run_ref":"r1","state":"ready","phase":"planned","plan_digest":"abc","plan":{}}', 'run' => '{"run_ref":"r1","state":"done"}', 'settings' => "{\n    \"status\": \"written\"\n}"];
        $runner = new FakeArtisanRunner(static function (string $release, array $arguments) use (&$calls, &$answers): string {
            $calls[] = $arguments;
            if ($arguments[0] === 'larena:solution:settings') {
                return $answers['settings'];
            }
            if (in_array('--plan-only', $arguments, true)) {
                return match ($answers['plan']) {
                    'throw' => throw new RuntimeException('solution_sitepack_plan_failed'),
                    'denied' => throw new ArtisanCommandFailed('solution_sitepack_plan_failed', 'storage_sitepack_import_denied'),
                    default => "Planning…\n" . $answers['plan'],
                };
            }

            return $answers['run'];
        });
        $artisan = new ArtisanSolutionContent($runner);
        $artisan->importSitePack('/site/releases/new', '/site/kept/shop.sitepack.zip', 'user:admin_identity:1');
        Kit::check($calls[0] === ['larena:storage:sitepack:import', '/site/kept/shop.sitepack.zip', '--scope=site:main', '--actor=user:admin_identity:1', '--publication=keep', '--plan-only']
            && end($calls[1]) === '--sync' && count($calls) === 2, 'the dry run first, then the import');
        $answers['plan'] = 'throw';
        Kit::check(Kit::reason(static fn () => $artisan->importSitePack('/r', '/a.zip', 'user:admin_identity:1')) === 'solution_sitepack_plan_failed' && count($calls) === 3, 'a plan with errors imports nothing');
        $answers['plan'] = 'denied';
        Kit::check(Kit::reason(static fn () => $artisan->importSitePack('/r', '/a.zip', 'user:admin_identity:1')) === 'storage_sitepack_import_denied', 'storage\'s own refusal is the reason shown, not a generic plan failure');
        $answers['plan'] = '{"plan_digest":"abc"}';
        $answers['run'] = '{"state":"failed"}';
        Kit::check(Kit::reason(static fn () => $artisan->importSitePack('/r', '/a.zip', 'user:admin_identity:1')) === 'solution_sitepack_failed', 'an import that did not end is a failure');
        $calls = [];
        $artisan->applySettings('/site/releases/new', '/site/kept', ['storage.page_size', 'shop.currency'], 'user:admin_identity:1');
        Kit::check($calls[0] === ['larena:solution:settings', '/site/kept', '--key=storage.page_size', '--key=shop.currency', '--actor=user:admin_identity:1', '--json'], 'the settings command gets keys, never values');
        $answers['settings'] = '{"status":"failed","reason":"solution_setting_refused"}';
        Kit::check(Kit::reason(static fn () => $artisan->applySettings('/r', '/k', ['a.b'], 'user:admin_identity:1')) === 'solution_setting_refused', 'a refused setting is named');
        Kit::check(Kit::reason(static fn () => new ArtisanSolutionContent($runner, 'site main')) === 'solution_scope_invalid', 'a bad scope is refused');

        // The copy is the rollback point only while larena/backup keeps it.
        $w = $world('backup');
        $status = 'completed';
        $backup = new LarenaBackupSiteCopy(new FakeArtisanRunner(static function (string $release, array $arguments) use (&$status): string {
            return (string) json_encode(['status' => 'passed', 'job_status' => $status]);
        }), 'user:admin_identity:1');
        $ref = LarenaBackupSiteCopy::REF_PREFIX . str_repeat('b', 32);
        Kit::check($backup->exists($w['site'], $ref) && !$backup->exists($w['site'], 'backup.other') && !$backup->exists($w['site'], LarenaBackupSiteCopy::REF_PREFIX . 'x'), 'a kept copy is there; other references are not');
        $status = 'failed';
        Kit::check(!$backup->exists($w['site'], $ref), 'a copy that is gone is not');

        // Words for the new reasons and lines, in every language.
        foreach (glob(dirname(__DIR__, 2) . '/resources/lang/*/integrity.php') ?: [] as $file) {
            $reasons = (require $file)['reasons'] ?? [];
            foreach (['solution_changed', 'solution_sitepack_plan_failed', 'solution_sitepack_failed', 'solution_settings_failed', 'solution_settings_unsupported',
                'solution_setting_missing', 'solution_setting_refused', 'solution_not_installed', 'solution_backup_missing', 'solution_folder_write_failed'] as $code) {
                Kit::check(is_string($reasons[$code] ?? null) && $reasons[$code] !== '', "Words for $code must be in $file.");
            }
        }
        foreach (['ru', 'en'] as $locale) {
            $words = require dirname(__DIR__, 2) . '/resources/lang/' . $locale . '/solutions.php';
            foreach (['install_with', 'installed', 'not_installed', 'failed_step', 'rollback_plan', 'rollback_loses', 'rollback_with', 'rollback_refused', 'rolled_back',
                'rollback_failed', 'reconcile_unchanged', 'reconcile_differs'] as $key) {
                Kit::check(is_string($words[$key] ?? null) && $words[$key] !== '', "$locale words for $key");
            }
            $journal = (require dirname(__DIR__, 2) . '/resources/lang/' . $locale . '/updates.php')['journal'];
            Kit::check(is_string($journal['solution'] ?? null) && is_string($journal['solution_rollback'] ?? null), "$locale journal words for a solution");
        }
        Kit::check(str_contains((string) (require dirname(__DIR__, 2) . '/resources/lang/ru/solutions.php')['installed'], 'установлено'), 'ru: «Решение … установлено»');
    } finally {
        Kit::remove($root);
    }
    echo "SolutionInstallTest passed.\n";
})();
