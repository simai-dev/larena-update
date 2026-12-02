<?php

declare(strict_types=1);

namespace Larena\UpdateClient\Release;

/**
 * A full site copy made before the code is touched: its reference, whether its check passed and how its database was
 * checked (owner 2026-12-02, P-022 variant «В»): `restore`, a trial restore into a separate database; `structure`, by
 * steps, where the host allows no separate database — the update goes on, and the update screen tells the site owner
 * to make a full copy of their own first if they need one.
 */
final readonly class SiteBackupCopy
{
    public const RESTORE = 'restore';

    public const STRUCTURE = 'structure';

    public function __construct(
        public string $ref,
        public bool $restoreVerified,
        public string $verification = self::RESTORE,
    ) {
    }
}
