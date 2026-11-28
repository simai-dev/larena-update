<?php

declare(strict_types=1);

namespace Larena\UpdateClient\Laravel\Admin;

use Closure;
use DateTimeImmutable;
use Larena\UpdateClient\Laravel\ReleaseInstall;
use Larena\UpdateClient\Laravel\SolutionWords;
use Larena\UpdateClient\Solutions\SolutionFolder;
use Larena\UpdateClient\Solutions\SolutionOperations;
use Throwable;

/**
 * «Лицензия и обновления» → «Решения» of the admin (§14 stage 4), over the same code as `larena:solution:*`
 * ({@see SolutionOperations}):
 *
 * - the installed solutions, from the update journal;
 * - «Проверить»: the check of an unpacked solution folder (the plan, or every refusal in plain words); a solution that
 *   may go is kept as a staged copy ({@see SolutionFolder::stage()}) the page names by its token — the upload itself is
 *   gone after the request;
 * - «Установить» and «Откатить»: handed to the queue as `update.solution.install` / `update.solution.rollback` with an
 *   idempotency key, never run in the web request (both take a site copy or restore one); the job runs exactly the
 *   console's install or rollback ({@see run()}) and its end — the state, the reason, the cycle the journal names — is
 *   kept for the page (`storage/app/larena/update/solution-jobs.json`). Without a queue nothing is installed from the
 *   page.
 *
 * Reason codes only: never a key, a path of the server or an exception text.
 */
