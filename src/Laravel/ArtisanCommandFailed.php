<?php

declare(strict_types=1);

namespace Larena\UpdateClient\Laravel;

use JsonException;
use RuntimeException;

/**
 * An artisan command of a release that ended with a non-zero exit ({@see ArtisanRunner}). Its message is the caller's
 * failure reason; `$answered` is the command's own reason code when it printed one in its JSON answer (`--json`, a
 * `reason` field of the last JSON object). Only that code is kept: never the output itself.
 */
final class ArtisanCommandFailed extends RuntimeException
{
    public function __construct(string $failureReason, public readonly ?string $answered = null)
    {
        parent::__construct($failureReason);
    }

    /** The failure of a command whose output was `$output`: the code it answered with, if it answered one. */
    public static function from(string $failureReason, string $output): self
    {
        return new self($failureReason, self::answeredReason($output));
    }

    /** The `reason` of the JSON answer in `$output` (the last object line, else the text from the first `{`), or null. */
    public static function answeredReason(string $output): ?string
    {
        $candidates = [];
        foreach (array_reverse(preg_split('/\R/', trim($output)) ?: []) as $line) {
            $line = trim($line);
            if (str_starts_with($line, '{') && str_ends_with($line, '}')) {
                $candidates[] = $line;
            }
        }
        $start = strpos($output, '{');
        if ($start !== false) {
            $candidates[] = substr($output, $start);
        }
        foreach ($candidates as $candidate) {
            try {
                $decoded = json_decode($candidate, true, 32, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                continue;
            }
            $reason = is_array($decoded) ? ($decoded['reason'] ?? null) : null;
            if (is_string($reason) && preg_match('/\A[a-z][a-z0-9_.-]{0,99}\z/D', $reason) === 1) {
                return $reason;
            }
        }

        return null;
    }
}
