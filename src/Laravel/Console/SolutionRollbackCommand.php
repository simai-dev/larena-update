<?php

declare(strict_types=1);

namespace Larena\UpdateClient\Laravel\Console;

use Larena\UpdateClient\Enums\UpdateCycleState;
use Larena\UpdateClient\Laravel\SiteUpdateClient;
use Larena\UpdateClient\Release\ReleasePointer;
use Larena\UpdateClient\Solutions\InstalledSolutions;
use Larena\UpdateClient\Solutions\SolutionFolder;
use Larena\UpdateClient\Solutions\SolutionVerifier;
use RuntimeException;
use Throwable;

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

    public function handle(SiteUpdateClient $client): int
    {
        return $this->respond(function () use ($client): array {
            $apply = (bool) $this->option('apply');
            $actor = $apply ? $this->actor() : null;
            $id = trim((string) $this->argument('id'));
            $store = $client->store();
            $solution = InstalledSolutions::find($store->latest(100), $id);
            if ($solution === null) {
                return ['status' => 'refused', 'reason' => 'solution_not_installed', 'solution' => $id];
            }
            $payload = ['solution' => $solution['id'], 'version' => $solution['version'], 'cycle_id' => $solution['cycle_id'],
                'installed_at' => $solution['installed_at'], 'installed_by' => $solution['actor'], 'from' => $solution['to'], 'to' => $solution['from']];
            if ($solution['backup_ref'] === null) {
                return ['status' => 'refused', 'reason' => 'solution_backup_missing'] + $payload;
            }
            if (!$apply || $actor === null) {
                return ['status' => 'planned', 'warnings' => ['records_after_update_lost']] + $payload;
            }
            if (!$client->backupExists($actor, $solution['backup_ref'])) {
                return ['status' => 'refused', 'reason' => 'solution_backup_missing'] + $payload;
            }
            $outcome = $client->cycle($actor)->rollback($solution['cycle_id'], $solution['revision'], true);
            $result = ['status' => $outcome->snapshot->state->value, 'warnings' => $outcome->warnings] + self::cycle($outcome->snapshot) + $payload;
            if ($outcome->snapshot->state === UpdateCycleState::RolledBack) {
                $result += $this->reconcile($client, $solution['cycle_id'], (string) $solution['from']);
            }

            return $result;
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

    /**
     * «Сверка» after the rollback: the release before the install runs, and the place the kept solution's SitePack
     * filled holds none of the site's own records again.
     *
     * @return array{reconcile: string, reconcile_left: list<string>}
     */
    private function reconcile(SiteUpdateClient $client, string $cycleId, string $before): array
    {
        $left = [];
        if ((new ReleasePointer($client->siteRoot()))->current() !== $before) {
            $left[] = 'release';
        }
        try {
            [$bytes, $signature, $directory] = SolutionVerifier::files(SolutionFolder::of($client->siteRoot(), $cycleId));
            $kept = (new SolutionVerifier($client->verifier()))->verify($bytes, $signature, $client->installedVersion(), $directory);
            if ($kept->sitepack !== null) {
                foreach ($this->siteContent()->blockers($kept->sitepack['path']) as $blocker) {
                    $left[] = $blocker['label'] . ': ' . $blocker['records'];
                }
            }
        } catch (Throwable $exception) {
            $left[] = $exception instanceof RuntimeException && preg_match('/\A[a-z][a-z0-9_.-]{0,99}\z/D', $exception->getMessage()) === 1
                ? $exception->getMessage() : 'solution_reconcile_failed';
        }

        return ['reconcile' => $left === [] ? 'unchanged' : 'differs', 'reconcile_left' => $left];
    }
}