final readonly class SolutionAdminService
{
    public const string INSTALL_JOB = 'update.solution.install';

    public const string ROLLBACK_JOB = 'update.solution.rollback';

    private const KEPT_JOBS = 20;

    /**
     * @param Closure(): SolutionOperations                            $solutions
     * @param Closure(): string                                        $siteRoot
     * @param (Closure(string, array<string,string>, string): string)|null $dispatch job type, payload, idempotency key → job id; null: no queue
     */
    public function __construct(
        private Closure $solutions,
        private Closure $siteRoot,
        private string $statePath,
        private ?Closure $dispatch = null,
        private ?SolutionWords $words = null,
    ) {
    }

    /**
     * @return array{installed: list<array<string,mixed>>, installed_reason: ?string, jobs: list<array<string,mixed>>, queue: bool, busy: bool}
     */
    public function overview(): array
    {
        $installed = [];
        $reason = null;
        try {
            $installed = ($this->solutions)()->installed();
        } catch (Throwable $exception) {
            $reason = ReleaseInstall::reason($exception);
        }
        $jobs = $this->jobs();

        return [
            'installed' => $installed,
            'installed_reason' => $reason,
            'jobs' => $jobs,
            'queue' => $this->dispatch !== null,
            'busy' => $this->busy($jobs),
        ];
    }

    /**
     * «Проверить»: the check of the solution folder `$directory` (read only). A solution that may go is staged: the
     * answer's `staged` token is what «Установить» sends back.
     *
     * @return array<string,mixed> `status` `planned` (with `staged`), `refused` (each refusal with its `text`) or `failed`
     */
    public function check(string $directory): array
    {
        try {
            $payload = ($this->solutions)()->check($directory);
        } catch (Throwable $exception) {
            return ['status' => 'failed', 'reason' => ReleaseInstall::reason($exception)];
        }
        if (($payload['status'] ?? null) !== 'planned') {
            return $this->words()->withText($payload);
        }
        try {
            $root = ($this->siteRoot)();
            SolutionFolder::unstage($root, null);
            $sitepack = is_array($payload['sitepack'] ?? null) && is_string($payload['sitepack']['ref'] ?? null) ? $payload['sitepack']['ref'] : null;
            $payload['staged'] = SolutionFolder::stage($directory, $sitepack, $root);
        } catch (Throwable $exception) {
            return ['status' => 'failed', 'reason' => ReleaseInstall::reason($exception)];
        }

        return $payload;
    }

    /**
     * «Установить»: the staged solution `$staged` (the token of {@see check()}), checked again, to the queue.
     *
     * @return array{done: bool, reason: string, job?: string, key?: string, refusals?: list<array<string,mixed>>}
     */
    public function queueInstall(string $staged, string $actor): array
    {
        if (!self::validActor($actor)) {
            return ['done' => false, 'reason' => 'update_actor_required'];
        }
        try {
            $directory = SolutionFolder::staged(($this->siteRoot)(), $staged);
        } catch (Throwable) {
            return ['done' => false, 'reason' => 'solution_staged_unknown'];
        }
        if (is_link($directory) || !is_dir($directory)) {
            return ['done' => false, 'reason' => 'solution_staged_unknown'];
        }
        if ($this->busy($this->jobs())) {
            return ['done' => false, 'reason' => 'solution_already_queued'];
        }
        // The site may have changed since the check: what the job would refuse is refused here, before the queue.
        try {
            $checked = $this->words()->withText(($this->solutions)()->check($directory));
        } catch (Throwable $exception) {
            return ['done' => false, 'reason' => ReleaseInstall::reason($exception)];
        }
        if (($checked['status'] ?? null) !== 'planned') {
            return ['done' => false, 'reason' => (string) ($checked['reason'] ?? 'update_operation_failed')]
                + (is_array($checked['refusals'] ?? null) ? ['refusals' => $checked['refusals']] : []);
        }
        if ($this->dispatch === null) {
            return ['done' => false, 'reason' => 'update_queue_unavailable'];
        }
        $key = 'solution:' . substr((string) $checked['solution'], 0, 60) . ':' . $checked['version'] . ':' . bin2hex(random_bytes(8));

        return $this->queue(self::INSTALL_JOB, ['staged' => $staged, 'actor' => $actor, 'idempotency_key' => $key], $key,
            ['solution' => (string) $checked['solution'], 'version' => (string) $checked['version']]);
    }

    /**
     * «Откатить»: the rollback of installed solution `$id` to the queue (refused here when it would be refused there).
     *
     * @return array{done: bool, reason: string, job?: string, key?: string}
     */
    public function queueRollback(string $id, string $actor): array
    {
        if (!self::validActor($actor)) {
            return ['done' => false, 'reason' => 'update_actor_required'];
        }
        try {
            $plan = ($this->solutions)()->rollback($id, null);
        } catch (Throwable $exception) {
            return ['done' => false, 'reason' => ReleaseInstall::reason($exception)];
        }
        if (($plan['status'] ?? null) !== 'planned') {
            return ['done' => false, 'reason' => (string) ($plan['reason'] ?? 'update_operation_failed')];
        }
        if ($this->busy($this->jobs())) {
            return ['done' => false, 'reason' => 'solution_already_queued'];
        }
        if ($this->dispatch === null) {
            return ['done' => false, 'reason' => 'update_queue_unavailable'];
        }
        $key = 'solution-rollback:' . substr((string) $plan['solution'], 0, 60) . ':' . $plan['version'] . ':' . bin2hex(random_bytes(8));

        return $this->queue(self::ROLLBACK_JOB, ['solution' => (string) $plan['solution'], 'actor' => $actor, 'idempotency_key' => $key], $key,
            ['solution' => (string) $plan['solution'], 'version' => (string) $plan['version']]);
    }

    /**
     * The queue job: exactly the console's install (from the staged copy, removed afterwards) or rollback; its end is
     * kept for the page.
     *
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    public function run(string $type, array $payload): array
    {
        $actor = is_string($payload['actor'] ?? null) ? $payload['actor'] : '';
        $key = is_string($payload['idempotency_key'] ?? null) ? $payload['idempotency_key'] : '';
        $staged = is_string($payload['staged'] ?? null) ? $payload['staged'] : null;
        try {
            if (!self::validActor($actor)) {
                $result = ['status' => 'failed', 'reason' => 'update_actor_required'];
            } elseif ($type === self::INSTALL_JOB) {
                $directory = SolutionFolder::staged(($this->siteRoot)(), (string) $staged);
                $result = is_link($directory) || !is_dir($directory)
                    ? ['status' => 'failed', 'reason' => 'solution_staged_unknown']
                    : ($this->solutions)()->install($directory, $actor, $key);
            } elseif ($type === self::ROLLBACK_JOB) {
                $result = ($this->solutions)()->rollback(is_string($payload['solution'] ?? null) ? $payload['solution'] : '', $actor);
            } else {
                $result = ['status' => 'failed', 'reason' => 'update_operation_failed'];
            }
        } catch (Throwable $exception) {
            $result = ['status' => 'failed', 'reason' => ReleaseInstall::reason($exception)];
        } finally {
            if ($type === self::INSTALL_JOB) {
                try {
                    SolutionFolder::unstage(($this->siteRoot)(), $staged);
                } catch (Throwable) {
                    // A staged copy left behind goes with the next check (older than a week).
                }
            }
        }
        $this->finished($key, $result);

        return $result;
    }

    /** Whether a job's end is a success: the install completed, the rollback took the site back. */
    public static function succeeded(array $result): bool
    {
        return in_array($result['status'] ?? null, ['completed', 'rolled_back'], true);
    }

    /**
     * @param array<string,string> $payload
     * @param array{solution: string, version: string} $subject
     * @return array{done: bool, reason: string, job?: string, key?: string}
     */
    private function queue(string $type, array $payload, string $key, array $subject): array
    {
        try {
            $job = ($this->dispatch ?? throw new \RuntimeException('update_queue_unavailable'))($type, $payload, $key);
        } catch (Throwable) {
            return ['done' => false, 'reason' => 'update_queue_unavailable'];
        }
        $jobs = $this->jobs();
        array_unshift($jobs, $subject + [
            'operation' => $type === self::INSTALL_JOB ? 'install' : 'rollback',
            'key' => $key,
            'job' => $job,
            'actor' => $payload['actor'],
            'state' => 'queued',
            'queued_at' => gmdate(DATE_ATOM),
        ]);
        $this->keep($jobs);

        return ['done' => true, 'reason' => 'solution_queued', 'job' => $job, 'key' => $key];
    }

    /** @param array<string,mixed> $result */
    private function finished(string $key, array $result): void
    {
        $jobs = $this->jobs();
        foreach ($jobs as $index => $job) {
            if (($job['key'] ?? null) === $key) {
                $jobs[$index] = array_filter([
                    'state' => (string) ($result['status'] ?? 'failed'),
                    'reason' => isset($result['reason']) ? (string) $result['reason'] : null,
                    'failed_step' => isset($result['failed_step']) ? (string) $result['failed_step'] : null,
                    'cycle_id' => isset($result['cycle_id']) ? (string) $result['cycle_id'] : null,
                    'reconcile' => isset($result['reconcile']) ? (string) $result['reconcile'] : null,
                    'finished_at' => gmdate(DATE_ATOM),
                ], static fn (mixed $value): bool => $value !== null) + array_diff_key($job, ['reason' => true, 'failed_step' => true]);
                $this->keep($jobs);

                return;
            }
        }
    }

    /** @param list<array<string,mixed>> $jobs */
    private function busy(array $jobs): bool
    {
        foreach ($jobs as $job) {
            // A job queued more than a day ago and never ended does not hold the page for ever.
            $at = is_string($job['queued_at'] ?? null) ? DateTimeImmutable::createFromFormat(DATE_ATOM, $job['queued_at']) : false;
            if (($job['state'] ?? null) === 'queued' && $at !== false && $at > (new DateTimeImmutable())->modify('-1 day')) {
                return true;
            }
        }

        return false;
    }

    private function words(): SolutionWords
    {
        return $this->words ?? new SolutionWords(null);
    }

    private static function validActor(string $actor): bool
    {
        return preg_match('/\A[a-z][a-z0-9_-]*:[A-Za-z0-9][A-Za-z0-9:._-]{0,191}\z/D', $actor) === 1;
    }

    /** @return list<array<string,mixed>> newest first */
    private function jobs(): array
    {
        if (is_link($this->statePath) || !is_file($this->statePath)) {
            return [];
        }
        $data = json_decode((string) @file_get_contents($this->statePath, false, null, 0, 262144), true, 8);
        if (!is_array($data) || ($data['schema'] ?? null) !== 'larena.update-solution-jobs' || !is_array($data['jobs'] ?? null)) {
            return [];
        }

        return array_values(array_filter($data['jobs'], static fn (mixed $job): bool => is_array($job) && is_string($job['key'] ?? null)));
    }

    /** @param list<array<string,mixed>> $jobs */
    private function keep(array $jobs): void
    {
        $directory = dirname($this->statePath);
        if ((!is_dir($directory) && !@mkdir($directory, 0750, true) && !is_dir($directory)) || is_link($this->statePath)) {
            return;
        }
        $json = json_encode(['schema' => 'larena.update-solution-jobs', 'jobs' => array_slice($jobs, 0, self::KEPT_JOBS)],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        $temporary = $directory . '/.solution-jobs-' . bin2hex(random_bytes(6)) . '.tmp';
        if ($json === false || @file_put_contents($temporary, $json, LOCK_EX) !== strlen($json) || !@rename($temporary, $this->statePath)) {
            @unlink($temporary);
        }
    }
}
