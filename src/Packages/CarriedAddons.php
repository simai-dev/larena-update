<?php

declare(strict_types=1);

namespace Larena\UpdateClient\Packages;

use Larena\UpdateClient\Release\VerifiedRelease;

/**
 * The addons a set update carries into its new release ({@see AddonCarry::check()}): the signed set release, every
 * addon's checked package release (the installed one, or a compatible newer one the server offers) with its checked
 * archive, the set's Composer files with the addons in them, and the release folder this becomes.
 */
final readonly class CarriedAddons
{
    /**
     * @param list<PackageRelease> $releases
     * @param array<string,string> $archives  package => checked archive
     * @param array<string,string> $generated the set's Composer files with the addons (path => bytes)
     * @param array<string,string> $replaced  package => the installed version a newer one replaces
     */
    public function __construct(
        public VerifiedRelease $set,
        public string $releaseId,
        public array $releases,
        public array $archives,
        public array $generated,
        public int $listVersion,
        public array $replaced = [],
    ) {
    }

    /** `vendor/name@version` of every carried addon, for the journal. */
    public function named(): string
    {
        return implode(',', array_map(static fn (PackageRelease $release): string => $release->key(), $this->releases));
    }
}
