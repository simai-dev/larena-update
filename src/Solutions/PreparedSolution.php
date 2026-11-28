<?php

declare(strict_types=1);

namespace Larena\UpdateClient\Solutions;

use Larena\UpdateClient\Release\PreparedRelease;

/** A solution checked again by its cycle ({@see SolutionCandidate::prepare()}), with the batch of its packages if any. */
final readonly class PreparedSolution
{
    /** @param list<string> $keys the setting keys it writes */
    public function __construct(
        public VerifiedSolution $solution,
        public ?PreparedRelease $packages,
        public array $keys,
    ) {
    }
}
