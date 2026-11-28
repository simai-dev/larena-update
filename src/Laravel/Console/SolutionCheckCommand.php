<?php

declare(strict_types=1);

namespace Larena\UpdateClient\Laravel\Console;

use Larena\UpdateClient\Laravel\SiteUpdateClient;

/**
 * `larena:solution:check <file|dir>` (§14 stage 4, S1–S2): checks a signed solution against this site and prints what
 * installing it would do, or why it cannot go — every refusal in plain words, the missing rights in one, each with
 * «Попробовать 14 дней» and «Купить». Nothing is written: no download, no state, no database row.
 * `larena:solution:install` runs the same check first; `larena:solution:rollback` takes an installed one back.
 */
final class SolutionCheckCommand extends SolutionCommand
{
    protected $signature = 'larena:solution:check
        {path : The solution folder (solution.json, solution.json.sig and its SitePack) or its solution.json}
        {--json : Render a machine-readable result}';

    protected $description = 'Check a signed solution against this site before anything is installed: signature, version, settings, rights, a clean site, packages.';

    public function handle(SiteUpdateClient $client): int
    {
        return $this->respond(
            fn (): array => $this->checked($client, (string) $this->argument('path'))[1],
            fn (array $payload): array => $this->planLines($payload),
            ['planned'],
        );
    }
}
