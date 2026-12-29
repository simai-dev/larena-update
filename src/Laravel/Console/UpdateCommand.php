<?php

declare(strict_types=1);

namespace Larena\UpdateClient\Laravel\Console;

use Illuminate\Console\Command;
use Illuminate\Contracts\Container\Container;
use Larena\UpdateClient\Data\UpdateCycleSnapshot;
use Larena\UpdateClient\Laravel\ReasonWords;
use Larena\UpdateClient\Release\SiteDatabaseLost;
use RuntimeException;
use Throwable;

/**
 * Shared output of the update commands: `--json` prints the payload, otherwise the command's own readable lines.
 * A failure prints only its stable reason code, never an exception text or a path (but where the two copies
 * of a lost database stand: a person has to load one of them), and the words for that code in the
 * site's language when the package has them ({@see explain()}).
 */
abstract class UpdateCommand extends Command
{
    /**
     * @param callable(): array<string,mixed>                 $operation returns the payload; `status` decides the exit code
     * @param callable(array<string,mixed>): list<string>    $lines     readable lines for a successful payload
     * @param list<string>                                    $okStates  `status` values that exit with success
     */
    final protected function respond(callable $operation, callable $lines, array $okStates): int
    {
        try {
            $payload = $operation();
        } catch (Throwable $exception) {
            $payload = ['status' => 'failed', 'reason' => self::reason($exception)] + ($exception instanceof SiteDatabaseLost ? $exception->copies : []);
        }
        if (($payload['status'] ?? null) === 'failed' && is_string($payload['reason'] ?? null) && !isset($payload['hint'])
            && ($hint = $this->hint($payload['reason'])) !== null) {
            $payload['hint'] = $hint;
        }
        $ok = in_array($payload['status'] ?? null, $okStates, true);
        if ((bool) $this->option('json')) {
            $this->line((string) json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        } elseif (($payload['status'] ?? null) === 'failed' && isset($payload['reason']) && !isset($payload['cycle_id'])) {
            $this->error('Failed: ' . $payload['reason'] . '.');
            $copies = array_map(strval(...), array_intersect_key($payload, array_flip(SiteDatabaseLost::FACTS)));
            if (($text = $this->explain((string) $payload['reason'], $copies)) !== null) {
                $this->error($text);
            }
            if (isset($payload['hint'])) {
                $this->error((string) $payload['hint']);
            }
            foreach ((array) ($payload['source_errors'] ?? []) as $source => $reason) {
                $reason = is_scalar($reason) ? (string) $reason : '';
                $text = $reason === '' ? null : $this->explain($reason);
                $this->line('  ' . $source . ': ' . $reason . ($text !== null ? ' — ' . $text : ''));
            }
        } else {
            foreach ($lines($payload) as $line) {
                $ok ? $this->line($line) : $this->error($line);
            }
        }

        return $ok ? self::SUCCESS : self::FAILURE;
    }

    final protected function actor(): string
    {
        $actor = trim((string) $this->option('actor'));
        if ($actor === '') {
            throw new RuntimeException('update_actor_required');
        }
        if (preg_match('/\A[a-z][a-z0-9_-]*:[A-Za-z0-9][A-Za-z0-9:._-]{0,191}\z/D', $actor) !== 1) {
            throw new RuntimeException('update_actor_invalid');
        }

        return $actor;
    }

    /** @return array<string,mixed> */
    final protected static function cycle(UpdateCycleSnapshot $cycle, ?string $updatedAt = null): array
    {
        return \Larena\UpdateClient\Laravel\ReleaseInstall::cycle($cycle, $updatedAt);
    }

    /**
     * The release the update history leaves the site on, when the site runs another one: the history is behind the
     * code. That happens when the database was put back from a copy older than the last updates outside the updater
     * (a host's snapshot, a manual restore): the code stays on the newer release, the cycles of those updates and
     * their copies are gone with the newer database. Null when the history agrees with the running release or says
     * nothing about it (no finished cycle yet: a site installed or deployed without the updater).
     *
     * A completed cycle left the site on its `to`, a rolled back one on its `from`; a failed or refused cycle moved
     * nothing. The history agrees when any finished cycle left the site on the running release (the order of cycles
     * changed within one second is not trusted); otherwise the release of the newest finished cycle is returned.
     *
     * @param list<array{snapshot: UpdateCycleSnapshot, updated_at: string}> $latest the store's cycles, newest first
     */
    final protected static function historyBehind(array $latest, string $running): ?string
    {
        $newest = null;
        foreach ($latest as $row) {
            $cycle = $row['snapshot'];
            $left = match ($cycle->state) {
                \Larena\UpdateClient\Enums\UpdateCycleState::Completed => $cycle->release?->to,
                \Larena\UpdateClient\Enums\UpdateCycleState::RolledBack => $cycle->release?->from,
                default => null,
            };
            if ($left === $running) {
                return null;
            }
            $newest ??= $left;
        }

        return $newest;
    }

    final protected static function describeState(string $state): string
    {
        return match ($state) {
            'completed' => 'completed',
            'rolled_back' => 'taken back to the previous release',
            'recoverable_failed' => 'failed and rolled back automatically; the site runs the previous release and the update can be tried again',
            'manual_recovery_required' => 'failed and the rollback did not finish; the site stays in maintenance and needs manual recovery',
            'blocked' => 'stopped before anything on the site changed',
            'planned', 'execution_ready', 'running' => 'in progress',
            default => $state,
        };
    }

    /** The container of the command, or null outside one: a command built by hand has none, whatever the framework's type says. */
    final protected function container(): ?Container
    {
        /** @var Container|null $container */
        $container = $this->laravel;

        return $container;
    }

    /**
     * The words for a reason code in the site's language (the package's `integrity.reasons`, ru and en), or null when
     * there are none. Only the code is looked up: no server answer and no key ever reaches the text.
     *
     * @param array<string, string> $facts more names for the words
     */
    final protected function explain(string $reason, array $facts = []): ?string
    {
        $container = $this->container();
        if ($container === null || !$container->bound('translator')) {
            return null;
        }
        try {
            return ReasonWords::of($container->make('translator'), $reason, $facts);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * What to do about a refusal the console can fix itself (a missing or malformed --actor), in the site's language from
     * the package's `console.hints` (ru and en); the English words when the site has no translator. Null for any other
     * reason. `--json` carries it as `hint`, next to the unchanged reason code.
     */
    final protected function hint(string $reason): ?string
    {
        if (!in_array($reason, ['update_actor_required', 'update_actor_invalid'], true)) {
            return null;
        }
        $key = 'larena-update-client::console.hints.' . $reason;
        $container = $this->container();
        if ($container !== null && $container->bound('translator')) {
            try {
                $text = $container->make('translator')->get($key);
                if (is_string($text) && $text !== '' && $text !== $key) {
                    return $text;
                }
            } catch (Throwable) {
                // Falls through to the package's English words.
            }
        }
        $words = require dirname(__DIR__, 3) . '/resources/lang/en/console.php';
        $text = $words['hints'][$reason] ?? null;

        return is_string($text) ? $text : null;
    }

    final protected static function reason(Throwable $exception): string
    {
        return \Larena\UpdateClient\Laravel\ReleaseInstall::reason($exception);
    }
}
