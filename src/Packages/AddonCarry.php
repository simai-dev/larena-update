<?php

declare(strict_types=1);

namespace Larena\UpdateClient\Packages;

use Closure;
use DateTimeImmutable;
use Larena\UpdateClient\Integrity\PackageLayer;
use Larena\UpdateClient\Release\FileList;
use Larena\UpdateClient\Release\ReleaseArchiveExtractor;
use Larena\UpdateClient\Release\ReleaseDirectory;
use Larena\UpdateClient\Release\ReleaseSharedLinks;
use Larena\UpdateClient\Release\ReleaseSignatureVerifier;
use Larena\UpdateClient\Release\VerifiedRelease;
use RuntimeException;
use Throwable;

/**
 * A set update keeps the addons a package batch installed (audit 1.7.13 → 1.7.15, msg-5f054937: the addon silently
 * left the new release). Part of the same cycle as the set release ({@see \Larena\UpdateClient\Release\SignedReleaseCandidate}):
 *
 * - {@see check()} (the cycle's «verify», before the copy, nothing written to the site's code): every package the
 *   running release has with `added: true` in its record ({@see InstalledPackages::RECORD}) is checked against the NEW
 *   set, read from its signed archive ({@see InstalledPackages::fromSet()}): its signed release again
 *   ({@see PackageListVerifier::verifyRelease()}), its rules ({@see PackageBatchPlanner::check()}: `requires.larena`
 *   for the new product version, `requires.packages` for the new set and the other addons), its archive
 *   ({@see PackageArchiveCheck}: requires, replace/provide, psr-4 autoload) and the generated autoloader with every
 *   addon in it ({@see PackageAutoload::render()}: no class taken twice). The archive is the one the running release
 *   keeps; when it is gone it is fetched again through the package download path ({@see PackageSource}, the site's
 *   licence decides on the server).
 * - An addon that does not fit and has a newer release in the signed package list that the licence covers (closed:
 *   «updates until», the right to the addon) and that fits is carried in that version instead. One that has none
 *   refuses the whole update before anything is switched: `update_addon_incompatible`, naming the addon and what it
 *   failed ({@see refusals()}). Installed code is never left behind in silence.
 * - {@see lay()}: the set unpacks into `releases/<version>` as before, and the release that becomes `current` is
 *   that set with the addons laid in ({@see PackageBatchLayout}, the same folder a batch builds:
 *   `<version>-p<list version>-<8 hex>`, the addons' folders, kept archives, record with `added` and the revision, the
 *   generated Composer files, no discovery cache). The bare set folder is removed by the cycle's cleanup.
 *
 * The installed release of an addon is carried without asking the licence again: it is the code the site already
 * runs. A package the new set brings itself is not carried (the set has it).
 */
final class AddonCarry
{
    public const REASON = 'update_addon_incompatible';

    /** @var list<array{reason:string, package:string, requirement:string}> */
    private array $refusals = [];

    /** @var array{0: PackageList, 1: string}|null */
    private ?array $listed = null;

    /**
     * @param (Closure(): array{0: PackageList, 1: string})|null $list the verified package list and the source it came
     *                                                                 from; read only when an addon needs it
     */
    public function __construct(
        private readonly ReleaseSignatureVerifier $verifier,
        private readonly ReleaseArchiveExtractor $extractor,
        private readonly PackageUpdateLicence $licence,
        private readonly ?Closure $list = null,
        private readonly ?PackageSource $source = null,
    ) {
    }

    /**
     * The refusals of the last {@see check()} that refused (every addon that cannot go with the new set).
     *
     * @return list<array{reason:string, package:string, requirement:string}>
     */
    public function refusals(): array
    {
        return $this->refusals;
    }

    /** Whether a check read the package source (archives may have been downloaded: the caller removes them after the update). */
    public function usedSource(): bool
    {
        return $this->listed !== null;
    }

