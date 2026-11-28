<?php

declare(strict_types=1);

namespace Larena\UpdateClient\Packages;

use Larena\Licensing\Site\DeveloperAccessState;
use Larena\Licensing\Site\DeveloperKeyAccess;
use Larena\Licensing\Site\SiteLicensing;

/**
 * The developer key answer from `larena/licensing`: for a closed package the site's paid licence does not cover (no
 * «updates until» for it in the signed snapshot), the key of {@see DeveloperKeyAccess} while its verified access is
 * active and lists the package. Without a developer key nothing changes: the site key goes as before.
 */
final readonly class SiteDeveloperPackageKey implements PackageDeveloperKey
{
    public function __construct(private DeveloperKeyAccess $access, private ?SiteLicensing $licensing)
    {
    }

    public function bearer(string $package): ?string
    {
        return $this->licensed($package) ? null : $this->access->keyFor($package);
    }

    public function refusal(string $package): ?string
    {
        if ($this->licensed($package) || !$this->access->hasKey()) {
            return null;
        }
        $status = $this->access->status();
        if ($status->active()) {
            // A package the access does not list goes with the site key, as without a developer key.
            return null;
        }
        if ($status->access !== null && !$status->access->covers($package)) {
            return null;
        }

        return match ($status->state) {
            DeveloperAccessState::Expired => 'update_developer_access_expired',
            DeveloperAccessState::Revoked => 'update_developer_access_revoked',
            default => 'update_developer_access_missing',
        };
    }

    /** Whether the site's own licence names «updates until» for the package (then the site key is what counts). */
    private function licensed(string $package): bool
    {
        return $this->licensing?->updatesUntil($package) !== null;
    }
}
