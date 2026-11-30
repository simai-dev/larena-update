<?php

declare(strict_types=1);

namespace Larena\UpdateClient\Packages;

use DateTimeImmutable;
use Larena\Licensing\Catalog\CapabilityCatalog;
use Larena\Licensing\Site\LicensingState;
use Larena\Licensing\Site\SiteLicensing;
use Throwable;

/**
 * The licence answer from `larena/licensing`: {@see SiteLicensing::allowsUpdate()} over the site's signed snapshot,
 * and the package's own `updates_until` row in that snapshot (`*` never covers a closed package: {@see NOT_LICENSED}).
 * Without the licensing package in the site ({@see $licensing} null) no paid update is allowed
 * (`licensing_unavailable`): the site cannot tell. The packages the snapshot's capabilities name come from the
 * capability catalog (the shipped one unless the site gives its own).
 */
final readonly class SiteLicensingUpdateLicence implements PackageUpdateLicence
{
    /** The update server's reason for a closed package without its own «updates until» row (matrix 17). */
    public const string NOT_LICENSED = 'package_not_licensed';

    public function __construct(private ?SiteLicensing $licensing, private ?CapabilityCatalog $catalog = null)
    {
    }

    public function refusal(string $package, DateTimeImmutable $releasedAt): ?string
    {
        if ($this->licensing === null) {
            return 'licensing_unavailable';
        }
        $decision = $this->licensing->allowsUpdate($package, $releasedAt);
        if (!$decision->allowed) {
            return $decision->reasonCode;
        }
        // Matrix 17 (update server c8f1360): `updates_until['*']` is the product's own releases and never covers a closed
        // package; only the package's own row is its right (the registration server writes one for every capability it
        // gives, a running trial's too). Without it the server refuses the archive (`package_not_licensed`), so the site
        // does not offer it. A test address keeps its own answer (development).
        try {
            $status = $this->licensing->status();
        } catch (Throwable) {
            return 'licensing_unavailable';
        }
        if ($status->state !== LicensingState::Development && $status->snapshot !== null
            && !array_key_exists($package, $status->snapshot->updatesUntil)) {
            return self::NOT_LICENSED;
        }

        return null;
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
