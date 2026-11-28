<?php

declare(strict_types=1);

require_once __DIR__ . '/../Support/UpdateClientFakes.php';

use Larena\UpdateClient\Laravel\Admin\SolutionAdminService;
use Larena\UpdateClient\Laravel\ArtisanCommandFailed;
use Larena\UpdateClient\Laravel\ArtisanSolutionContent;
use Larena\UpdateClient\Laravel\ProcessArtisanRunner;
use Larena\UpdateClient\Laravel\SiteUpdateClient;
use Larena\UpdateClient\Laravel\SolutionInstall;
use Larena\UpdateClient\Laravel\SolutionWords;
use Larena\UpdateClient\Runtime\PdoUpdateExecutionStore;
use Larena\UpdateClient\Solutions\SolutionFolder;
use Larena\UpdateClient\Solutions\SolutionOperations;
use Larena\UpdateClient\Solutions\SolutionRights;
use Larena\UpdateClient\Solutions\SolutionSiteContent;
use Larena\UpdateClient\Tests\Support\FakeArtisanRunner;
use Larena\UpdateClient\Tests\Support\FakeUpdateHttpClient;
use Larena\UpdateClient\Tests\Support\MemoryLogger;
use Larena\UpdateClient\Tests\Support\UpdateClientTestKit as Kit;

