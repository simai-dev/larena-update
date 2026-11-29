<?php

declare(strict_types=1);

namespace Larena\UpdateClient\Packages;

use DateTimeImmutable;
use Larena\Licensing\Catalog\CapabilityCatalog;
use Larena\Licensing\Site\SiteLicensing;
use Throwable;

/**
 * The licence answer from `larena/licensing`: {@see SiteLicensing::allowsUpdate()} over the site's signed snapshot.
 * Without the licensing package in the site ({@see $licensing} null) no paid update is allowed
 * (`licensing_unavailable`): the site cannot tell. The packages the snapshot's capabilities name come from the
 * capability catalog (the shipped one unless the site gives its own).
 */
final readonly class SiteLicensingUpdateLicence implements PackageUpdateLicence
{
    public function __construct(private ?SiteLicensing $licensing, private ?CapabilityCatalog $catalog = null)
    {
    }

    public function refusal(string $package, DateTimeImmutable $releasedAt): ?string
    {
        if ($this->licensing === null) {
            return 'licensing_unavailable';
        }
        $decision = $this->licensing->allowsUpdate($package, $releasedAt);

        return $decision->allowed ? null : $decision->reasonCode;
    }

    public function updatesUntil(string $package): ?DateTimeImmutable
    {
        return $this->licensing?->updatesUntil($package);
    }

    public function packages(): array
    {
        if ($this->licensing === null) {
            return [];
        }
        try {
            $status = $this->licensing->status();
            if (!$status->capabilitiesCount() || $status->snapshot === null) {
                return [];
            }
            $catalog = $this->catalog ?? CapabilityCatalog::shipped();
            $packages = [];
            foreach ([...$status->snapshot->capabilities, ...array_keys($status->snapshot->trials)] as $capability) {
                $entry = $catalog->get((string) $capability);
                if ($entry !== null && !$entry->isFree()) {
                    $packages[$entry->package] = true;
                }
            }
        } catch (Throwable) {
            return [];
        }
        $packages = array_keys($packages);
        sort($packages, SORT_STRING);

        return $packages;
    }
}
