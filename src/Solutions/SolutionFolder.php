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
 */
final class SolutionFolder
{
    public const DIRECTORY = 'storage/app/larena/update/solutions';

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
        $target = self::of($siteRoot, $cycleId);
        $files = [SolutionVerifier::FILE, SolutionVerifier::FILE . '.sig'];
        if ($solution->sitepack !== null) {
            $files[] = $solution->sitepack['ref'];
        }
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
