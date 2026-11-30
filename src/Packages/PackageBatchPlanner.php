<?php

declare(strict_types=1);

namespace Larena\UpdateClient\Packages;

/**
 * Chooses and checks a batch of package updates for one release folder (owner variant D, 2026-11-25). The server
 * offers only compatible batches; the site decides again here from the signed list, its own installed versions and
 * its licence, before anything is touched.
 *
 * Compatibility: every release's `requires.larena` holds for the product version the site runs, every
 * `requires.packages` rule holds for the version that package will have after the batch, and the packages a batch
 * installed earlier keep their own rules. A package whose installed version is not a number (`dev-main`) cannot be
 * compared, so it is refused, never guessed. Only as a dependency in another release's `requires.packages`, a package
 * that came with the product release counts at the product version ({@see InstalledPackages::ruleVersion()}).
 *
 * Owner variant A (decision 2026-11-26): a batch installs or updates only closed packages (`distribution: closed` in
 * the signed package release: paid addons, partner modules). The product's own open packages come with the product
 * release: the plan leaves them out, and asking for one, or a cycle given one, is `update_batch_open_package`.
 *
 * A package the site does not have yet (a bought addon, a partner module)
 * is installed only when it is asked for by name (`--only`), with the same choice and rules. Its classes are added to
 * the generated autoloader ({@see PackageAutoload}).
 *
 * The choice (matrix row 19): for every package, the highest release from the signed list that is newer than installed
 * (any release for a package not installed yet), that the licence covers (closed packages: released before «updates
 * until») and that is compatible — its `requires.larena` holds for the product version, its `requires.packages` hold
 * for the versions after the batch (a built-in package at the product version, {@see InstalledPackages::ruleVersion()})
 * and the rules of installed packages outside the batch hold for it. Deterministic: packages by name, releases newest
 * first; every package starts at its newest covered release, and while one does not fit it moves down to the next
 * covered one, never up again, until nothing moves (it always ends: picks only go down). Releases above the choice
 * that the licence covers but that do not fit are not a refusal: {@see PackageBatchPlan::$skipped} names each one
 * with its unmet rule (`update_batch_newer_incompatible`). The newest release the licence does not cover is
 * {@see PackageBatchPlan::$held}: `update_batch_updates_ended` (out after «updates until», with that date) or
 * `update_batch_licence_needed` (the licence gives no updates for it) — also for a closed package the site's
 * capabilities name but that is not installed yet (matrix 18), so a list with such releases is never silent; one line
 * per package, `from` its first held release («0.1.1 и новее»). A closed package the site has no right to at all (the
 * licence's `package_not_licensed`: no own «updates until» row, matrix 17) is held as {@see AddonOffer::REASON}, an addon
 * to try or buy: in the plain list also when the site does not have it and its capabilities do not name it, so it is
 * said, never offered to install. Such a package's newest covered release that fits is
 * {@see PackageBatchPlan::$available} (`how`: `--only=<package>`): a package the site does not have is installed only
 * when asked by name (owner variant), but it is said. Only a package with no compatible covered release is
 * refused (`update_batch_incompatible`, the rule its newest covered release fails, as before); a plan with a refusal
 * is never installed.
 */