// «Лицензия и обновления» → «Решения» (§14 stage 4, S5): the admin's check over the console's code (the plan, or every
// refusal in plain words with «Попробовать» / «Купить»), a checked solution staged for the queue, «Установить» and
// «Откатить» only as queue jobs (never a cycle in the request), the job's end kept for the page with its journal
// cycle; and the settings step keeping its own refusal reason when its command exits non-zero. Throwaway keys, a
// temporary site, no network.
(static function (): void {
    $pair = sodium_crypto_sign_keypair();
    $secret = sodium_crypto_sign_secretkey($pair);
    $public = base64_encode(sodium_crypto_sign_publickey($pair));
    $sign = static fn (string $bytes): string => (string) json_encode(['key_id' => 'release.test', 'signature' => base64_encode(sodium_crypto_sign_detached($bytes, $secret))]);
    $root = Kit::temp('solution-admin');
    $release = $root . '/releases/1.3.0';
    mkdir($release . '/vendor/composer', 0755, true);
    file_put_contents($release . '/.larena-release', (string) json_encode(['version' => '1.3.0']));
    file_put_contents($release . '/vendor/composer/installed.json', (string) json_encode(['packages' => [
        ['name' => 'larena/core', 'version' => '1.3.0'], ['name' => 'larena/storage', 'version' => '1.3.0'], ['name' => 'larena/shop', 'version' => '1.0.0'],
    ]], JSON_UNESCAPED_SLASHES));
    symlink('releases/1.3.0', $root . '/current');
    $database = $root . '/site.sqlite';
    (new PDO('sqlite:' . $database))->exec(PdoUpdateExecutionStore::schema('sqlite'));
    $client = new SiteUpdateClient(
        ['trusted_keys' => ['release.test' => $public], 'site_root' => $root, 'sources' => ['https://update.example.org/releases']],
        $release, 'https://site.example.test', static fn (): PDO => new PDO('sqlite:' . $database), new MemoryLogger(), FakeUpdateHttpClient::serving([]),
        new FakeArtisanRunner(static fn (): string => ''),
    );
    $allowed = ['shop.base' => true];
    $rights = new class ($allowed) implements SolutionRights {
        /** @param array<string,bool> $allowed */
        public function __construct(public array $allowed)
        {
        }

        public function allows(string $capability): bool
        {
            return $this->allowed[$capability] ?? false;
        }

        public function offer(string $capability, string $package): array
        {
            return ['title' => 'Магазин', 'trial' => true, 'trial_days' => 14, 'shop_url' => 'https://shop.example.com/larena/shop'];
        }
    };
    $clean = new class () implements SolutionSiteContent {
        public function blockers(string $sitepackPath): array
        {
            return [];
        }
    };
    $words = new SolutionWords(new class () implements Illuminate\Contracts\Translation\Translator {
        public function get($key, array $replace = [], $locale = null)
        {
            return $key . '[' . ($replace['days'] ?? '') . ']';
        }

        public function choice($key, $number, array $replace = [], $locale = null)
        {
            return $this->get($key, $replace);
        }

        public function getLocale()
        {
            return 'ru';
        }

        public function setLocale($locale)
        {
        }
    });
    $folder = static function (string $name) use ($root, $sign): string {
        $directory = $root . '/upload/' . $name;
        mkdir($directory, 0700, true);
        file_put_contents($directory . '/shop.sitepack.zip', 'sitepack of ' . $name);
        $bytes = (string) json_encode([
            'schema' => 'larena.solution', 'schema_version' => 1, 'id' => 'shop-demo', 'version' => '1.0.0', 'product' => 'larena', 'product_version' => '>=1.3 <2.0',
            'packages' => [['name' => 'larena/storage', 'version' => '^1.3', 'capability' => null], ['name' => 'larena/shop', 'version' => '^1.0', 'capability' => 'shop.base']],
            'sitepack' => ['ref' => 'shop.sitepack.zip', 'sha256' => hash('sha256', 'sitepack of ' . $name)],
            'settings' => [],
        ], JSON_UNESCAPED_SLASHES);
        file_put_contents($directory . '/solution.json', $bytes);
        file_put_contents($directory . '/solution.json.sig', $sign($bytes));

        return $directory;
    };
    $dispatched = [];
    $dispatch = static function (string $type, array $payload, string $key) use (&$dispatched): string {
        $dispatched[] = [$type, $payload, $key];

        return 'job-' . count($dispatched);
    };
    $state = $root . '/storage/app/larena/update/solution-jobs.json';
    $real = new SolutionInstall($client, $rights, $clean);
    $service = new SolutionAdminService(static fn (): SolutionOperations => $real, static fn (): string => $root, $state, $dispatch, $words);

    try {
        // 1. The page before anything: no solution installed, the queue there, nothing busy.
        $view = $service->overview();
        Kit::check($view['installed'] === [] && $view['installed_reason'] === null && $view['jobs'] === [] && $view['queue'] && !$view['busy'], 'An empty page.');

        // 2. «Проверить»: the plan; the checked files staged for the queue, nothing else written.
        $checked = $service->check($folder('good'));
        Kit::check($checked['status'] === 'planned' && $checked['solution'] === 'shop-demo' && $checked['present'] !== [] && $checked['install'] === [], 'The plan: ' . json_encode($checked));
        $staged = SolutionFolder::staged($root, (string) $checked['staged']);
        Kit::check(is_file($staged . '/solution.json') && is_file($staged . '/solution.json.sig') && is_file($staged . '/shop.sitepack.zip'), 'The checked files are staged.');
        Kit::check($client->store()->latest(10) === [] && !is_dir($root . '/' . SolutionFolder::DIRECTORY), 'A check runs no cycle and keeps no cycle copy.');

        // 3. A refusal: the missing right in words, with «Попробовать 14 дней» and «Купить»; nothing staged.
        $rights->allowed = [];
        $refused = $service->check($folder('no-rights'));
        Kit::check($refused['status'] === 'refused' && !isset($refused['staged']) && $refused['refusals'][0]['reason'] === 'solution_rights_missing', 'Refused for the right.');
        $text = (string) $refused['refusals'][0]['text'];
        Kit::check(str_contains($text, 'solutions.try[14]') && str_contains($text, 'solutions.buy[]') && str_contains($text, 'https://shop.example.com/larena/shop')
            && $refused['refusals'][0]['addons'][0]['capability'] === 'shop.base', 'The refusal offers the trial and «Купить»: ' . $text);
        Kit::check($service->queueInstall((string) $checked['staged'], 'user:admin_identity:1')['reason'] === 'solution_rights_missing' && $dispatched === [],
            'The install checks again and refuses what the job would refuse.');
        $rights->allowed = ['shop.base' => true];

        // 4. «Установить»: to the queue only — a job with the staged token, the person and a key; no cycle in the request.
        Kit::check($service->queueInstall((string) $checked['staged'], '')['reason'] === 'update_actor_required', 'Without a person nothing is queued.');
        Kit::check($service->queueInstall(str_repeat('a', 32), 'user:admin_identity:1')['reason'] === 'solution_staged_unknown'
            && $service->queueInstall('../etc', 'user:admin_identity:1')['reason'] === 'solution_staged_unknown', 'Only a staged copy can be installed.');
        $queued = $service->queueInstall((string) $checked['staged'], 'user:admin_identity:1');
        Kit::check($queued['done'] && $queued['reason'] === 'solution_queued' && $queued['job'] === 'job-1', 'Queued: ' . json_encode($queued));
        Kit::check(count($dispatched) === 1 && $dispatched[0][0] === SolutionAdminService::INSTALL_JOB && $dispatched[0][1]['staged'] === $checked['staged']
            && $dispatched[0][1]['actor'] === 'user:admin_identity:1' && str_starts_with($dispatched[0][2], 'solution:shop-demo:1.0.0:')
            && $dispatched[0][1]['idempotency_key'] === $dispatched[0][2], 'The job carries the staged copy, the person and its key.');
        Kit::check($client->store()->latest(10) === [] && !is_dir($root . '/' . SolutionFolder::DIRECTORY) && is_dir($staged), 'No cycle in the request; the staged copy waits for the job.');
        $view = $service->overview();
        Kit::check($view['busy'] && $view['jobs'][0]['state'] === 'queued' && $view['jobs'][0]['operation'] === 'install' && $view['jobs'][0]['solution'] === 'shop-demo', 'The page says it is queued.');
        $again = $service->check($folder('again'));
        Kit::check($service->queueInstall((string) $again['staged'], 'user:admin_identity:1')['reason'] === 'solution_already_queued' && count($dispatched) === 1, 'A second job waits for the first.');
        $noQueue = new SolutionAdminService(static fn (): SolutionOperations => $real, static fn (): string => $root, $root . '/other-state.json', null, $words);
        Kit::check($noQueue->queueInstall((string) $again['staged'], 'user:admin_identity:1')['reason'] === 'update_queue_unavailable' && !$noQueue->overview()['queue'], 'No queue: no install from the page.');

        // 5. The job: exactly the console's install from the staged copy; its end and the journal cycle kept; the copy gone.
        $calls = [];
        $fake = new class ($calls) implements SolutionOperations {
            /** @param list<string> $calls */
            public function __construct(public array $calls)
            {
            }

            public function check(string $path): array
            {
                return ['status' => 'planned'];
            }

            public function install(string $path, string $actor, string $idempotencyKey = ''): array
            {
                $this->calls[] = 'install:' . basename(dirname($path)) . ':' . $actor . ':' . $idempotencyKey;

                return ['status' => 'completed', 'cycle_id' => str_repeat('c', 32), 'solution' => 'shop-demo', 'version' => '1.0.0'];
            }

            public function rollback(string $id, ?string $actor): array
            {
                $this->calls[] = 'rollback:' . $id . ':' . ($actor ?? 'plan');

                return $actor === null
                    ? ($id === 'shop-demo' ? ['status' => 'planned', 'solution' => 'shop-demo', 'version' => '1.0.0'] : ['status' => 'refused', 'reason' => 'solution_not_installed'])
                    : ['status' => 'recoverable_failed', 'reason' => 'update_rollback_current_differs', 'cycle_id' => str_repeat('d', 32)];
            }

            public function installed(): array
            {
                return [];
            }
        };
        $worker = new SolutionAdminService(static fn (): SolutionOperations => $fake, static fn (): string => $root, $state, $dispatch, $words);
        $handler = new \Larena\UpdateClient\Laravel\Admin\SolutionJobHandler(static fn (): SolutionAdminService => $worker, SolutionAdminService::INSTALL_JOB);
        $context = (new ReflectionClass(\Larena\Queue\Data\QueueExecutionContext::class))->newInstanceWithoutConstructor();
        $result = $handler->handle($context, $dispatched[0][1]);
        Kit::check($result->succeeded && ($result->metadata['cycle_id'] ?? null) === str_repeat('c', 32), 'The job ended well.');
        Kit::check($fake->calls === ['install:solutions-staged:user:admin_identity:1:' . $dispatched[0][2]], 'The job installs from the staged copy with its key: ' . json_encode($fake->calls));
        Kit::check(!is_dir($staged), 'The staged copy is removed after the job.');
        $view = $service->overview();
        Kit::check(!$view['busy'] && $view['jobs'][0]['state'] === 'completed' && $view['jobs'][0]['cycle_id'] === str_repeat('c', 32) && isset($view['jobs'][0]['finished_at']),
            'The page shows the end and the journal cycle: ' . json_encode($view['jobs'][0]));
        $gone = $worker->run(SolutionAdminService::INSTALL_JOB, $dispatched[0][1]);
        Kit::check($gone === ['status' => 'failed', 'reason' => 'solution_staged_unknown'], 'A job whose staged copy is gone installs nothing.');

        // 6. «Откатить»: refused here when it would be refused there; otherwise to the queue; its failure kept in words.
        Kit::check($worker->queueRollback('other', 'user:admin_identity:1')['reason'] === 'solution_not_installed', 'An unknown solution is not queued.');
        $back = $worker->queueRollback('shop-demo', 'user:admin_identity:1');
        Kit::check($back['done'] && $dispatched[count($dispatched) - 1][0] === SolutionAdminService::ROLLBACK_JOB && $dispatched[count($dispatched) - 1][1]['solution'] === 'shop-demo'
            && str_starts_with($back['key'], 'solution-rollback:shop-demo:1.0.0:'), 'The rollback goes to the queue.');
        $rollback = new \Larena\UpdateClient\Laravel\Admin\SolutionJobHandler(static fn (): SolutionAdminService => $worker, SolutionAdminService::ROLLBACK_JOB);
        $rollback->handle($context, $dispatched[count($dispatched) - 1][1]);
        $view = $worker->overview();
        Kit::check($view['jobs'][0]['operation'] === 'rollback' && $view['jobs'][0]['state'] === 'recoverable_failed' && $view['jobs'][0]['reason'] === 'update_rollback_current_differs',
            'A rollback that did not go is kept with its reason.');
        Kit::check(SolutionAdminService::succeeded(['status' => 'rolled_back']) && !SolutionAdminService::succeeded(['status' => 'recoverable_failed']), 'Success is completed or rolled back.');

        // 7. The settings step keeps its own reason when its command exits non-zero (the real process runner).
        $artisan = $root . '/settings-release';
        mkdir($artisan);
        file_put_contents($artisan . '/artisan', "<?php\necho json_encode(['status' => 'failed', 'reason' => 'solution_setting_refused', 'key' => 'shop.currency'], JSON_PRETTY_PRINT), \"\\n\";\nexit(1);\n");
        $runner = new ProcessArtisanRunner(PHP_BINARY, 60);
        try {
            $runner->run($artisan, ['larena:solution:settings'], 'solution_settings_failed');
            Kit::check(false, 'A failing command must throw.');
        } catch (ArtisanCommandFailed $failed) {
            Kit::check($failed->getMessage() === 'solution_settings_failed' && $failed->answered === 'solution_setting_refused', 'The runner keeps the answered reason.');
        }
        $content = new ArtisanSolutionContent($runner);
        Kit::check(Kit::reason(static fn () => $content->applySettings($artisan, $root . '/kept', ['shop.currency'], 'user:admin_identity:1')) === 'solution_setting_refused',
            'The settings step surfaces solution_setting_refused, not solution_settings_failed.');
        file_put_contents($artisan . '/artisan', "<?php\necho 'Stack trace with /secret/path';\nexit(1);\n");
        Kit::check(Kit::reason(static fn () => $content->applySettings($artisan, $root . '/kept', ['shop.currency'], 'user:admin_identity:1')) === 'solution_settings_failed',
            'Without an answered code the step says the general reason, never the output.');
        Kit::check(ArtisanCommandFailed::answeredReason("noise\n{\"reason\":\"Not A Code\"}") === null && ArtisanCommandFailed::answeredReason('{"reason":"a.b_c"}') === 'a.b_c', 'Only a code is taken.');

        // Words for the new reasons, in every language.
        foreach (glob(dirname(__DIR__, 2) . '/resources/lang/*/integrity.php') ?: [] as $file) {
            $reasons = (require $file)['reasons'] ?? [];
            foreach (['solution_staged_unknown', 'solution_already_queued', 'solution_queued', 'solution_upload_invalid'] as $code) {
                Kit::check(is_string($reasons[$code] ?? null) && $reasons[$code] !== '', "Words for $code must be in $file.");
            }
        }
        $journal = (string) file_get_contents(dirname(__DIR__, 2) . '/resources/views/updates/index.blade.php');
        Kit::check(str_contains($journal, 'id="update-cycle-{{ $cycle[\'cycle_id\'] }}"'), 'The journal rows can be linked to by their cycle.');
    } finally {
        Kit::remove($root);
    }
    echo "SolutionAdminTest passed.\n";
})();
