<?php

declare(strict_types=1);

namespace Larena\UpdateClient\Laravel;

use JsonException;
use Larena\UpdateClient\Solutions\SolutionContent;
use RuntimeException;

/**
 * A solution's content through its owners' own boundaries, each as `php <new release>/artisan …` (the code the solution
 * installs, before `current` moves), the same process boundary the cycle keeps with larena/backup:
 *
 * - SitePack: larena/storage's `larena:storage:sitepack:import <archive> --scope=<scope> --actor=<actor>
 *   --publication=keep`, first with `--plan-only` (the dry run: a plan with errors imports nothing and fails
 *   `solution_sitepack_plan_failed`), then with `--sync` (the import in that process; its run must end `done`, else
 *   `solution_sitepack_failed`). The strict restore: a site in use is refused by storage itself.
 * - settings: `larena:solution:settings <kept solution folder> --key=… --actor=<actor> --json` of larena/update in the
 *   new release, which verifies the signed solution again and writes the named keys through larena/setting's
 *   `ScopedSettings` (the code it answers — also when it exits non-zero, {@see ArtisanCommandFailed} — else
 *   `solution_settings_failed`).
 *
 * Only paths, keys and the actor go on a command line; values stay in the signed file.
 */
final readonly class ArtisanSolutionContent implements SolutionContent
{
    public function __construct(
        private ArtisanRunner $artisan,
        private string $scope = 'site:main',
        private ?int $timeoutSeconds = null,
    ) {
        // A storage scope ref as larena/storage takes it: `site:main` (the site's own scope) or a `scope:…` ref.
        if (preg_match('/\A(scope|site):[a-z0-9][a-z0-9._:-]{0,190}\z/D', $this->scope) !== 1) {
            throw new RuntimeException('solution_scope_invalid');
        }
    }

    public function importSitePack(string $releaseDirectory, string $archivePath, string $actor): void
    {
        $arguments = ['larena:storage:sitepack:import', $archivePath, '--scope=' . $this->scope, '--actor=' . $actor, '--publication=keep'];
        // A command that ends non-zero with its own reason (storage_sitepack_import_denied, …): that reason is the answer.
        try {
            $plan = self::json($this->artisan->run($releaseDirectory, [...$arguments, '--plan-only'], 'solution_sitepack_plan_failed', $this->timeoutSeconds));
        } catch (ArtisanCommandFailed $failed) {
            throw new RuntimeException($failed->answered ?? $failed->getMessage());
        }
        if (!is_string($plan['plan_digest'] ?? null)) {
            throw new RuntimeException('solution_sitepack_plan_failed');
        }
        try {
            $run = self::json($this->artisan->run($releaseDirectory, [...$arguments, '--sync'], 'solution_sitepack_failed', $this->timeoutSeconds));
        } catch (ArtisanCommandFailed $failed) {
            throw new RuntimeException($failed->answered ?? $failed->getMessage());
        }
        if (($run['state'] ?? null) !== 'done') {
            throw new RuntimeException('solution_sitepack_failed');
        }
    }

    public function applySettings(string $releaseDirectory, string $solutionDirectory, array $keys, string $actor): void
    {
        $arguments = ['larena:solution:settings', $solutionDirectory];
        foreach ($keys as $key) {
            $arguments[] = '--key=' . $key;
        }
        try {
            $answer = self::json($this->artisan->run($releaseDirectory, [...$arguments, '--actor=' . $actor, '--json'], 'solution_settings_failed', $this->timeoutSeconds));
        } catch (ArtisanCommandFailed $failed) {
            // The command ends non-zero when it writes nothing: its own reason (solution_setting_refused, …) is the answer.
            throw new RuntimeException($failed->answered ?? $failed->getMessage());
        }
        if (($answer['status'] ?? null) !== 'written') {
            $reason = is_string($answer['reason'] ?? null) && preg_match('/\A[a-z][a-z0-9_.-]{0,99}\z/D', $answer['reason']) === 1 ? $answer['reason'] : 'solution_settings_failed';
            throw new RuntimeException($reason);
        }
    }

    /** @return array<string,mixed> the last JSON object line of a command's output, or [] */
    private static function json(string $output): array
    {
        $lines = array_reverse(preg_split('/\R/', trim($output)) ?: []);
        foreach ($lines as $line) {
            $line = trim($line);
            if (!str_starts_with($line, '{')) {
                continue;
            }
            try {
                $decoded = json_decode($line, true, 32, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                continue;
            }
            if (is_array($decoded)) {
                return $decoded;
            }
        }
        $start = strpos($output, '{');
        if ($start !== false) {
            try {
                $decoded = json_decode(substr($output, $start), true, 32, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                return [];
            }

            return is_array($decoded) ? $decoded : [];
        }

        return [];
    }
}
