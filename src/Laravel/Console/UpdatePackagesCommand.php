<?php

declare(strict_types=1);

namespace Larena\UpdateClient\Laravel\Console;

use DateTimeImmutable;
use Illuminate\Contracts\Translation\Translator;
use Larena\Licensing\Site\SiteDataAccess;
use Larena\UpdateClient\Enums\UpdateCycleState;
use Larena\UpdateClient\Laravel\SiteUpdateClient;
use Larena\UpdateClient\Packages\InstalledPackages;
use Larena\UpdateClient\Packages\PackageBatch;
use Larena\UpdateClient\Packages\PackageBatchPlan;
use Larena\UpdateClient\Packages\PackageBatchPlanner;
use Larena\UpdateClient\Packages\PackageBatchRefused;
use Larena\UpdateClient\Release\ReleaseDirectory;
use RuntimeException;
use Throwable;

/**
 * Package updates as one batch (owner variant D, 2026-11-25). Without `--apply` it only shows the batch the signed
 * package list offers this site: the packages that would change (the highest compatible release the licence covers,
 * {@see PackageBatchPlanner}), the closed packages whose newer releases the licence does not cover (`held`, one line
 * each with why: `update_batch_licence_needed` or `update_batch_updates_ended` with the date, also for a package the
 * site's capabilities name but does not have yet, matrix 18; from the first held release: «0.1.1 и новее»), the
 * packages the site's capabilities name and the licence covers but the site does not have (`available`, with
 * `--only=<package>`: installed only when asked by name), the newer releases
 * skipped because they do not fit the site (`skipped`, one line each with the unmet rule), and why a batch cannot go. With `--apply` it downloads the archives and installs the batch in one update cycle
 * (copy, new release folder, switch, health check, automatic rollback). `larena:update:status` and
 * `larena:update:rollback` see the batch as one cycle. An addon installed again after `larena:update:remove` (same or
 * newer version) is taken off larena/licensing's «removed, data kept» list, so editing comes back on the same data.
 */
final class UpdatePackagesCommand extends UpdateCommand
{
    protected $signature = 'larena:update:packages
        {--apply : Install the batch (otherwise only show it)}
        {--only=* : Take only these packages (vendor/name)}
        {--actor= : Existing active administrator subject_ref (the site copy checks it); required with --apply}
        {--idempotency-key= : Repeat a request safely; generated when omitted}
        {--json : Render a machine-readable result}';

    protected $description = 'Show or install the package updates this site may take, as one batch with one copy and automatic rollback.';

