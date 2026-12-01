<?php

declare(strict_types=1);

namespace Larena\UpdateClient\Release;

use Larena\Core\Support\SchemaName;
use RuntimeException;

/**
 * Reads and moves `<site>/current`, the relative link `releases/<release>` the web server, cron and workers use.
 *
 * A switch writes a fresh link `<site>/current.next` and renames it over `current` — one rename, so a request sees
 * either the old release or the new one. The release `current` pointed to is read before the switch and returned
 * in {@see ReleaseSwitch}; {@see rollback()} moves `current` back the same way. Activations run after every real
 * change.
 */
final readonly class ReleasePointer
{
    /** The release's own identity (schema larena.release_identity, schema_version 1), with the version the release build wrote. */
    public const IDENTITY = 'public/larena-release.json';

    private string $site;

    /** @param list<ReleaseActivation> $activations */
    public function __construct(string $siteRoot, private array $activations = [])
    {
        $this->site = ReleaseDirectory::site($siteRoot);
    }

    /** The release `current` points to, or null before the first install. */
    public function current(): ?string
    {
        $current = $this->site . '/current';
        if (!is_link($current)) {
            if (file_exists($current)) {
                throw new RuntimeException('release_current_invalid');
            }

            return null;
        }
        $target = readlink($current);
        if (!is_string($target) || preg_match('#\Areleases/([^/]+)\z#D', $target, $match) !== 1) {
            throw new RuntimeException('release_current_invalid');
        }

        return ReleaseDirectory::id($match[1]);
    }

    /**
     * The version the release `current` points to runs: the `version` of its `.larena-release` marker (written by
     * {@see ReleaseArchiveExtractor}, and by the installer for the release it installs), else the release id when it
     * is a version itself, else the `version` of the release's identity `public/larena-release.json` (the release build
     * writes it). A release whose version is not known cannot be updated (`release_version_unknown`): the
     * signed release must be compared with what runs.
     */
    public function currentVersion(): ?string
    {
        $current = $this->current();

        return $current === null ? null : self::version($this->site . '/releases/' . $current, $current);
    }

    /** The version of one release folder; see {@see currentVersion()}. */
    public static function version(string $releaseDirectory, string $releaseId): string
    {
        $marker = rtrim($releaseDirectory, '/') . '/' . ReleaseArchiveExtractor::MARKER;
        if (is_file($marker) && !is_link($marker)) {
            $data = json_decode((string) file_get_contents($marker, length: 4096), true);
            $version = is_array($data) ? ($data['version'] ?? null) : null;
            if (!is_string($version) || !self::isVersion($version)) {
                throw new RuntimeException('release_version_unknown');
            }

            return $version;
        }
        if (self::isVersion($releaseId)) {
            return $releaseId;
        }
        // P-022: a release unpacked by hand carries no marker; the release build writes its version into the release's
        // own identity, public/larena-release.json, which the signed release covers.
        $identity = rtrim($releaseDirectory, '/') . '/' . self::IDENTITY;
        if (is_file($identity) && !is_link($identity)) {
            $data = json_decode((string) file_get_contents($identity, length: 4096), true);
            $version = is_array($data) && SchemaName::is($data, 'larena.release_identity', 1) && ($data['product'] ?? null) === 'larena'
                ? ($data['version'] ?? null) : null;
            if (is_string($version) && self::isVersion($version)) {
                return $version;
            }
        }

        throw new RuntimeException('release_version_unknown');
    }

    private static function isVersion(string $value): bool
    {
        return preg_match('/\A(0|[1-9]\d{0,5})\.(0|[1-9]\d{0,5})\.(0|[1-9]\d{0,7})\z/D', $value) === 1;
    }

    public function switchTo(string $releaseId): ReleaseSwitch
    {
        $id = ReleaseDirectory::id($releaseId);
        $release = $this->site . '/releases/' . $id;
        if (is_link($release) || !is_dir($release)) {
            throw new RuntimeException('release_directory_missing');
        }
        $previous = $this->current();
        if ($previous === $id) {
            return new ReleaseSwitch($previous, $id, false);
        }

        $next = $this->site . '/current.next';
        if (is_link($next) || is_file($next)) {
            unlink($next);
        } elseif (file_exists($next)) {
            throw new RuntimeException('release_layout_invalid');
        }
        if (!symlink('releases/' . $id, $next)) {
            throw new RuntimeException('release_switch_failed');
        }
        if (!rename($next, $this->site . '/current')) {
            @unlink($next);
            throw new RuntimeException('release_switch_failed');
        }

        $switch = new ReleaseSwitch($previous, $id, true);
        foreach ($this->activations as $activation) {
            $activation->activated($this->site, $switch);
        }

        return $switch;
    }

    /** Moves `current` back to the release it pointed to before `$switch`; nothing to undo if it did not change. */
    public function rollback(ReleaseSwitch $switch): ReleaseSwitch
    {
        if (!$switch->changed) {
            return $switch;
        }
        if ($switch->previous === null) {
            throw new RuntimeException('release_previous_missing');
        }

        return $this->switchTo($switch->previous);
    }
}
