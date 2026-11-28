<?php

declare(strict_types=1);

namespace Larena\UpdateClient\Release;

/**
 * A {@see CycleCandidate} that also brings content to the site: a solution (§14 stage 4, S3). The cycle runs it with
 * {@see ReleaseUpdateCycle::SOLUTION_STEPS}: after the migrations, presets and caches of the new release and before
 * `current` moves, «sitepack» ({@see importSitePack()}) and then «settings» ({@see applySettings()}). Both run the new
 * release's code (`$releaseDirectory`) and change the database; a RuntimeException with a stable reason code fails
 * the step, and the cycle rolls back as for a failed migration (code, then database and files from the copy).
 */
interface CycleContent
{
    public function importSitePack(string $siteRoot, string $releaseDirectory, PreparedRelease $prepared): void;

    public function applySettings(string $siteRoot, string $releaseDirectory, PreparedRelease $prepared): void;
}
