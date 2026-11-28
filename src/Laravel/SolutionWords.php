<?php

declare(strict_types=1);

namespace Larena\UpdateClient\Laravel;

use Illuminate\Contracts\Translation\Translator;
use Throwable;

/**
 * The plain words of a solution's plan and of every refusal, in the site's language (`solutions.*`,
 * `integrity.reasons.*`), one source for `larena:solution:*` and the admin's «Решения»: the missing rights in one line,
 * each addon with «Попробовать N дней» and «Купить»; a site that is not empty with what is in the way.
 */
final readonly class SolutionWords
{
    public function __construct(private ?Translator $translator)
    {
    }

    /**
     * The payload with `text` on each refusal.
     *
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    public function withText(array $payload): array
    {
        if (is_array($payload['refusals'] ?? null)) {
            $payload['refusals'] = array_map(fn (array $refusal): array => $refusal + ['text' => $this->refusal($refusal)], $payload['refusals']);
        }

        return $payload;
    }

    /**
     * The readable lines of a plan or a refusal payload.
     *
     * @param array<string,mixed> $payload
     * @return list<string>
     */
    public function planLines(array $payload): array
    {
        if ($payload['status'] === 'planned') {
            $lines = [$this->text('planned', ['solution' => $payload['solution'], 'version' => $payload['version']])];
            foreach ($payload['present'] as $package) {
                $lines[] = '  ' . $package['package'] . ' ' . $package['version'] . ' — ' . $this->text('present');
            }
            foreach ($payload['install'] as $package) {
                $lines[] = '  ' . $package['package'] . ' ' . $package['version'] . ' — ' . $this->text('install');
            }
            if ($payload['sitepack'] !== null) {
                $lines[] = '  ' . $this->text('sitepack', ['ref' => $payload['sitepack']['ref']]);
            }
            if ($payload['settings'] !== []) {
                $lines[] = '  ' . $this->text('settings', ['keys' => implode(', ', $payload['settings'])]);
            }

            return $lines;
        }
        $lines = [$this->text('refused')];
        foreach ((array) ($payload['refusals'] ?? []) as $refusal) {
            $lines[] = '  ' . ($refusal['text'] ?? $this->refusal($refusal));
        }

        return $lines;
    }

    /** @param array<string,mixed> $refusal */
    public function refusal(array $refusal): string
    {
        $reason = (string) $refusal['reason'];
        if ($reason === 'solution_rights_missing') {
            $lines = [];
            foreach ((array) $refusal['addons'] as $addon) {
                $actions = [];
                if ($addon['trial'] === true) {
                    $actions[] = '«' . $this->text('try', ['days' => (int) $addon['trial_days']], (int) $addon['trial_days']) . '»';
                }
                $actions[] = '«' . $this->text('buy') . '»' . (is_string($addon['shop_url']) ? ' ' . $addon['shop_url'] : '');
                $lines[] = '«' . ($addon['title'] ?? $addon['capability']) . '» (' . $addon['package'] . '): ' . implode(', ', $actions);
            }

            return $this->text('rights_missing') . ' ' . implode('; ', $lines) . '.';
        }
        if ($reason === 'solution_site_not_empty') {
            $names = array_map(fn (array $blocker): string => '«' . $blocker['label'] . '» — ' . $this->text('records', ['count' => $blocker['records']], (int) $blocker['records']),
                (array) $refusal['blockers']);

            return $this->text('site_not_empty') . ' ' . implode('; ', $names) . '.';
        }
        $explained = $this->explain($reason);

        return $refusal['subject'] . ': ' . ($explained ?? $reason) . (($refusal['detail'] ?? '') !== '' ? ' (' . $refusal['detail'] . ')' : '');
    }

    /** @param array<string,mixed> $replace */
    public function text(string $key, array $replace = [], ?int $count = null): string
    {
        $line = 'larena-update-client::solutions.' . $key;
        if ($this->translator === null) {
            return $key;
        }
        try {
            $text = $count === null ? $this->translator->get($line, $replace) : $this->translator->choice($line, $count, $replace);
        } catch (Throwable) {
            return $key;
        }

        return is_string($text) && $text !== $line ? $text : $key;
    }

    /** The words of a reason code (`integrity.reasons.*`), capitalised, or null when there are none. */
    public function explain(string $reason): ?string
    {
        if ($this->translator === null || preg_match('/\A[a-z][a-z0-9_]{0,99}\z/D', $reason) !== 1) {
            return null;
        }
        $key = 'larena-update-client::integrity.reasons.' . $reason;
        try {
            $text = $this->translator->get($key);
        } catch (Throwable) {
            return null;
        }
        if (!is_string($text) || $text === $key || $text === '') {
            return null;
        }

        return mb_strtoupper(mb_substr($text, 0, 1)) . mb_substr($text, 1);
    }
}
