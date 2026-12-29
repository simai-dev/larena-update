<?php

declare(strict_types=1);

namespace Larena\UpdateClient\Laravel;

use Illuminate\Contracts\Translation\Translator;
use Throwable;

/**
 * The words of a reason code in the site's language (`integrity.reasons.*`), capitalised, or null when there are none.
 * A code of larena/backup may carry whole megabytes after dots (`backup_server_packet_limit.<needed>.<limit>`): the
 * words name them as `:needed` and `:limit`.
 */
final class ReasonWords
{
    /** @param array<string, string> $facts more names for the words */
    public static function of(?Translator $translator, string $reason, array $facts = []): ?string
    {
        if ($translator === null || preg_match('/\A([a-z][a-z0-9_]{0,99})(?:\.(\d{1,9}))?(?:\.(\d{1,9}))?\z/D', $reason, $code) !== 1) {
            return null;
        }
        $key = 'larena-update-client::integrity.reasons.' . $code[1];
        try {
            $text = $translator->get($key, ['needed' => $code[2] ?? '', 'limit' => $code[3] ?? ''] + $facts);
        } catch (Throwable) {
            return null;
        }

        return is_string($text) && $text !== $key && $text !== '' ? mb_strtoupper(mb_substr($text, 0, 1)) . mb_substr($text, 1) : null;
    }
}
