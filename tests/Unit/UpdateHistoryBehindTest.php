<?php

declare(strict_types=1);

require_once __DIR__ . '/../Support/UpdateClientFakes.php';

use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Translation\FileLoader;
use Illuminate\Translation\Translator;
use Larena\UpdateClient\Enums\UpdateCycleState;
use Larena\UpdateClient\Laravel\ActivationTokenStore;
use Larena\UpdateClient\Laravel\Console\UpdateRollbackCommand;
use Larena\UpdateClient\Laravel\Console\UpdateStatusCommand;
use Larena\UpdateClient\Laravel\Http\OpcacheResetController;
use Larena\UpdateClient\Laravel\Http\SiteHealthController;
use Larena\UpdateClient\Laravel\HttpSiteHealth;
use Larena\UpdateClient\Laravel\ReleaseInstall;
use Larena\UpdateClient\Laravel\SiteUpdateClient;
use Larena\UpdateClient\Release\ReleaseArchiveExtractor;
use Larena\UpdateClient\Release\ReleasePointer;
use Larena\UpdateClient\Release\ReleaseSharedLinks;
use Larena\UpdateClient\Release\ReleaseSignatureVerifier;
use Larena\UpdateClient\Runtime\PdoUpdateExecutionStore;
use Larena\UpdateClient\Source\UpdateHttpRequest;
use Larena\UpdateClient\Tests\Support\FakeArtisanRunner;
use Larena\UpdateClient\Tests\Support\FakeUpdateHttpClient;
use Larena\UpdateClient\Tests\Support\MemoryLogger;
use Larena\UpdateClient\Tests\Support\PretendSite;
use Larena\UpdateClient\Tests\Support\UpdateClientTestKit as Kit;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