    public function handle(SiteUpdateClient $client, SiteDataAccess $data): int
    {
        return $this->respond(function () use ($client, $data): array {
            $apply = (bool) $this->option('apply');
            $actor = $apply ? $this->actor() : null;
            $only = array_values(array_filter(array_map('trim', (array) $this->option('only')), static fn (string $name): bool => $name !== ''));
            $installedVersion = $client->installedVersion();
            $source = $client->packageSource();
            try {
                [$listBytes, $signatureBytes, $from] = $source->list();
                $state = $client->packageListState();
                $list = $client->packageListVerifier()->verify($listBytes, $signatureBytes, $client->channel(), new DateTimeImmutable(), $state->seen());
                $state->see($list->listVersion);
            } catch (PackageBatchRefused $refused) {
                return ['status' => 'refused', 'reason' => $refused->getMessage(), 'installed' => $installedVersion, 'refusals' => $refused->refusals];
            } catch (Throwable $exception) {
                return ['status' => 'failed', 'reason' => self::reason($exception), 'installed' => $installedVersion, 'source_errors' => $source->errors()];
            }
            $release = $client->installedRelease();
            $installed = InstalledPackages::read($client->siteRoot() . '/releases/' . ReleaseDirectory::id($release), $installedVersion);
            $plan = (new PackageBatchPlanner($client->packageLicence()))->plan($list, $installed, $only);
            $payload = self::plan($plan, $installed) + ['installed' => $installedVersion, 'release' => $release, 'source' => $from];
            $payload['held'] = array_map(fn (array $held): array => $held + ['text' => self::heldText($held, $this->translator())], $payload['held']);
            $payload['available'] = array_map(fn (array $new): array => $new + ['text' => self::availableText($new, $this->translator())], $payload['available']);
            if ($plan->refused()) {
                return ['status' => 'refused', 'reason' => $plan->refusals[0]['reason']] + $payload;
            }
            if ($plan->empty()) {
                return ['status' => 'up_to_date'] + $payload;
            }
            if (!$apply || $actor === null) {
                return ['status' => 'available'] + $payload;
            }

            $key = trim((string) $this->option('idempotency-key'));
            if ($key === '') {
                $key = 'packages:' . $list->listVersion . ':' . bin2hex(random_bytes(8));
            } elseif (preg_match('/\A[A-Za-z0-9][A-Za-z0-9:._-]{2,127}\z/D', $key) !== 1) {
                throw new RuntimeException('update_idempotency_key_invalid');
            }
            $archives = [];
            try {
                foreach ($plan->releases as $package) {
                    $archives[$package->package] = $source->download($package, $from);
                }
            } catch (Throwable $exception) {
                return ['status' => 'failed', 'reason' => self::reason($exception)] + $payload;
            }
            $preflight = $client->preflight();
            $cycle = $client->cycle($actor, $preflight)->applyCandidate(
                $client->batchRequest($plan, $actor, $key),
                $client->packageCandidate(new PackageBatch($listBytes, $signatureBytes, $plan->selection(), $archives)),
                $client->channel(),
            );
            if ($cycle->state === UpdateCycleState::Completed) {
                foreach ($plan->releases as $package) {
                    if (!isset($installed->versions[$package->package])) {
                        $data->addonInstalled($package->package);
                    }
                }
                try {
                    $source->forget();
                } catch (Throwable) {
                    // A leftover download folder is cleaned on the next run; the batch itself is installed.
                }
            }

            return ['status' => $cycle->state->value, 'idempotency_key' => $key, 'notes' => $preflight->notes()] + self::cycle($cycle) + $payload;
        }, function (array $payload): array {
            $lines = [];
            $status = (string) $payload['status'];
            if (isset($payload['cycle_id'])) {
                $lines[] = 'Package batch ' . ($payload['from'] ?? '?') . ' → ' . ($payload['to'] ?? '?') . ': ' . self::describeState($status) . '.';
                if (isset($payload['failed_step'])) {
                    $lines[] = 'Failed step: ' . $payload['failed_step'] . ' (' . ($payload['reason'] ?? 'unknown') . ').';
                } elseif (isset($payload['reason'])) {
                    $lines[] = 'Reason: ' . $payload['reason'] . '.' . (($text = $this->explain((string) $payload['reason'])) !== null ? ' ' . $text : '');
                }
            } elseif ($status === 'up_to_date') {
                $lines[] = 'No package updates for this site in list ' . ($payload['list_version'] ?? '?') . '.';
            } elseif ($status === 'available') {
                $lines[] = 'Package updates in list ' . $payload['list_version'] . ' (valid until ' . $payload['list_expires_at'] . '), one batch:';
            } else {
                $lines[] = 'The package batch cannot be installed: ' . ($payload['reason'] ?? 'unknown') . '.';
                if (($text = $this->explain((string) ($payload['reason'] ?? ''))) !== null) {
                    $lines[] = $text;
                }
            }
            foreach ((array) ($payload['packages'] ?? []) as $package) {
                $lines[] = '  ' . $package['package'] . ' ' . $package['from'] . ' → ' . $package['to'] . ' (' . $package['released_at'] . ($package['paid'] ? ', paid' : '') . ')';
            }
            foreach ((array) ($payload['held'] ?? []) as $held) {
                $lines[] = '  held: ' . ($held['text'] ?? self::heldText($held, $this->translator()));
            }
            foreach ((array) ($payload['available'] ?? []) as $new) {
                $lines[] = '  ' . ($new['text'] ?? self::availableText($new, $this->translator()));
            }
            foreach ((array) ($payload['skipped'] ?? []) as $skipped) {
                $lines[] = '  skipped: ' . $skipped['package'] . ' ' . $this->newerIncompatible($skipped['version'], $skipped['requirement']);
            }
            foreach ((array) ($payload['refusals'] ?? []) as $refusal) {
                $lines[] = '  ' . $refusal['package'] . ': ' . $refusal['reason'] . ' — ' . $refusal['requirement'];
            }
            if ($status === 'available') {
                $lines[] = 'Install it with: php artisan larena:update:packages --apply --actor=<administrator subject_ref>';
            }
            if (isset($payload['cycle_id'])) {
                $lines[] = 'Cycle: ' . $payload['cycle_id'] . '. Details: php artisan larena:update:status';
            }

            return $lines;
        }, ['up_to_date', 'available', UpdateCycleState::Completed->value]);
    }

