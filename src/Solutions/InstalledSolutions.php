<?php

declare(strict_types=1);

namespace Larena\UpdateClient\Solutions;

use Larena\UpdateClient\Data\UpdateCycleSnapshot;
use Larena\UpdateClient\Enums\UpdateCycleState;

/**
 * The solutions installed on the site, read from the update journal (the cycles in `update_cycles`): a solution cycle
 * (`update.plan.solution`) that completed and was not rolled back. Its correlation reference names the solution
 * (`solution:<id>:<version>:<16 hex of its sha256>`); the newest cycle of an id wins.
 */
final class InstalledSolutions
{
    public const PLAN = 'update.plan.solution';

    /** `solution:<id>:<version>:<16 hex>` for the request of a solution cycle. */
    public static function reference(VerifiedSolution $solution): string
    {
        return 'solution:' . $solution->id . ':' . $solution->version . ':' . substr($solution->sha256, 0, 16);
    }

    /** @return array{id: string, version: string}|null the solution a cycle installs, or null for another cycle */
    public static function named(UpdateCycleSnapshot $cycle): ?array
    {
        if ($cycle->request->planKey !== self::PLAN
            || preg_match('/\Asolution:([a-z0-9][a-z0-9._-]{0,99}):(\d{1,6}\.\d{1,6}\.\d{1,8}):[a-f0-9]{16}\z/D', $cycle->request->correlationRef, $match) !== 1) {
            return null;
        }

        return ['id' => $match[1], 'version' => $match[2]];
    }

    /**
     * @param list<array{snapshot: UpdateCycleSnapshot, updated_at: string}> $cycles newest first (the store's `latest()`)
     * @return list<array{id: string, version: string, installed_at: string, actor: string, cycle_id: string, revision: int, from: ?string, to: ?string, backup_ref: ?string}>
     */
    public static function from(array $cycles): array
    {
        $installed = [];
        $seen = [];
        foreach ($cycles as $row) {
            $cycle = $row['snapshot'];
            $named = self::named($cycle);
            if ($named === null || isset($seen[$named['id']])) {
                continue;
            }
            if ($cycle->state === UpdateCycleState::RolledBack) {
                $seen[$named['id']] = true;
                continue;
            }
            if ($cycle->state !== UpdateCycleState::Completed) {
                continue;
            }
            $seen[$named['id']] = true;
            $installed[] = $named + [
                'installed_at' => $row['updated_at'],
                'actor' => $cycle->request->actorRef,
                'cycle_id' => $cycle->cycleId,
                'revision' => $cycle->revision,
                'from' => $cycle->release?->from,
                'to' => $cycle->release?->to,
                'backup_ref' => $cycle->rollbackBoundary?->snapshotRef,
            ];
        }

        return $installed;
    }

    /**
     * @param list<array{snapshot: UpdateCycleSnapshot, updated_at: string}> $cycles
     * @return array{id: string, version: string, installed_at: string, actor: string, cycle_id: string, revision: int, from: ?string, to: ?string, backup_ref: ?string}|null
     */
    public static function find(array $cycles, string $id): ?array
    {
        foreach (self::from($cycles) as $solution) {
            if ($solution['id'] === $id) {
                return $solution;
            }
        }

        return null;
    }
}