final readonly class PackageBatchPlanner
{
    public function __construct(private PackageUpdateLicence $licence)
    {
    }

    /** @param list<string> $only take only these packages (all installed ones when empty) */
    public function plan(PackageList $list, InstalledPackages $installed, array $only = []): PackageBatchPlan
    {
        $refusals = [];
        $names = [];
        foreach ($only as $name) {
            if (!isset($installed->versions[$name]) && $list->of($name) === []) {
                $refusals[] = self::incompatible($name, 'not installed and not in the package list');
            }
            $names[$name] = true;
        }
        if ($only === []) {
            foreach ($list->releases as $release) {
                if (isset($installed->versions[$release->package])) {
                    $names[$release->package] = true;
                }
            }
        }
        ksort($names, SORT_STRING);

        $held = [];
        /** @var array<string,list<PackageRelease>> $candidates package => newer releases the licence covers, newest first */
        $candidates = [];
        foreach (array_keys($names) as $name) {
            $releases = $list->of($name);
            $open = array_filter($releases, static fn (PackageRelease $release): bool => !$release->isPaid());
            if ($open !== []) {
                // The product's own packages come with the product (owner variant A): asked for by name, it is a refusal.
                if (in_array($name, $only, true)) {
                    $refusals[] = ['reason' => 'update_batch_open_package', 'package' => $name, 'requirement' => 'distribution open: updated with the product'];
                }
                $releases = array_values(array_filter($releases, static fn (PackageRelease $release): bool => $release->isPaid()));
                if ($releases === []) {
                    continue;
                }
            }
            if (!isset($installed->versions[$name])) {
                // Not installed: only here because it was asked for by name; any release of it is «newer».
                $newer = $releases;
            } else {
                $current = VersionConstraint::normalize($installed->versions[$name]);
                if ($current === null) {
                    if ($releases !== []) {
                        $refusals[] = self::incompatible($name, 'installed version ' . $installed->versions[$name] . ' is not a release number');
                    }
                    continue;
                }
                $newer = array_values(array_filter($releases, static fn (PackageRelease $release): bool => version_compare($release->version, $current, '>')));
            }
            $covered = array_values(array_filter($newer, fn (PackageRelease $release): bool => !$release->isPaid() || $this->licence->refusal($name, $release->releasedAt) === null));
            if ($newer !== [] && ($covered[0] ?? null) !== $newer[0]) {
                $held[] = $this->held($name, $newer, (string) $this->licence->refusal($name, $newer[0]->releasedAt));
            }
            if ($covered !== []) {
                $candidates[$name] = $covered;
            }
        }

        // A closed package the site's capabilities name but does not have yet (matrix 18): its newest release is only
        // installed by name (`--only`), yet when the licence does not cover it the site says why, never nothing.
        // The newest covered release that fits the site is `available` (installed with `--only=<package>`).
        $available = [];
        if ($only === []) {
            // Matrix 17: a closed package in the list that the site has no right to (no own «updates until» row) is said as
            // an addon to try or buy, never offered to install (`update_batch_addon_not_licensed`).
            $offered = $this->licence->packages();
            foreach ($list->releases as $release) {
                if ($release->isPaid() && !isset($installed->versions[$release->package]) && !in_array($release->package, $offered, true)
                    && $this->licence->refusal($release->package, $release->releasedAt) === SiteLicensingUpdateLicence::NOT_LICENSED) {
                    $offered[] = $release->package;
                }
            }
            foreach ($offered as $name) {
                if (isset($names[$name]) || isset($installed->versions[$name])) {
                    continue;
                }
                $releases = array_values(array_filter($list->of($name), static fn (PackageRelease $release): bool => $release->isPaid()));
                if ($releases === []) {
                    continue;
                }
                $covered = array_values(array_filter($releases, fn (PackageRelease $release): bool => $this->licence->refusal($name, $release->releasedAt) === null));
                if (($covered[0] ?? null) !== $releases[0]) {
                    $held[] = $this->held($name, $releases, (string) $this->licence->refusal($name, $releases[0]->releasedAt));
                }
                $after = self::after($installed, [], [], $name);
                foreach ($covered as $release) {
                    if ($this->unmet($release, $installed, $after, []) === []) {
                        $available[] = ['package' => $name, 'version' => $release->version, 'how' => '--only=' . $name];
                        break;
                    }
                }
            }
            usort($held, static fn (array $a, array $b): int => strcmp($a['package'], $b['package']));
        }

        // Every package at its newest covered release; one that does not fit moves down, never up, until nothing moves.
        $index = array_fill_keys(array_keys($candidates), 0);
        $none = [];
        $unmet = [];
        do {
            $moved = false;
            foreach ($candidates as $name => $releases) {
                if (isset($none[$name])) {
                    continue;
                }
                $after = self::after($installed, $candidates, $index, $name);
                for ($i = $index[$name]; $i < count($releases); $i++) {
                    $failed = $this->unmet($releases[$i], $installed, $after, $index);
                    if ($failed === []) {
                        break;
                    }
                    $unmet[$name][$i] = $failed;
                }
                if ($i === count($releases)) {
                    // No covered release fits: the newest stays, so the check below refuses it as before.
                    $none[$name] = true;
                    $i = 0;
                }
                if ($i !== $index[$name]) {
                    $index[$name] = $i;
                    $moved = true;
                }
            }
        } while ($moved);

        $chosen = [];
        $skipped = [];
        foreach ($candidates as $name => $releases) {
            $chosen[] = $releases[$index[$name]];
            if (isset($none[$name])) {
                continue;
            }
            for ($i = 0; $i < $index[$name]; $i++) {
                $skipped[] = [
                    'package' => $name, 'version' => $releases[$i]->version, 'reason' => 'update_batch_newer_incompatible',
                    'requirement' => implode('; ', $unmet[$name][$i] ?? ['does not fit']),
                ];
            }
        }

        return new PackageBatchPlan($list, $chosen, $held, [...$refusals, ...$this->check($chosen, $installed)], $skipped, $available);
    }

    /**
     * Checks exactly these releases against the release folder: newer than installed (or not installed yet), covered
     * by the licence, compatible after the batch. Used by {@see plan()} and again by the cycle right before it starts.
     *
     * @param list<PackageRelease> $releases
     * @return list<array{reason:string, package:string, requirement:string}>
     */
    public function check(array $releases, InstalledPackages $installed): array
    {
        $refusals = [];
        // The rules of other packages see a package that came with the product release at the product version.
        $after = [];
        foreach (array_keys($installed->versions) as $name) {
            $after[$name] = (string) $installed->ruleVersion($name);
        }
        $batch = [];
        foreach ($releases as $release) {
            $after[$release->package] = $release->version;
            $batch[$release->package] = true;
        }
        foreach ($releases as $release) {
            $name = $release->package;
            if (!$release->isPaid()) {
                $refusals[] = ['reason' => 'update_batch_open_package', 'package' => $name, 'requirement' => 'distribution open: updated with the product'];
                continue;
            }
            if (isset($installed->versions[$name])) {
                $current = VersionConstraint::normalize($installed->versions[$name]);
                if ($current === null) {
                    $refusals[] = self::incompatible($name, 'installed version ' . $installed->versions[$name] . ' is not a release number');
                    continue;
                }
                if (version_compare($release->version, $current, '<=')) {
                    $refusals[] = self::incompatible($name, $release->version . ' is not newer than installed ' . $current);
                    continue;
                }
            } elseif (is_dir($installed->releaseDirectory . '/vendor/' . $name) || is_link($installed->releaseDirectory . '/vendor/' . $name)) {
                $refusals[] = self::incompatible($name, 'vendor/' . $name . ' is in the release but not in installed.json');
                continue;
            }
            if ($release->isPaid() && ($reason = $this->licence->refusal($name, $release->releasedAt)) !== null) {
                $refusals[] = ['reason' => 'update_batch_licence_ended', 'package' => $name, 'requirement' => self::licenceRequirement($reason, $release)];
                continue;
            }
            if (!VersionConstraint::satisfies($installed->productVersion, $release->requiresLarena)) {
                $refusals[] = self::incompatible($name, 'larena ' . $release->requiresLarena . ' (the site runs ' . $installed->productVersion . ')');
            }
            foreach ($release->requiresPackages as $dependency => $rule) {
                $refusals = [...$refusals, ...self::rule($name, $dependency, $rule, $after, $installed)];
            }
        }
        // A package an earlier batch installed keeps its own rules against the packages this batch replaces.
        foreach ($installed->requirements as $name => $rules) {
            if (isset($batch[$name])) {
                continue;
            }
            foreach ($rules['packages'] as $dependency => $rule) {
                if (isset($batch[$dependency])) {
                    $refusals = [...$refusals, ...self::rule($name, $dependency, $rule, $after, $installed)];
                }
            }
        }

        return $refusals;
    }

    /**
     * The versions the rules of `$except`'s candidates are checked against: installed (a built-in package at the
     * product version), every other package at its current pick.
     *
     * @param array<string,list<PackageRelease>> $candidates
     * @param array<string,int>                  $index
     * @return array<string,string>
     */
    private static function after(InstalledPackages $installed, array $candidates, array $index, string $except): array
    {
        $after = [];
        foreach (array_keys($installed->versions) as $name) {
            $after[$name] = (string) $installed->ruleVersion($name);
        }
        foreach ($candidates as $name => $releases) {
            if ($name !== $except) {
                $after[$name] = $releases[$index[$name]]->version;
            }
        }

        return $after;
    }

    /**
     * The rules one release fails against the versions after the batch: its own `requires.larena` and
     * `requires.packages`, and the rules of installed packages outside the batch on it.
     *
     * @param array<string,string> $after
     * @param array<string,int>    $index the packages of the batch
     * @return list<string>
     */
    private function unmet(PackageRelease $release, InstalledPackages $installed, array $after, array $index): array
    {
        $failed = [];
        if (!VersionConstraint::satisfies($installed->productVersion, $release->requiresLarena)) {
            $failed[] = 'larena ' . $release->requiresLarena . ' (the site runs ' . $installed->productVersion . ')';
        }
        foreach ($release->requiresPackages as $dependency => $rule) {
            foreach (self::rule($release->package, $dependency, $rule, $after, $installed) as $refusal) {
                $failed[] = $refusal['requirement'];
            }
        }
        foreach ($installed->requirements as $name => $rules) {
            $rule = $rules['packages'][$release->package] ?? null;
            if ($name !== $release->package && !isset($index[$name]) && is_string($rule) && !VersionConstraint::satisfies($release->version, $rule)) {
                $failed[] = $name . ' needs ' . $release->package . ' ' . $rule;
            }
        }

        return $failed;
    }

    /**
     * @param array<string,string> $after
     * @return list<array{reason:string, package:string, requirement:string}>
     */
    private static function rule(string $package, string $dependency, string $rule, array $after, ?InstalledPackages $installed = null): array
    {
        // Not installed by that name, but an installed package replaces or provides it in an allowed version (Composer).
        if (!isset($after[$dependency]) && $installed?->provider($dependency, $rule) !== null) {
            return [];
        }
        if (!isset($after[$dependency])) {
            return [self::incompatible($package, $dependency . ' ' . $rule . ' (not installed)')];
        }
        if (!VersionConstraint::satisfies($after[$dependency], $rule)) {
            return [self::incompatible($package, $dependency . ' ' . $rule . ' (would be ' . $after[$dependency] . ')')];
        }

        return [];
    }

    /** @return array{reason:string, package:string, requirement:string} */
    private static function incompatible(string $package, string $requirement): array
    {
        return ['reason' => 'update_batch_incompatible', 'package' => $package, 'requirement' => $requirement];
    }

    /**
     * The releases the licence does not cover, as one line: `update_batch_updates_ended` when they came out after the
     * package's «updates until» (renew), `update_batch_licence_needed` when the licence gives no updates for it at all
     * (no main licence with updates, no licensing, a closed licence). `from` is the first held release (the oldest
     * the licence does not cover), `version` the newest: «0.1.1 и новее» when they differ.
     *
     * @param list<PackageRelease> $releases newer releases of the package, newest first
     * @return array{package:string, version:string, from:string, reason:string, requirement:string, updates_until:?string}
     */
    private function held(string $package, array $releases, string $reason): array
    {
        $uncovered = array_values(array_filter($releases, fn (PackageRelease $release): bool => $this->licence->refusal($package, $release->releasedAt) !== null));
        $newest = $uncovered[0] ?? $releases[0];
        $until = $reason === 'updates_period_ended' ? $this->licence->updatesUntil($package) : null;

        return [
            'package' => $package, 'version' => $newest->version, 'from' => ($uncovered[count($uncovered) - 1] ?? $newest)->version,
            'reason' => match ($reason) {
                'updates_period_ended' => 'update_batch_updates_ended',
                SiteLicensingUpdateLicence::NOT_LICENSED => AddonOffer::REASON,
                default => 'update_batch_licence_needed',
            },
            'requirement' => self::licenceRequirement($reason, $newest),
            'updates_until' => $until?->format('Y-m-d'),
        ];
    }

    private static function licenceRequirement(string $reason, PackageRelease $release): string
    {
        return $reason . ' (' . $release->version . ' released ' . $release->releasedAt->format('Y-m-d') . ')';
    }
}