    /** @return array<string,mixed> */
    private static function plan(PackageBatchPlan $plan, InstalledPackages $installed): array
    {
        $packages = [];
        foreach ($plan->releases as $release) {
            $packages[] = [
                'package' => $release->package,
                'from' => $installed->versions[$release->package] ?? 'new',
                'to' => $release->version,
                'released_at' => $release->releasedAt->format('Y-m-d'),
                'paid' => $release->isPaid(),
                'backward_incompatible_migrations' => $release->backwardIncompatibleMigrations,
            ];
        }

        return [
            'list_version' => $plan->list->listVersion,
            'list_expires_at' => $plan->list->expiresAt->format(DATE_ATOM),
            'packages' => $packages,
            'held' => $plan->held,
            'skipped' => $plan->skipped,
            'available' => $plan->available,
            'refusals' => $plan->refusals,
        ];
    }

    /**
     * Why a closed package release is held, in the site's language (matrix 18): «larena/chat 0.1.2: нужна основная
     * лицензия с обновлениями», «larena/chat 0.1.1 вышла после окончания обновлений 28.11.2026 — продлите».
     *
     * @param array<string,mixed> $held
     */
    public static function heldText(array $held, ?Translator $translator): string
    {
        $package = (string) $held['package'];
        $version = (string) $held['version'];
        $from = (string) ($held['from'] ?? $version);
        $newer = $from !== $version;
        $until = is_string($held['updates_until'] ?? null) ? $held['updates_until'] : null;
        $ended = ($held['reason'] ?? null) === 'update_batch_updates_ended';
        $named = $package . ' ' . $from . ($newer ? ' and newer' : '');
        $fallback = $ended
            ? $named . ' came out after updates ended on ' . ($until ?? '?') . ' — renew them'
            : $named . ': a main licence with updates is needed';
        if ($translator === null) {
            return $fallback;
        }
        $key = 'larena-update-client::integrity.held.' . ($ended ? 'update_batch_updates_ended' : 'update_batch_licence_needed') . ($newer ? '_newer' : '');
        try {
            $date = $until === null ? '?' : (str_starts_with((string) $translator->getLocale(), 'ru') ? implode('.', array_reverse(explode('-', $until))) : $until);
            $text = $translator->get($key, ['package' => $package, 'version' => $from, 'until' => $date]);
        } catch (Throwable) {
            return $fallback;
        }

        return is_string($text) && $text !== $key && $text !== '' ? $text : $fallback;
    }

    /**
     * «доступно новое: larena/chat 0.1.0 (поставить: --only=larena/chat)» in the site's language (matrix 18).
     *
     * @param array{package:string, version:string, how:string} $available
     */
    public static function availableText(array $available, ?Translator $translator): string
    {
        $replace = ['package' => $available['package'], 'version' => $available['version'], 'how' => $available['how']];
        $fallback = 'new: ' . $replace['package'] . ' ' . $replace['version'] . ' (install with ' . $replace['how'] . ')';
        if ($translator === null) {
            return $fallback;
        }
        $key = 'larena-update-client::integrity.available';
        try {
            $text = $translator->get($key, $replace);
        } catch (Throwable) {
            return $fallback;
        }

        return is_string($text) && $text !== $key && $text !== '' ? $text : $fallback;
    }

    private function translator(): ?Translator
    {
        try {
            $translator = isset($this->laravel) && $this->laravel->bound('translator') ? $this->laravel->make('translator') : null;
        } catch (Throwable) {
            return null;
        }

        return $translator instanceof Translator ? $translator : null;
    }

    /** «0.1.2 вышла, но не подходит: нужна larena/storage >=99 (would be 1.7.5)» in the site's language. */
    private function newerIncompatible(string $version, string $requirement): string
    {
        $fallback = $version . ' is out but does not fit: it needs ' . $requirement;
        if (!isset($this->laravel) || !$this->laravel->bound('translator')) {
            return $fallback;
        }
        $key = 'larena-update-client::integrity.newer_incompatible';
        try {
            $text = $this->laravel->make('translator')->get($key, ['version' => $version, 'requirement' => $requirement]);
        } catch (Throwable) {
            return $fallback;
        }

        return is_string($text) && $text !== $key && $text !== '' ? $text : $fallback;
    }
}
