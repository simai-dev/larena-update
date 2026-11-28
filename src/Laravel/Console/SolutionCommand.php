<?php

declare(strict_types=1);

namespace Larena\UpdateClient\Laravel\Console;

use Larena\UpdateClient\Laravel\SolutionInstall;
use Larena\UpdateClient\Laravel\SolutionWords;
use Throwable;

/**
 * What the solution commands share (§14 stage 4): the site's solutions ({@see SolutionInstall}, the same code as the
 * admin's queue jobs) and the plain words of the plan and of every refusal — the missing rights in one, each with
 * «Попробовать 14 дней» and «Купить» — in the site's language ({@see SolutionWords}).
 */
abstract class SolutionCommand extends UpdateCommand
{
    final protected function solutions(): SolutionInstall
    {
        return SolutionInstall::fromContainer($this->laravel);
    }

    final protected function solutionWords(): SolutionWords
    {
        try {
            return new SolutionWords($this->laravel->bound('translator') ? $this->laravel->make('translator') : null);
        } catch (Throwable) {
            return new SolutionWords(null);
        }
    }

    /**
     * The readable lines of a plan or a refusal payload.
     *
     * @param array<string,mixed> $payload
     * @return list<string>
     */
    final protected function planLines(array $payload): array
    {
        return $this->solutionWords()->planLines($payload);
    }

    /** @param array<string,mixed> $replace */
    final protected function text(string $key, array $replace = [], ?int $count = null): string
    {
        return $this->solutionWords()->text($key, $replace, $count);
    }
}
