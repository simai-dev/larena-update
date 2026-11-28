<?php

declare(strict_types=1);

namespace Larena\UpdateClient\Laravel\Admin;

use Closure;
use Larena\Queue\Contracts\QueueJobHandler;
use Larena\Queue\Data\QueueExecutionContext;
use Larena\Queue\Data\QueueJobResult;

/**
 * «Установить» and «Откатить» of the admin's «Решения» as queue jobs (`update.solution.install`,
 * `update.solution.rollback`): a worker runs exactly the console's install or rollback ({@see SolutionAdminService::run()}),
 * one attempt (a failed install rolled back itself and is tried again only by a person); the end is kept for the page
 * and goes to the update store's journal like any cycle.
 */
final readonly class SolutionJobHandler implements QueueJobHandler
{
    /** @param Closure(): SolutionAdminService $solutions */
    public function __construct(private Closure $solutions, private string $type)
    {
    }

    public function handle(QueueExecutionContext $context, array $payload): QueueJobResult
    {
        $result = ($this->solutions)()->run($this->type, $payload);
        $summary = ['state' => (string) ($result['status'] ?? 'failed'), 'reason' => isset($result['reason']) ? (string) $result['reason'] : null,
            'cycle_id' => isset($result['cycle_id']) ? (string) $result['cycle_id'] : null];

        return SolutionAdminService::succeeded($result)
            ? QueueJobResult::success($summary)
            : QueueJobResult::failure((string) ($summary['reason'] ?? 'update_operation_failed'), false, $summary);
    }
}
