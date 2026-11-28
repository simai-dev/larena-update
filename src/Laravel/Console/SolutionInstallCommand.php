<?php

declare(strict_types=1);

namespace Larena\UpdateClient\Laravel\Console;

use Larena\UpdateClient\Enums\UpdateCycleState;

/**
 * `larena:solution:install <dir|solution.json> --apply --actor=<subject_ref>` (§14 stage 4, S3, matrix 34). The check
 * of `larena:solution:check` runs first (S1–S2); any refusal stops it with nothing written. Without `--apply` it only
 * prints that plan.
 *
 * With `--apply`, in ONE recorded update cycle (the journal «Журнал установок», `larena:update:status`):
 * 1. the site copy (larena/backup: code, database, files) — the rollback point;
 * 2. the packages the site lacks as one batch from the signed package list (copy → new release folder → switch →
 *    health); a solution of installed packages keeps the running release;
 * 3. the storage SitePack: the import plan (dry run) first, then the import, by larena/storage's own command;
 * 4. the settings: only the keys the packages declare, through larena/setting (`larena:solution:settings`);
 * 5. the health check; the journal entry «Решение <id> <version> установлено» (`update.solution.installed`).
 * A failed step rolls back by itself (code back, database and files from the copy) and the answer names the step.
 * An addon the solution brings is taken off larena/licensing's «removed, data kept» list, as `larena:update:packages`.
 */
final class SolutionInstallCommand extends SolutionCommand
{
    protected $signature = 'larena:solution:install
        {path : The solution folder (solution.json, solution.json.sig and its SitePack) or its solution.json}
        {--apply : Install the solution (otherwise only show the plan)}
        {--actor= : Existing active administrator subject_ref (the site copy checks it); required with --apply}
        {--idempotency-key= : Repeat a request safely; generated when omitted}
        {--json : Render a machine-readable result}';

    protected $description = 'Install a signed solution on a clean site in one cycle: copy, packages, SitePack, settings, health, automatic rollback.';

    public function handle(): int
    {
        return $this->respond(function (): array {
            $apply = (bool) $this->option('apply');
            $actor = $apply ? $this->actor() : null;
            $path = (string) $this->argument('path');
            $solutions = $this->solutions();
            if (!$apply || $actor === null) {
                return $this->solutionWords()->withText($solutions->check($path));
            }
            return $this->solutionWords()->withText($solutions->install($path, $actor, trim((string) $this->option('idempotency-key'))));
        }, function (array $payload): array {
            $status = (string) $payload['status'];
            if (!isset($payload['cycle_id'])) {
                $lines = $this->planLines($payload);
                if ($status === 'planned') {
                    $lines[] = $this->text('install_with');
                } elseif (isset($payload['failed_step'])) {
                    $lines[] = $this->text('failed_step', ['step' => $payload['failed_step'], 'reason' => $this->explain((string) ($payload['reason'] ?? '')) ?? (string) ($payload['reason'] ?? '')]);
                }

                return $lines;
            }
            $lines = [];
            if ($status === UpdateCycleState::Completed->value) {
                $lines[] = $this->text('installed', ['solution' => $payload['solution'], 'version' => $payload['version']]);
            } else {
                $lines[] = $this->text('not_installed', ['solution' => $payload['solution'], 'version' => $payload['version']]) . ' ' . self::describeState($status) . '.';
                if (isset($payload['failed_step'])) {
                    $lines[] = $this->text('failed_step', ['step' => $payload['failed_step'], 'reason' => $this->explain((string) ($payload['reason'] ?? '')) ?? (string) ($payload['reason'] ?? '')]);
                } elseif (isset($payload['reason'])) {
                    $lines[] = (string) ($this->explain((string) $payload['reason']) ?? $payload['reason']);
                }
            }
            $lines[] = 'Cycle: ' . $payload['cycle_id'] . '. Details: php artisan larena:update:status';

            return $lines;
        }, ['planned', UpdateCycleState::Completed->value]);
    }
}
