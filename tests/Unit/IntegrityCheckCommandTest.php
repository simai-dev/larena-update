<?php

declare(strict_types=1);

namespace Larena\UpdateClient\Tests\Unit;

require_once __DIR__ . '/../Support/IntegritySiteKit.php';

use Illuminate\Container\Container;
use Larena\Queue\Data\DispatchRequest;
use Larena\Queue\Runtime\DurableQueueDispatcher;
use Larena\Queue\Runtime\JobTypeRegistry;
use Larena\UpdateClient\Integrity\RecordingIntegrityHistory;
use Larena\UpdateClient\Laravel\Console\IntegrityCheckCommand;
use Larena\UpdateClient\Laravel\Integrity\IntegrityScanJobHandler;
use Larena\UpdateClient\Laravel\Integrity\SiteIntegrity;
use Larena\UpdateClient\Tests\Support\IntegritySiteKit as Site;
use Larena\UpdateClient\Tests\Support\UpdateClientTestKit as Kit;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

// The exit codes of `larena:integrity:check`: the scheduler takes anything but 0 for a failure, so a full check handed to
// the queue with the main files as signed is a success; changed main files are 1, main files not checked 2. Without
// `--queue`, and where there is no queue to hand it to, the code is the check's own.

/** The request larena/queue takes, where that package is not installed beside this one. */
final class QueuedCheck
{
    /** @param array<string, mixed> $payload */
    public function __construct(public string $jobType, public array $payload, public string $idempotencyKey, public string $correlationId)
    {
    }
}

(static function (): void {
    if (!class_exists(DispatchRequest::class)) {
        class_alias(QueuedCheck::class, DispatchRequest::class);
    }
    $run = static function (SiteIntegrity $integrity, array $options, ?object $queue): array {
        // What a console command asks of the application; the framework itself is not among the package's dependencies.
        $app = new class extends Container {
            public function runningUnitTests(): bool
            {
                return true;
            }
        };
        $app->instance(\Illuminate\Contracts\Container\Container::class, $app);
        $app->instance(SiteIntegrity::class, $integrity);
        if ($queue !== null) {
            $app->instance(DurableQueueDispatcher::class, $queue);
            $app->instance(JobTypeRegistry::class, new class () {
                public function has(string $type): bool
                {
                    return $type === IntegrityScanJobHandler::JOB_TYPE;
                }
            });
        }
        $command = new IntegrityCheckCommand();
        $command->setLaravel($app);
        $output = new BufferedOutput();
        $code = $command->run(new ArrayInput($options + ['--json' => true]), $output);

        return [$code, json_decode($output->fetch(), true, 32, JSON_THROW_ON_ERROR)];
    };
    $queue = static fn (bool $works = true): object => new class ($works) {
        public int $jobs = 0;

        public function __construct(private readonly bool $works)
        {
        }

        public function dispatch(object $request): object
        {
            if (!$this->works) {
                throw new \RuntimeException('no queue tables');
            }
            ++$this->jobs;

            return (object) ['jobId' => 'job-' . $this->jobs];
        }
    };
    $site = Site::make('command');
    $bare = Site::make('command-bare', false);
    try {
        $checks = static fn (Site $of): SiteIntegrity => new SiteIntegrity($of->layout, ['release.test' => $of->publicKey], [], new RecordingIntegrityHistory());

        // Handed to the queue: the main files alone decide.
        $jobs = $queue();
        [$code, $answer] = $run($checks($site), ['--queue' => true], $jobs);
        Kit::check($code === 0 && $answer['core']['status'] === 'ok' && $answer['full'] === ['state' => 'queued', 'job' => 'job-1'] && $jobs->jobs === 1,
            'handed to the queue, the main files as signed: 0, got ' . $code . ' ' . json_encode($answer));
        [$code, $answer] = $run($checks($bare), ['--queue' => true], $queue());
        Kit::check($code === 2 && $answer['core']['status'] === 'no_list' && $answer['full']['state'] === 'queued', 'no list to check the main files by: 2, got ' . $code);

        // Run here: the check's own answer, as before.
        [$code, $answer] = $run($checks($site), ['--restart' => true], $queue());
        Kit::check($code === 0 && $answer['full']['result'] === 'unchanged', 'without --queue: 0 for no changes, got ' . $code);
        foreach (['no queue' => null, 'a queue that fails' => $queue(false)] as $what => $none) {
            [$code, $answer] = $run($checks($site), ['--queue' => true, '--restart' => true], $none);
            Kit::check($code === 0 && $answer['full']['result'] === 'unchanged', $what . ': the check ran here, got ' . $code);
        }
        [$code, $answer] = $run($checks($bare), ['--restart' => true], null);
        Kit::check($code === 2, 'without a list: 2, got ' . $code . ' ' . json_encode($answer));

        file_put_contents($site->release . '/public/index.php', "<?php // changed\n");
        [$code, $answer] = $run($checks($site), ['--queue' => true], $queue());
        Kit::check($code === 1 && $answer['core']['status'] === 'changed' && $answer['full']['state'] === 'queued', 'handed to the queue, main files changed: 1, got ' . $code);
        [$code, $answer] = $run($checks($site), ['--restart' => true], $queue());
        Kit::check($code === 1 && $answer['full']['result'] === 'changes_found', 'without --queue: 1 for changes, got ' . $code);
    } finally {
        $site->cleanup();
        $bare->cleanup();
    }
})();
