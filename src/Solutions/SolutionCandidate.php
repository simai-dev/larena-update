<?php

declare(strict_types=1);

namespace Larena\UpdateClient\Solutions;

use Larena\UpdateClient\Release\CycleCandidate;
use Larena\UpdateClient\Release\CycleContent;
use Larena\UpdateClient\Release\PreparedRelease;
use RuntimeException;
use Throwable;

/**
 * A checked solution as one cycle of {@see \Larena\UpdateClient\Release\ReleaseUpdateCycle} (§14 stage 4, S3, matrix
 * 34): one copy of the site (the rollback point: code, database, files), its packages as one batch
 * ({@see \Larena\UpdateClient\Packages\PackageBatchCandidate}: copy → new release folder → switch → health), its
 * storage SitePack (dry run, then import) and its settings (the declared keys only) from the new release's code, the
 * health check, and on any failure the automatic rollback naming the step.
 *
 * It installs from the kept copy of the solution folder ({@see SolutionFolder}), never from the folder the person
 * gave: {@see prepare()} verifies that copy again (signature by a release key, shape, product range, SitePack
 * checksum, no secret) and requires the very solution the check planned (`solution_changed` otherwise), and every
 * setting key must be one its packages declare (`solution_setting_undeclared`). A solution whose packages are all
 * installed keeps the running release: only its content changes.
 */
final readonly class SolutionCandidate implements CycleCandidate, CycleContent
{
    /** @param list<string> $declared the setting keys the solution's packages declare (the check's plan) */
    public function __construct(
        private SolutionVerifier $verifier,
        private string $directory,
        private string $sha256,
        private ?CycleCandidate $packages,
        private SolutionContent $content,
        private string $actor,
        private array $declared,
    ) {
    }

    public function diskBytes(string $siteRoot): int
    {
        $sitepack = 0;
        foreach (glob(rtrim($this->directory, '/') . '/*') ?: [] as $file) {
            $sitepack += is_file($file) && !is_link($file) ? (int) filesize($file) : 0;
        }

        return ($this->packages?->diskBytes($siteRoot) ?? 1) + $sitepack;
    }

    public function prepare(string $siteRoot, string $from, string $fromVersion): PreparedRelease
    {
        [$bytes, $signature, $directory] = SolutionVerifier::files($this->directory);
        $solution = $this->verifier->verify($bytes, $signature, $fromVersion, $directory);
        if (!hash_equals($this->sha256, $solution->sha256)) {
            throw new RuntimeException('solution_changed');
        }
        $keys = array_keys($solution->settings);
        $undeclared = array_values(array_diff($keys, $this->declared));
        if ($undeclared !== []) {
            throw SolutionRefused::one('solution_setting_undeclared', $undeclared[0], 'no package of the solution declares it');
        }
        $packages = $this->packages?->prepare($siteRoot, $from, $fromVersion);
        $names = implode(',', array_map(static fn (array $package): string => $package['name'], $solution->packages));
        if (strlen($names) > 160) {
            $names = count($solution->packages) . ' packages, sha256:' . substr(hash('sha256', $names), 0, 16);
        }

        return new PreparedRelease(
            $packages?->releaseId ?? $from,
            $packages?->backwardIncompatibleMigrations ?? false,
            [
                'kind' => 'solution',
                'solution' => $solution->id,
                'solution_version' => $solution->version,
                'solution_sha256' => $solution->sha256,
                'packages' => $names,
                'installed_packages' => is_string($packages?->facts['packages'] ?? null) ? $packages->facts['packages'] : '',
                'sitepack' => $solution->sitepack['ref'] ?? '',
                'settings' => count($keys),
            ],
            new PreparedSolution($solution, $packages, $keys),
        );
    }

    public function lay(string $siteRoot, PreparedRelease $prepared): void
    {
        $subject = self::subject($prepared);
        if ($subject->packages !== null) {
            ($this->packages ?? throw new RuntimeException('update_release_invalid'))->lay($siteRoot, $subject->packages);
        }
    }

    public function importSitePack(string $siteRoot, string $releaseDirectory, PreparedRelease $prepared): void
    {
        $solution = self::subject($prepared)->solution;
        if ($solution->sitepack === null) {
            return;
        }
        $this->guard(fn () => $this->content->importSitePack($releaseDirectory, $solution->sitepack['path'], $this->actor), 'solution_sitepack_failed');
    }

    public function applySettings(string $siteRoot, string $releaseDirectory, PreparedRelease $prepared): void
    {
        $subject = self::subject($prepared);
        if ($subject->keys === []) {
            return;
        }
        $this->guard(fn () => $this->content->applySettings($releaseDirectory, rtrim($this->directory, '/'), $subject->keys, $this->actor), 'solution_settings_failed');
    }

    private function guard(\Closure $step, string $fallback): void
    {
        try {
            $step();
        } catch (Throwable $exception) {
            $code = $exception->getMessage();
            throw new RuntimeException($exception instanceof RuntimeException && preg_match('/\A[a-z][a-z0-9_.-]{0,99}\z/D', $code) === 1 ? $code : $fallback);
        }
    }

    private static function subject(PreparedRelease $prepared): PreparedSolution
    {
        return $prepared->subject instanceof PreparedSolution ? $prepared->subject : throw new RuntimeException('update_release_invalid');
    }
}