    /**
     * The addons the new set release carries, or null when the running release has none.
     *
     * @throws PackageBatchRefused `update_addon_incompatible` when an addon fits neither in its version nor in a newer one
     */
    public function check(string $runningRelease, string $runningVersion, VerifiedRelease $set, string $setArchive): ?CarriedAddons
    {
        $this->refusals = [];
        $installed = InstalledPackages::read($runningRelease, $runningVersion);
        $addons = $installed->added;
        sort($addons, SORT_STRING);
        if ($addons === []) {
            return null;
        }
        $first = $addons[0];
        $files = FileList::beside($set, $setArchive);
        if ($files === null) {
            $this->refuse($first, 'the release ' . $set->version . ' has no signed file list: its autoloader cannot take the addon');
        }
        try {
            $originals = PackageAutoload::originals($this->extractor, $files, $setArchive);
            $newSet = InstalledPackages::fromSet($originals, $this->autoloadReal($files, $setArchive), $set->version);
        } catch (Throwable $exception) {
            $this->refuse($first, 'the autoloader of ' . $set->version . ' cannot be read (' . self::code($exception) . ')');
        }

        $verifier = new PackageListVerifier($this->verifier);
        /** @var array<string,PackageRelease> $chosen */
        $chosen = [];
        /** @var array<string,?string> $archives */
        $archives = [];
        foreach ($addons as $name) {
            if (isset($newSet->versions[$name])) {
                // The new set brings the package itself: its own version runs, nothing to carry.
                continue;
            }
            $item = $installed->kept[$name];
            try {
                $release = $verifier->verifyRelease($item['release'], $item['signature']);
            } catch (Throwable) {
                $this->refuse($name, 'its kept signed release does not verify');
            }
            $chosen[$name] = $release;
            $kept = PackageLayer::archivePath($runningRelease, $name, $release->archiveFile);
            $archives[$name] = is_file($kept) && !is_link($kept) ? $kept : null;
        }
        if ($chosen === []) {
            return null;
        }

        $replaced = [];
        $refusals = [];
        foreach (array_keys($chosen) as $name) {
            $failed = $this->fits($chosen[$name], $archives[$name], $chosen, $newSet, $archive);
            if ($failed === []) {
                $archives[$name] = $archive;
                continue;
            }
            $installedVersion = $chosen[$name]->version;
            $alternative = null;
            foreach ($this->newer($name, $installedVersion) as $candidate) {
                if ($this->fits($candidate, null, [$name => $candidate] + $chosen, $newSet, $archive) === []) {
                    $alternative = [$candidate, $archive];
                    break;
                }
            }
            if ($alternative === null) {
                $refusals[] = ['reason' => self::REASON, 'package' => $name,
                    'requirement' => $name . ' ' . $installedVersion . ': ' . $failed[0] . '; no compatible version on the update server'];
                continue;
            }
            [$chosen[$name], $archives[$name]] = $alternative;
            $replaced[$name] = $installedVersion;
        }
        if ($refusals !== []) {
            $this->refusals = $refusals;
            throw new PackageBatchRefused($refusals);
        }
        // All together: the rules of the addons on each other and one autoloader with all of them.
        foreach ((new PackageBatchPlanner(self::installedCode()))->check(array_values($chosen), $newSet) as $refusal) {
            $refusals[] = ['reason' => self::REASON, 'package' => $refusal['package'], 'requirement' => $refusal['requirement']];
        }
        $describe = [];
        foreach ($chosen as $name => $release) {
            $describe[] = PackageAutoload::describe($this->extractor, $release, (string) $archives[$name]);
        }
        try {
            $generated = PackageAutoload::render($originals, $describe);
        } catch (PackageBatchRefused $refused) {
            foreach ($refused->refusals as $refusal) {
                $refusals[] = ['reason' => self::REASON, 'package' => $refusal['package'], 'requirement' => $refusal['requirement']];
            }
            $generated = [];
        }
        if ($refusals !== []) {
            $this->refusals = $refusals;
            throw new PackageBatchRefused($refusals);
        }

        $listVersion = $this->listed !== null ? $this->listed[0]->listVersion : $installed->keptListVersion;
        $named = array_map(static fn (PackageRelease $release): string => $release->key(), array_values($chosen));
        $id = ReleaseDirectory::id($set->version . '-p' . $listVersion . '-' . substr(hash('sha256', 'carry:' . $set->archiveSha256 . ':' . implode(',', $named)), 0, 8));

        return new CarriedAddons($set, $id, array_values($chosen), array_map('strval', $archives), $generated, $listVersion, $replaced);
    }

