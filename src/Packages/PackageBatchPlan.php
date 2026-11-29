<?php

declare(strict_types=1);

namespace Larena\UpdateClient\Packages;

/**
 * What a site may take from a package list now ({@see PackageBatchPlanner::plan()}):
 *
 * - {@see $releases} — the batch: for each package the highest release that is newer, that the licence covers
 *   (closed packages) and that fits the rest of the site after the batch ({@see PackageBatchPlanner});
 * - {@see $held} — closed packages with newer releases the licence does not cover: `update_batch_updates_ended`
 *   (out after `updates_until`, the date given) or `update_batch_licence_needed` (no updates in the licence at all),
 *   installed ones and those the site's capabilities name; they stay as they are, the rest of the batch can still go;
 * - {@see $skipped} — releases above the chosen one that the licence covers but that do not fit the site
 *   (`update_batch_newer_incompatible`, naming the version and the unmet rule): reported, not a refusal;
 * - {@see $available} — closed packages the site's capabilities name but does not have, with the newest covered
 *   release that fits: installed only when asked by name (`how`: `--only=<package>`), never by the batch itself;
 * - {@see $refusals} — why the batch as a whole cannot go (`update_batch_incompatible`, naming the package and the
 *   rule). A plan with refusals is never installed.
 */
final readonly class PackageBatchPlan
{
    /**
     * @param list<PackageRelease>                                                  $releases
     * @param list<array{package:string, version:string, from:string, reason:string, requirement:string, updates_until:?string}> $held
     * @param list<array{reason:string, package:string, requirement:string}>        $refusals
     * @param list<array{package:string, version:string, reason:string, requirement:string}> $skipped
     */
    public function __construct(
        public PackageList $list,
        public array $releases,
        public array $held,
        public array $refusals,
        public array $skipped = [],
        /** @var list<array{package:string, version:string, how:string}> */
        public array $available = [],
    ) {
    }

    public function refused(): bool
    {
        return $this->refusals !== [];
    }

    public function empty(): bool
    {
        return $this->releases === [];
    }

    /** @return array<string,string> package => version of the batch, sorted by package */
    public function selection(): array
    {
        $selection = [];
        foreach ($this->releases as $release) {
            $selection[$release->package] = $release->version;
        }
        ksort($selection, SORT_STRING);

        return $selection;
    }
}
