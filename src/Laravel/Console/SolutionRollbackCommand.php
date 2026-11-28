<?php

declare(strict_types=1);

namespace Larena\UpdateClient\Laravel\Console;

use Larena\UpdateClient\Enums\UpdateCycleState;

/**
 * `larena:solution:rollback <id> --apply --actor=<subject_ref>` (§14 stage 4, S4, matrix 36): the site back to the copy
 * its install took — the code (`current` back to the release before it), the database and the files (larena/backup's
 * restore over the site), through the same path as `larena:update:rollback` (`ReleaseUpdateCycle::rollback()`).
 * Records made after the install are lost; that is said before. Without `--apply` it only says what would happen.
 *
 * Refused: no installed solution with that id (`solution_not_installed`), its copy is gone (`solution_backup_missing`),
 * and the cycle's own refusals (`update_rollback_current_differs` after a later update, `update_cycle_already_running`).
 * After the rollback the site is checked once more («сверка»): the release before the install runs again and the
 * place the solution's SitePack filled is empty again — `unchanged`, otherwise `differs` with what is left.
 */
final class SolutionRollbackCommand extends SolutionCommand
{
    protected $signature = 'larena:solution:rollback
        {id : The installed solution}
        {--apply : Take it back (otherwise only show what would happen)}
        {--actor= : Existing active administrator subject_ref (the restore checks it); required with --apply}
        {--json : Render a machine-readable result}';

    protected $description = 'Take an installed solution back: the code, the database and the files from the copy its install took.';

    public function handle(): int
    {
        return $this->respond(function (): array {
            $apply = (bool) $this->option('apply');
            $actor = $apply ? $this->actor() : null;

            return $this->solutions()->rollback(trim((string) $this->argument('id')), $actor);
        }, function (array $payload): array {
            $status = (string) $payload['status'];
            if ($status === 'refused') {
                return [$this->text('rollback_refused', ['solution' => $payload['solution']]) . ' ' . ($this->explain((string) $payload['reason']) ?? $payload['reason'])];
            }
            if ($status === 'planned') {
                return [
                    $this->text('rollback_plan', ['solution' => $payload['solution'], 'version' => $payload['version'], 'from' => $payload['from'] ?? '?', 'to' => $payload['to'] ?? '?']),
                    $this->text('rollback_loses'),
                    $this->text('rollback_with', ['solution' => $payload['solution']]),
                ];
            }
            if ($status === UpdateCycleState::RolledBack->value) {
                return [
                    $this->text('rolled_back', ['solution' => $payload['solution'], 'version' => $payload['version']]),
                    $this->text('reconcile_' . (($payload['reconcile'] ?? null) === 'unchanged' ? 'unchanged' : 'differs'),
                        ['left' => implode(', ', (array) ($payload['reconcile_left'] ?? []))]),
                ];
            }

            return [$this->text('rollback_failed', ['solution' => $payload['solution']]) . ' ' . self::describeState($status) . '.'
                . (isset($payload['reason']) ? ' ' . ($this->explain((string) $payload['reason']) ?? $payload['reason']) : '')];
        }, ['planned', UpdateCycleState::RolledBack->value]);
    }
}
