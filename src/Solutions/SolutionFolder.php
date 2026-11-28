<?php

declare(strict_types=1);

namespace Larena\UpdateClient\Solutions;

use Larena\UpdateClient\Release\ReleaseDirectory;
use RuntimeException;

/**
 * The kept copy of a checked solution (§14 stage 4, S3–S4): `solution.json`, `solution.json.sig` and its SitePack,
 * copied into the site's private update storage (`<site>/storage/app/larena/update/solutions/<cycle id>/`) before the
 * cycle starts. The cycle installs from it ({@see SolutionCandidate}), so a folder changed after the check is never
 * installed, and the rollback reads it again to see that the site is as it was. Only those three files are copied;
 * links are refused.
 *
 * A solution checked in the admin and handed to the queue waits as a staged copy of the same three files
 * (`<site>/storage/app/larena/update/solutions-staged/<token>/`, {@see stage()}): the upload is gone after the request,
 * the queue job installs from the staged copy and removes it.
 */
final class SolutionFolder
{
    public const DIRECTORY = 'storage/app/larena/update/solutions';

    public const STAGED = 'storage/app/larena/update/solutions-staged';

    public static function of(string $siteRoot, string $cycleId): string
    {
        if (preg_match('/\A[a-f0-9]{32}\z/D', $cycleId) !== 1) {
            throw new RuntimeException('solution_folder_invalid');
        }

        return ReleaseDirectory::site($siteRoot) . '/' . self::DIRECTORY . '/' . $cycleId;
    }

    /** Copies the checked solution's files from `$source` (the folder it was checked in) and returns the copy. */
    public static function keep(VerifiedSolution $solution, string $source, string $siteRoot, string $cycleId): string
    {
        return self::copy(self::files($solution->sitepack['ref'] ?? null), $source, self::of($siteRoot, $cycleId));
    }

    /** The staged copy `$token` (32 hex) of a solution checked in the admin and waiting in the queue. */
    public static function staged(string $siteRoot, string $token): string
    {
        if (preg_match('/\A[a-f0-9]{32}\z/D', $token) !== 1) {
            throw new RuntimeException('solution_staged_unknown');
        }

        return ReleaseDirectory::site($siteRoot) . '/' . self::STAGED . '/' . $token;
    }

    /**
     * Copies a checked solution's files from `$source` (`solution.json`, its signature and the SitePack `$sitepackRef`
     * the check named) into a new staged copy and returns its token.
     */
    public static function stage(string $source, ?string $sitepackRef, string $siteRoot): string
    {
        $token = bin2hex(random_bytes(16));
        self::copy(self::files($sitepackRef), $source, self::staged($siteRoot, $token));

        return $token;
    }

    /** Removes a staged copy (the job that used it ended); staged copies older than `$olderThanSeconds` too. */
    public static function unstage(string $siteRoot, ?string $token, int $olderThanSeconds = 7 * 86400): void
    {
        if ($token !== null && preg_match('/\A[a-f0-9]{32}\z/D', $token) === 1) {
            ReleaseDirectory::remove(self::staged($siteRoot, $token));
        }
        $root = ReleaseDirectory::site($siteRoot) . '/' . self::STAGED;
        foreach (is_dir($root) && !is_link($root) ? (scandir($root) ?: []) : [] as $entry) {
            $path = $root . '/' . $entry;
            if (preg_match('/\A[a-f0-9]{32}(\.partial)?\z/D', $entry) === 1 && !is_link($path) && is_dir($path) && (int) @filemtime($path) < time() - $olderThanSeconds) {
                ReleaseDirectory::remove($path);
            }
        }
    }

    /** @return list<string> */
    private static function files(?string $sitepackRef): array
    {
        $files = [SolutionVerifier::FILE, SolutionVerifier::FILE . '.sig'];
        if ($sitepackRef !== null) {
            if ($sitepackRef === '' || $sitepackRef !== basename($sitepackRef) || in_array($sitepackRef, ['.', '..'], true)) {
                throw new RuntimeException('solution_folder_write_failed');
            }
            $files[] = $sitepackRef;
        }

        return $files;
    }

    /** @param list<string> $files */
    private static function copy(array $files, string $source, string $target): string
    {
        $partial = $target . '.partial';
        ReleaseDirectory::remove($partial);
        if (!is_dir(dirname($target)) && !mkdir(dirname($target), 0700, true)) {
            throw new RuntimeException('solution_folder_write_failed');
        }
        if (!mkdir($partial, 0700)) {
            throw new RuntimeException('solution_folder_write_failed');
        }
        foreach ($files as $file) {
            $from = rtrim($source, '/') . '/' . $file;
            if (is_link($from) || !is_file($from) || !copy($from, $partial . '/' . $file)) {
                ReleaseDirectory::remove($partial);
                throw new RuntimeException('solution_folder_write_failed');
            }
        }
        ReleaseDirectory::remove($target);
        if (!rename($partial, $target)) {
            ReleaseDirectory::remove($partial);
            throw new RuntimeException('solution_folder_write_failed');
        }

        return $target;
    }
}
