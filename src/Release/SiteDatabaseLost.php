<?php

declare(strict_types=1);

namespace Larena\UpdateClient\Release;

use RuntimeException;

/**
 * The database of the site is whole in neither way: the copy did not go in, nor did the database kept before the
 * restore. The site stays in maintenance mode, and a person loads one of the two copies by hand, so the failure says
 * where both stand and when they were made. It is always the outcome of the operation: the history of updates lives in
 * that same database, so what is saved there may never be read.
 */
final class SiteDatabaseLost extends RuntimeException
{
    public const REASON = 'backup_restore_rollback_failed';

    /** @var list<string> */
    public const FACTS = ['copy_path', 'copy_created_at', 'before_restore_path', 'before_restore_created_at'];

    /** @param array<string, string> $copies {@see FACTS} */
    public function __construct(public readonly array $copies)
    {
        parent::__construct(self::REASON);
    }
}