// Update history and rollback, the way the docara stand met them on 04.12 (task Э5): updates applied one after another
// through `larena:update:apply` (as 1.7.28 → … → 1.7.33), then the site database put back from a host snapshot taken
// before them while the code stayed on the newest release.
// - `larena:update:status` and `--json` list the same cycles; the rollback finds the last update by itself.
// - After such a restore the history ends on an older release: status says so, the rollback refuses with
//   `update_rollback_history_behind` (not the bare «not available»), and a cycle id from before the restore is
//   `update_cycle_not_found`. The next update through the updater can be taken back again.
(static function (): void {
    $pair = sodium_crypto_sign_keypair();
    $secret = sodium_crypto_sign_secretkey($pair);
    $public = base64_encode(sodium_crypto_sign_publickey($pair));
    $verifier = new ReleaseSignatureVerifier(['release.test' => $public]);
    $source = 'https://github.com/example/larena/releases';
    $root = Kit::temp('history-behind');
    $site = $root . '/site';
    mkdir($site . '/storage/app/public', 0755, true);
    file_put_contents($site . '/.env', "APP_KEY=test\n");
    $pointer = new ReleasePointer($site);
    $published = [];
    foreach (['1.2.0', '1.3.0', '1.4.0', '1.5.0', '1.6.0'] as $version) {
        [$bytes, $signature, $archive] = Kit::release($version, $secret);
        $published[$source . '/download/v' . $version . '/release.json'] = [200, $bytes];
        $published[$source . '/download/v' . $version . '/release.json.sig'] = [200, $signature];
        $published[$source . '/download/v' . $version . '/larena-' . $version . '.tar.gz'] = [200, $archive];
        if ($version === '1.2.0') {
            file_put_contents($root . '/a.tar.gz', $archive);
            (new ReleaseArchiveExtractor())->extract($verifier->verify($bytes, $signature, '1.0.0'), $root . '/a.tar.gz', $site);
            ReleaseSharedLinks::link($site, $version);
            $pointer->switchTo($version);
        }
    }

    $world = new PretendSite();
    $artisan = new FakeArtisanRunner(static function (string $release, array $arguments) use ($world): string {
        $version = basename($release);
        switch ($arguments[0]) {
            case 'down': $world->down = true; return '';
            case 'up': $world->down = false; return '';
            case 'migrate': $world->schema = $version; return '';
            case 'larena:access-sync-system-presets': case 'optimize:clear': case 'queue:restart': case 'larena:queue-work': return '';
            case 'larena:backup:run':
                $id = substr(hash('sha256', $arguments[1]), 0, 32);
                $world->copies[$id] = $world->schema;
                return (string) json_encode(['status' => 'passed', 'job_id' => $id]);
            case 'larena:backup:drill': return (string) json_encode(['status' => 'passed', 'job_id' => str_repeat('d', 32)]);
            case 'larena:backup:status': return (string) json_encode(['status' => 'passed', 'job_status' => 'completed']);
            case 'larena:backup:restore': $world->schema = $world->copies[$arguments[1]]; return (string) json_encode(['status' => 'passed']);
        }
        throw new RuntimeException('unexpected');
    });
    $controller = new OpcacheResetController(new ActivationTokenStore($site . '/storage/app/larena/update'));
    $http = new FakeUpdateHttpClient(static function (UpdateHttpRequest $request) use ($published, $controller): array {
        if (str_starts_with($request->url, 'https://github.com/')) {
            return $published[$request->url] ?? [404, ''];
        }
        if ($request->method === 'POST') {
            $response = $controller(Request::create('/x', 'POST', server: ['HTTP_X_LARENA_UPDATE_TOKEN' => $request->headers[\Larena\UpdateClient\Laravel\OpcacheResetActivation::HEADER] ?? '']));

            return [$response->getStatusCode(), (string) $response->getContent()];
        }

        return str_ends_with($request->url, HttpSiteHealth::PATH) ? [200, (string) (new SiteHealthController())()->getContent()] : [200, 'ok'];
    });
    // A database file, as on a site: every command below opens its own connection, like a new artisan process.
    $database = $root . '/site.sqlite';
    (new PDO('sqlite:' . $database))->exec(PdoUpdateExecutionStore::schema('sqlite'));
    $client = new SiteUpdateClient(
        ['trusted_keys' => ['release.test' => $public], 'sources' => [$source], 'channel' => 'stable'],
        $site . '/releases/1.2.0',
        'https://site.example.test',
        static fn (): PDO => new PDO('sqlite:' . $database),
        new MemoryLogger(),
        $http,
        $artisan,
    );
    $app = new Application($root);
    $app->instance(SiteUpdateClient::class, $client);
    $translator = new Translator(new FileLoader(new Filesystem(), dirname(__DIR__, 2) . '/resources/lang'), 'en');
    $translator->addNamespace('larena-update-client', dirname(__DIR__, 2) . '/resources/lang');
    $app->instance('translator', $translator);
    /** @return array{int, string} */
    $run = static function (Command $command, array $input) use ($app): array {
        $command->setLaravel($app);
        $output = new BufferedOutput();
        $exit = $command->run(new ArrayInput($input), $output);

        return [$exit, $output->fetch()];
    };
    /** @return array{int, array<string,mixed>} */
    $json = static function (Command $command, array $input) use ($run): array {
        [$exit, $text] = $run($command, $input + ['--json' => true]);

        return [$exit, json_decode($text, true, 512, JSON_THROW_ON_ERROR)];
    };
    // As `larena:update:apply <version>` runs it: download, a fresh idempotency key, the cycle with the real seams.
    $install = static function (string $version) use ($client): array {
        $download = $client->source()->download($version, $client->installedVersion());
        $cycle = $client->cycle('user:admin_identity:1')->apply(
            $client->request($download->release, 'user:admin_identity:1', 'update:' . $version . ':' . bin2hex(random_bytes(8))),
            $download->releaseBytes, $download->signatureBytes, $download->archivePath,
        );
        $result = ReleaseInstall::cycle($cycle);
        Kit::check($cycle->state === UpdateCycleState::Completed, 'The update to ' . $version . ' must complete: ' . json_encode($result));

        return $result;
    };

    try {
        $first = $install('1.3.0');
        $snapshot = (new PdoUpdateExecutionStore(new PDO('sqlite:' . $database)))->history(); // what a host snapshot would hold now
        $install('1.4.0');
        $last = $install('1.5.0');
        Kit::check($pointer->current() === '1.5.0', 'The site must run 1.5.0 after three updates.');

        // 1. Text and --json are one list: the same cycles in the same order (three updates within a second here).
        [, $text] = $run(new UpdateStatusCommand(), ['--limit' => 10]);
        [, $status] = $json(new UpdateStatusCommand(), ['--limit' => 10]);
        $ids = array_column($status['cycles'], 'cycle_id');
        preg_match_all('/\[([a-f0-9]{32})\]/', $text, $shown);
        Kit::check(count($ids) === 3 && in_array($last['cycle_id'], $ids, true) && $shown[1] === $ids,
            'Status text and --json must list the same cycles: ' . json_encode([$shown[1], $ids]));
        Kit::check(!isset($status['history_ends_on']) && !str_contains($text, 'Update history ends on'), 'A history that reaches the running release is not flagged.');

        // 2. The rollback finds the last update by itself and by its id.
        [$exit, $rollback] = $json(new UpdateRollbackCommand(), ['--actor' => 'user:admin_identity:1']);
        Kit::check($rollback['status'] === 'confirmation_required' && $rollback['confirm_cycle_id'] === $last['cycle_id']
            && $rollback['from'] === '1.5.0' && $rollback['to'] === '1.4.0', 'The rollback must find the last update: ' . json_encode($rollback));
        [, $byId] = $json(new UpdateRollbackCommand(), ['--actor' => 'user:admin_identity:1', '--cycle' => $last['cycle_id']]);
        Kit::check($byId['status'] === 'confirmation_required' && $byId['confirm_cycle_id'] === $last['cycle_id'], 'The rollback must find the cycle by its id.');

        // 3. The database comes back from the snapshot taken after the first update; the code stays on 1.5.0.
        $pdo = new PDO('sqlite:' . $database);
        $pdo->exec('DELETE FROM ' . PdoUpdateExecutionStore::TABLE);
        (new PdoUpdateExecutionStore($pdo))->reinstate($snapshot);
        [, $text] = $run(new UpdateStatusCommand(), []);
        [, $status] = $json(new UpdateStatusCommand(), []);
        Kit::check(($status['history_ends_on'] ?? null) === '1.3.0' && array_column($status['cycles'], 'cycle_id') === [$first['cycle_id']],
            'Status --json must say the history ends on 1.3.0: ' . json_encode($status['history_ends_on'] ?? null));
        Kit::check(str_contains($text, 'Update history ends on release 1.3.0, the site runs 1.5.0: The database came back from a copy taken before the last updates'),
            'Status text must say the history is behind: ' . $text);
        [$exit, $refused] = $json(new UpdateRollbackCommand(), ['--actor' => 'user:admin_identity:1']);
        Kit::check($exit === 1 && $refused['reason'] === 'update_rollback_history_behind', 'A history behind the code is its own refusal: ' . json_encode($refused));
        [, $plain] = $run(new UpdateRollbackCommand(), ['--actor' => 'user:admin_identity:1']);
        Kit::check(str_contains($plain, 'Failed: update_rollback_history_behind.') && str_contains($plain, 'The site was not changed.'), 'The refusal is explained: ' . $plain);
        [, $gone] = $json(new UpdateRollbackCommand(), ['--actor' => 'user:admin_identity:1', '--cycle' => $last['cycle_id']]);
        Kit::check($gone['reason'] === 'update_cycle_not_found', 'A cycle the restored database does not hold is not found.');
        Kit::check($pointer->current() === '1.5.0' && $world->schema === '1.5.0' && !$world->down, 'A refused rollback changes nothing.');

        // 4. The next update through the updater starts the history again: it can be rolled back, for real.
        $next = $install('1.6.0');
        [, $status] = $json(new UpdateStatusCommand(), []);
        Kit::check(!isset($status['history_ends_on']), 'After the next update the history reaches the running release.');
        [$exit, $done] = $json(new UpdateRollbackCommand(), ['--actor' => 'user:admin_identity:1', '--confirm' => $next['cycle_id']]);
        Kit::check($exit === 0 && $done['status'] === UpdateCycleState::RolledBack->value && $done['cycle_id'] === $next['cycle_id']
            && $pointer->current() === '1.5.0' && $world->schema === '1.5.0', 'The next update must roll back: ' . json_encode($done));
        [, $status] = $json(new UpdateStatusCommand(), []);
        Kit::check(!isset($status['history_ends_on']), 'A rolled back cycle leaves the site on its «from»: the history agrees.');
        [, $again] = $json(new UpdateRollbackCommand(), ['--actor' => 'user:admin_identity:1']);
        Kit::check($again['reason'] === 'update_rollback_not_available', 'Nothing left to take back is the plain refusal.');

        // Words for the new reasons in every language.
        foreach (glob(dirname(__DIR__, 2) . '/resources/lang/*/integrity.php') ?: [] as $file) {
            $reasons = (require $file)['reasons'] ?? [];
            foreach (['update_history_behind', 'update_rollback_history_behind', 'update_rollback_not_available', 'update_cycle_not_found'] as $code) {
                Kit::check(is_string($reasons[$code] ?? null) && $reasons[$code] !== '', "Words for $code must be in $file.");
            }
        }
    } finally {
        Kit::remove($root);
    }
    echo "UpdateHistoryBehindTest passed.\n";
})();
