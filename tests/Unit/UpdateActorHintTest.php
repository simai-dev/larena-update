<?php

declare(strict_types=1);

require_once __DIR__ . '/../Support/UpdateClientFakes.php';

use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Translation\FileLoader;
use Illuminate\Translation\Translator;
use Larena\Licensing\Site\SiteDataAccess;
use Larena\UpdateClient\Laravel\Console\SolutionInstallCommand;
use Larena\UpdateClient\Laravel\Console\UpdateApplyCommand;
use Larena\UpdateClient\Laravel\Console\UpdatePackagesCommand;
use Larena\UpdateClient\Laravel\Console\UpdateRemoveCommand;
use Larena\UpdateClient\Laravel\SiteUpdateClient;
use Larena\UpdateClient\Tests\Support\FakeArtisanRunner;
use Larena\UpdateClient\Tests\Support\FakeUpdateHttpClient;
use Larena\UpdateClient\Tests\Support\MemoryLogger;
use Larena\UpdateClient\Tests\Support\UpdateClientTestKit as Kit;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

// A console command refused for a missing or malformed --actor says what to give (2026-11-30): `--json` keeps the reason
// code and adds `hint`; the plain output prints the hint under «Failed: …», in the site's language. The refusal comes
// before anything is read, so the client here has no site and no server.
(static function (): void {
    $root = Kit::temp('actor-hint');
    $app = new Application($root);
    $app->instance(SiteUpdateClient::class, new SiteUpdateClient(
        [], $root, 'https://site.example.test', static fn (): PDO => throw new RuntimeException('no database'), new MemoryLogger(),
        FakeUpdateHttpClient::serving([]), new FakeArtisanRunner(static fn (): string => ''),
    ));
    $app->instance(SiteDataAccess::class, (new ReflectionClass(SiteDataAccess::class))->newInstanceWithoutConstructor());
    /** @return array{int, string} */
    $run = static function (Command $command, array $input) use ($app): array {
        $command->setLaravel($app);
        $output = new BufferedOutput();
        $exit = $command->run(new ArrayInput($input), $output);

        return [$exit, $output->fetch()];
    };
    $json = static function (Command $command, array $input) use ($run): array {
        [$exit, $text] = $run($command, $input + ['--json' => true]);

        return [$exit, json_decode($text, true, 512, JSON_THROW_ON_ERROR)];
    };

    $refusals = [
        'packages' => [static fn (): Command => new UpdatePackagesCommand(), ['--apply' => true]],
        'apply' => [static fn (): Command => new UpdateApplyCommand(), ['version' => '1.3.0']],
        'remove' => [static fn (): Command => new UpdateRemoveCommand(), ['package' => 'larena/chat', '--apply' => true]],
        'solution install' => [static fn (): Command => new SolutionInstallCommand(), ['path' => $root . '/solution', '--apply' => true]],
    ];
    foreach ($refusals as $name => [$command, $input]) {
        [$exit, $payload] = $json($command(), $input);
        Kit::check($exit === 1 && $payload['status'] === 'failed' && $payload['reason'] === 'update_actor_required'
            && str_contains((string) ($payload['hint'] ?? ''), '--actor=<subject_ref of an active administrator>')
            && str_contains($payload['hint'], 'user:admin_identity:1'), $name . ': the JSON refusal keeps its code and says how to name the actor.');
        [$exit, $payload] = $json($command(), $input + ['--actor' => 'not an actor']);
        Kit::check($exit === 1 && $payload['reason'] === 'update_actor_invalid' && str_contains((string) ($payload['hint'] ?? ''), 'type:id'),
            $name . ': a malformed actor is refused with the form of a subject_ref.');
    }

    [$exit, $text] = $run(new UpdatePackagesCommand(), ['--apply' => true]);
    $lines = explode("\n", trim($text));
    Kit::check($exit === 1 && $lines[0] === 'Failed: update_actor_required.' && str_starts_with($lines[1] ?? '', 'Name who acts: add --actor='),
        'packages --apply: the plain refusal says what to do.');

    $translator = new Translator(new FileLoader(new Filesystem(), dirname(__DIR__, 2) . '/resources/lang'), 'ru');
    $translator->addNamespace('larena-update-client', dirname(__DIR__, 2) . '/resources/lang');
    $app->instance('translator', $translator);
    [$exit, $text] = $run(new UpdatePackagesCommand(), ['--apply' => true]);
    Kit::check($exit === 1 && str_contains($text, 'Укажите, кто выполняет: добавьте --actor=<subject_ref действующего администратора>'), 'The hint speaks the site\'s language.');
    foreach (['en', 'ru'] as $locale) {
        $hints = (require dirname(__DIR__, 2) . '/resources/lang/' . $locale . '/console.php')['hints'];
        Kit::check(array_keys($hints) === ['update_actor_required', 'update_actor_invalid'], $locale . ': both hints are there.');
    }
})();
