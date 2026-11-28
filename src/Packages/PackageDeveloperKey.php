<?php

declare(strict_types=1);

namespace Larena\UpdateClient\Packages;

/**
 * The partner developer key for closed package downloads (Specs §5.6, Larena Server contract S5 of 2026-11-28): the
 * update server accepts `Authorization: Bearer ldk_…` instead of the site key for the closed packages the key's signed
 * access lists. Asked only for a closed package from an HTTPS source; never shown or logged.
 */
interface PackageDeveloperKey
{
    /** The developer key to send for this closed package, or null to send the site key as before. */
    public function bearer(string $package): ?string;

    /**
     * Null, or why the download is refused before anything is asked: the package would need the developer key (the
     * site's licence does not cover it) but its access is missing, has ended or was revoked —
     * `update_developer_access_missing`, `update_developer_access_expired`, `update_developer_access_revoked`.
     */
    public function refusal(string $package): ?string;
}