    /**
     * Lays out the release that becomes `current`: the set unpacked as before into `releases/<version>`, then that set
     * with the addons in it into `releases/<carried release id>` ({@see PackageBatchLayout}) and its shared links.
     */
    public function lay(string $siteRoot, CarriedAddons $carried, string $setArchive, string $releaseBytes, string $signatureBytes): void
    {
        $set = ReleaseDirectory::id($carried->set->version);
        $directory = $this->extractor->extract($carried->set, $setArchive, $siteRoot, $set, $releaseBytes, $signatureBytes);
        $bare = InstalledPackages::read($directory, $carried->set->version);
        $installed = new InstalledPackages($bare->productVersion, $bare->versions, $bare->composer, $bare->requirements, $bare->kept,
            $carried->listVersion, $bare->classmap, $bare->classmapAuthoritative, $bare->added, $bare->releaseDirectory);
        $names = array_map(static fn (PackageRelease $release): string => $release->package, $carried->releases);
        PackageBatchLayout::build($this->extractor, $siteRoot,
            new CheckedPackageBatch(null, $carried->releases, $installed, $set, [], $names, $carried->generated),
            $carried->releaseId, $carried->archives);
        ReleaseSharedLinks::link($siteRoot, $carried->releaseId);
    }

    /**
     * What one addon release fails against the new set with the other addons at their current choice; `$archive` is
     * set to its checked archive (the kept one, or downloaded).
     *
     * @param array<string,PackageRelease> $chosen
     * @return list<string>
     */
    private function fits(PackageRelease $release, ?string $kept, array $chosen, InstalledPackages $newSet, ?string &$archive = null): array
    {
        $name = $release->package;
        $chosen[$name] = $release;
        $failed = [];
        foreach ((new PackageBatchPlanner(self::installedCode()))->check(array_values($chosen), $newSet) as $refusal) {
            if ($refusal['package'] === $name) {
                $failed[] = $refusal['requirement'];
            }
        }
        if ($failed !== []) {
            return $failed;
        }
        try {
            $archive = $kept ?? $this->download($release);
            PackageBatchLayout::verifyArchive($release, $archive);
        } catch (Throwable $exception) {
            return ['the archive ' . $release->version . ' could not be taken (' . self::code($exception) . ')'];
        }
        foreach (PackageArchiveCheck::check($this->extractor, $release, $archive, $newSet, array_keys($chosen)) as $refusal) {
            $failed[] = $refusal['requirement'];
        }

        return $failed;
    }

    /**
     * Newer releases of an addon in the signed list that the licence covers, newest first (an empty list without a
     * package source, or when the list cannot be read: the addon then fits as it is or not at all).
     *
     * @return list<PackageRelease>
     */
    private function newer(string $package, string $installed): array
    {
        try {
            [$list] = $this->listed();
        } catch (Throwable) {
            return [];
        }

        return array_values(array_filter($list->of($package), fn (PackageRelease $release): bool => $release->isPaid()
            && version_compare($release->version, $installed, '>')
            && $this->licence->refusal($package, $release->releasedAt) === null));
    }

    private function download(PackageRelease $release): string
    {
        if ($this->source === null) {
            throw new RuntimeException('update_batch_source_missing');
        }
        [, $from] = $this->listed();

        return $this->source->download($release, $from);
    }

    /** @return array{0: PackageList, 1: string} */
    private function listed(): array
    {
        if ($this->listed === null) {
            $this->listed = $this->list !== null ? ($this->list)() : throw new RuntimeException('update_batch_source_missing');
        }

        return $this->listed;
    }

    /** `vendor/composer/autoload_real.php` of the set, checked against its list (whether the class map is authoritative). */
    private function autoloadReal(FileList $files, string $setArchive): ?string
    {
        $path = 'vendor/composer/autoload_real.php';
        $entry = $files->entries[$path] ?? null;
        if ($entry === null || $entry['type'] !== 'file') {
            return null;
        }
        $bytes = $this->extractor->entry($setArchive, $path);
        if (!is_string($bytes) || !hash_equals((string) $entry['sha256'], hash('sha256', $bytes))) {
            throw new RuntimeException('update_batch_set_list_missing');
        }

        return $bytes;
    }

    private function refuse(string $package, string $requirement): never
    {
        $this->refusals = [['reason' => self::REASON, 'package' => $package, 'requirement' => $requirement]];

        throw new PackageBatchRefused($this->refusals);
    }

    /** The licence of code the site already runs: the installed release of an addon is never asked again. */
    private static function installedCode(): PackageUpdateLicence
    {
        return new class () implements PackageUpdateLicence {
            public function refusal(string $package, DateTimeImmutable $releasedAt): ?string
            {
                return null;
            }

            public function updatesUntil(string $package): ?DateTimeImmutable
            {
                return null;
            }

            public function packages(): array
            {
                return [];
            }
        };
    }

    private static function code(Throwable $exception): string
    {
        $message = $exception->getMessage();

        return preg_match('/\A[a-z][a-z0-9_.-]{0,99}\z/D', $message) === 1 ? $message : 'failed';
    }
}
