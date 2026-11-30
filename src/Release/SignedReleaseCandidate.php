<?php

declare(strict_types=1);

namespace Larena\UpdateClient\Release;

use Larena\UpdateClient\Packages\AddonCarry;
use Larena\UpdateClient\Packages\CarriedAddons;
use RuntimeException;

/**
 * A signed set release (`release.json`, its signature and the archive): the product release a new site installs and
 * a whole-product update takes (plan §1–§3). Checked against the version the running release has; laid out by
 * {@see ReleaseArchiveExtractor} into `releases/<version>` with the shared links.
 *
 * With an {@see AddonCarry} the addons a package batch installed in the running release go along in the same cycle:
 * checked against the new set in {@see prepare()} (a compatible newer version where the installed one does not fit, a
 * refusal naming the addon before anything is switched when neither does), laid into the release that becomes
 * `current` in {@see lay()}. A running release without addons updates exactly as before.
 */
final readonly class SignedReleaseCandidate implements CycleCandidate
{
    public function __construct(
        private ReleaseSignatureVerifier $verifier,
        private ReleaseArchiveExtractor $extractor,
        private string $releaseBytes,
        private string $signatureBytes,
        private string $archivePath,
        private string $channel = 'stable',
        private ?AddonCarry $carry = null,
    ) {
    }

    public function diskBytes(string $siteRoot): int
    {
        return is_file($this->archivePath) && !is_link($this->archivePath) ? (int) filesize($this->archivePath) : 0;
    }

    public function prepare(string $siteRoot, string $from, string $fromVersion): PreparedRelease
    {
        $release = $this->verifier->verify($this->releaseBytes, $this->signatureBytes, $fromVersion, $this->channel);
        ReleaseSignatureVerifier::verifyArchive($release, $this->archivePath);
        // The signed file list, when the release has one: checked against release.json and the archive here.
        $files = FileList::beside($release, $this->archivePath);
        if ($files !== null) {
            $this->extractor->checkList($files, $this->archivePath);
        }

        $carried = $this->carry?->check(rtrim($siteRoot, '/') . '/releases/' . ReleaseDirectory::id($from), $fromVersion, $release, $this->archivePath);
        if ($carried !== null) {
            // The journal keeps facts up to 160 characters.
            $named = $carried->named();

            return new PreparedRelease($carried->releaseId, $release->backwardIncompatibleMigrations, [
                'kind' => 'release',
                'carried_addons' => strlen($named) > 160 ? count($carried->releases) . ' packages, sha256:' . substr(hash('sha256', $named), 0, 16) : $named,
            ], $carried);
        }

        return new PreparedRelease(ReleaseDirectory::id($release->version), $release->backwardIncompatibleMigrations, ['kind' => 'release'], $release);
    }

    public function lay(string $siteRoot, PreparedRelease $prepared): void
    {
        if ($prepared->subject instanceof CarriedAddons && $this->carry !== null) {
            $this->carry->lay($siteRoot, $prepared->subject, $this->archivePath, $this->releaseBytes, $this->signatureBytes);

            return;
        }
        $release = $prepared->subject instanceof VerifiedRelease ? $prepared->subject : throw new RuntimeException('update_release_invalid');
        $this->extractor->extract($release, $this->archivePath, $siteRoot, $prepared->releaseId, $this->releaseBytes, $this->signatureBytes);
        ReleaseSharedLinks::link($siteRoot, $prepared->releaseId);
    }
}
