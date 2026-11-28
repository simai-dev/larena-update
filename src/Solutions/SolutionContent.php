<?php

declare(strict_types=1);

namespace Larena\UpdateClient\Solutions;

/**
 * How a solution's content reaches the site (§14 stage 4, S3): the owners' own boundaries, run from the new release's
 * code ({@see \Larena\UpdateClient\Laravel\ArtisanSolutionContent}: larena/storage's SitePack import command and
 * larena/setting's API behind `larena:solution:settings`). A failure is a RuntimeException with a stable reason code.
 */
interface SolutionContent
{
    /** The storage SitePack: a dry run (the import plan) first, then the import; a plan with errors imports nothing. */
    public function importSitePack(string $releaseDirectory, string $archivePath, string $actor): void;

    /**
     * The solution's settings, only `$keys` (those its packages declare), from the signed `solution.json` in
     * `$solutionDirectory` — the values never travel on a command line.
     *
     * @param list<string> $keys
     */
    public function applySettings(string $releaseDirectory, string $solutionDirectory, array $keys, string $actor): void;
}
