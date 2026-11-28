<?php

declare(strict_types=1);

namespace Larena\UpdateClient\Solutions;

/**
 * What the console and the admin do with solutions (§14 stage 4): the check (S1–S2, read only), the install in one
 * recorded cycle (S3) and the rollback from its copy (S4), and the solutions the journal names installed. One
 * implementation, {@see \Larena\UpdateClient\Laravel\SolutionInstall}: `larena:solution:*` and the admin's queue jobs
 * run the same code. Payloads carry codes only: never a key, a path of the server or an exception text.
 */
interface SolutionOperations
{
    /**
     * The check of the solution at `$path`: `status` `planned` with the plan ({@see SolutionPlan::toArray()}), or
     * `refused` with every refusal (`reason`, `subject`, `detail`, and `addons` / `blockers` where they apply).
     *
     * @return array<string,mixed>
     */
    public function check(string $path): array;

    /**
     * The check again, then the install in one cycle; `status` is the cycle's end state (`completed`), `refused` or
     * `failed` with a `reason` (and `failed_step`). An empty `$idempotencyKey` is made from the solution.
     *
     * @return array<string,mixed>
     */
    public function install(string $path, string $actor, string $idempotencyKey = ''): array;

    /**
     * The rollback of installed solution `$id` from the copy its install took; `$actor` null only says what would
     * happen (`planned`). `status` `rolled_back` (with the «сверка»), `refused` or the cycle's state.
     *
     * @return array<string,mixed>
     */
    public function rollback(string $id, ?string $actor): array;

    /**
     * The installed solutions, newest first ({@see InstalledSolutions::from()}).
     *
     * @return list<array{id: string, version: string, installed_at: string, actor: string, cycle_id: string, revision: int, from: ?string, to: ?string, backup_ref: ?string}>
     */
    public function installed(): array;
}
