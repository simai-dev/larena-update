<?php

declare(strict_types=1);

namespace Larena\UpdateClient\Laravel;

use Closure;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Larena\UpdateClient\Enums\UpdateCycleState;
use Larena\UpdateClient\Packages\InstalledPackages;
use Larena\UpdateClient\Packages\PackageBatch;
use Larena\UpdateClient\Release\ReleaseDirectory;
use Larena\UpdateClient\Release\ReleasePointer;
use Larena\UpdateClient\Solutions\InstalledSolutions;
use Larena\UpdateClient\Solutions\SolutionCandidate;
use Larena\UpdateClient\Solutions\SolutionFolder;
use Larena\UpdateClient\Solutions\SolutionOperations;
use Larena\UpdateClient\Solutions\SolutionPlan;
use Larena\UpdateClient\Solutions\SolutionRefused;
use Larena\UpdateClient\Solutions\SolutionRights;
use Larena\UpdateClient\Solutions\SolutionSiteContent;
use Larena\UpdateClient\Solutions\SolutionVerifier;
use RuntimeException;
use Throwable;

/**
 * The solutions of this site (§14 stage 4), the one code `larena:solution:check|install|rollback` and the admin's queue
 * jobs (`update.solution.install`, `update.solution.rollback`, «Лицензия и обновления» → «Решения») run:
 *
 * - check (S1–S2): signature, shape, product, settings, rights, a clean site, packages — every refusal together,
 *   nothing written;
 * - install (S3): the check again, the checked files kept as the cycle's copy, ONE recorded cycle (site copy → missing
 *   packages as one batch → SitePack → declared settings → health), automatic rollback naming a failed step; an addon
 *   the solution brings leaves larena/licensing's «removed, data kept» list;
 * - rollback (S4): the code, the database and the files from the copy the install took, then the «сверка».
 *
 * Codes only in the answers: never a key, a path of the server or an exception text.
 */
final readonly class SolutionInstall implements SolutionOperations
{
    /** @param (Closure(string): void)|null $addonInstalled larena/licensing's SiteDataAccess::addonInstalled() */
    public function __construct(
        private SiteUpdateClient $client,
        private SolutionRights $rights,
        private SolutionSiteContent $content,
        private ?Closure $addonInstalled = null,
    ) {
    }

    /** The site's own readers: the licence's rights, the storage content, larena/licensing's data access. */
    public static function fromContainer(Container $app): self
    {
        $make = static function (string $class) use ($app): ?object {
            try {
                return class_exists($class) && $app->bound($class) ? $app->make($class) : null;
            } catch (Throwable) {
                return null;
            }
        };
        $addonInstalled = null;
        if (class_exists(\Larena\Licensing\Site\SiteDataAccess::class)) {
            $addonInstalled = static function (string $package) use ($app): void {
                $app->make(\Larena\Licensing\Site\SiteDataAccess::class)->addonInstalled($package);
            };
        }

        return new self(
            $app->make(SiteUpdateClient::class),
            new SiteSolutionRights(
                $make(\Larena\Licensing\Site\SiteLicensing::class),
                $make(\Larena\Licensing\Catalog\CapabilityCatalog::class),
                $make(\Larena\Licensing\Site\SiteAddons::class),
                self::translator($app),
            ),
            new StorageSolutionSiteContent(static function () use ($app): ConnectionInterface {
                /** @var DatabaseManager $database */
                $database = $app->make(DatabaseManager::class);

                return $database->connection();
            }),
            $addonInstalled,
        );
    }

    private static function translator(Container $app): ?\Illuminate\Contracts\Translation\Translator
    {
        try {
            $translator = $app->bound('translator') ? $app->make('translator') : null;
        } catch (Throwable) {
            return null;
        }

        return $translator instanceof \Illuminate\Contracts\Translation\Translator ? $translator : null;
    }

    public function siteRoot(): string
    {
        return $this->client->siteRoot();
    }

    public function check(string $path): array
    {
        return $this->checked($path)[1];
    }

    /**
     * The plan of the solution at `$path`, or the refusal payload.
     *
     * @return array{0: ?SolutionPlan, 1: array<string,mixed>, 2: InstalledPackages}
     */
    public function checked(string $path): array
    {
        $client = $this->client;
        $installedVersion = $client->installedVersion();
        $release = $client->installedRelease();
        $installed = InstalledPackages::read($client->siteRoot() . '/releases/' . ReleaseDirectory::id($release), $installedVersion);
        try {
            $plan = $client->solutionCheck($this->rights, $this->content)->check($path, $installed, $client->packageListReader());
        } catch (SolutionRefused $refused) {
            return [null, ['status' => 'refused', 'reason' => $refused->getMessage(), 'installed' => $installedVersion, 'refusals' => $refused->refusals], $installed];
        }

        return [$plan, ['status' => 'planned', 'installed' => $installedVersion] + $plan->toArray(), $installed];
    }

    public function install(string $path, string $actor, string $idempotencyKey = ''): array
    {
        if ($idempotencyKey !== '' && preg_match('/\A[A-Za-z0-9][A-Za-z0-9:._-]{2,127}\z/D', $idempotencyKey) !== 1) {
            throw new RuntimeException('update_idempotency_key_invalid');
        }
        $client = $this->client;
        [$plan, $payload, $installed] = $this->checked($path);
        if ($plan === null) {
            return $payload;
        }
        $solution = $plan->solution;
        if ($idempotencyKey === '') {
            $idempotencyKey = 'solution:' . $solution->id . ':' . $solution->version . ':' . bin2hex(random_bytes(8));
        }
        $request = $client->solutionRequest($solution, $actor, $idempotencyKey);

        // The packages the site lacks: the signed list again, the archives downloaded before the cycle.
        $packages = null;
        $source = null;
        if ($plan->install !== []) {
            $source = $client->packageSource();
            try {
                [$listBytes, $signatureBytes, $from] = $source->list();
                $archives = [];
                $selection = [];
                foreach ($plan->install as $release) {
                    $archives[$release->package] = $source->download($release, $from);
                    $selection[$release->package] = $release->version;
                }
            } catch (Throwable $exception) {
                return ['status' => 'failed', 'reason' => ReleaseInstall::reason($exception), 'failed_step' => 'download'] + $payload;
            }
            $packages = $client->packageCandidate(new PackageBatch($listBytes, $signatureBytes, $selection, $archives));
        }

        // The cycle installs from a kept copy of the checked files, never from the folder given.
        [, , $directory] = SolutionVerifier::files($path);
        $kept = SolutionFolder::keep($solution, $directory, $client->siteRoot(), $request->cycleId());
        $candidate = new SolutionCandidate(new SolutionVerifier($client->verifier()), $kept, $solution->sha256, $packages,
            $client->solutionContent(), $actor, $plan->declared);
        $preflight = $client->preflight();
        $cycle = $client->cycle($actor, $preflight)->applyCandidate($request, $candidate, $client->channel());
        if ($cycle->state === UpdateCycleState::Completed) {
            foreach ($plan->install as $release) {
                if (!isset($installed->versions[$release->package]) && $this->addonInstalled !== null) {
                    ($this->addonInstalled)($release->package);
                }
            }
            try {
                $source?->forget();
            } catch (Throwable) {
                // A leftover download folder is cleaned on the next run; the solution itself is installed.
            }
        }

        return ['status' => $cycle->state->value, 'idempotency_key' => $idempotencyKey, 'notes' => $preflight->notes()] + ReleaseInstall::cycle($cycle) + $payload;
    }

    public function rollback(string $id, ?string $actor): array
    {
        $client = $this->client;
        $solution = InstalledSolutions::find($client->store()->latest(100), $id);
        if ($solution === null) {
            return ['status' => 'refused', 'reason' => 'solution_not_installed', 'solution' => $id];
        }
        $payload = ['solution' => $solution['id'], 'version' => $solution['version'], 'cycle_id' => $solution['cycle_id'],
            'installed_at' => $solution['installed_at'], 'installed_by' => $solution['actor'], 'from' => $solution['to'], 'to' => $solution['from']];
        if ($solution['backup_ref'] === null) {
            return ['status' => 'refused', 'reason' => 'solution_backup_missing'] + $payload;
        }
        if ($actor === null) {
            return ['status' => 'planned', 'warnings' => ['records_after_update_lost']] + $payload;
        }
        if (!$client->backupExists($actor, $solution['backup_ref'])) {
            return ['status' => 'refused', 'reason' => 'solution_backup_missing'] + $payload;
        }
        $outcome = $client->cycle($actor)->rollback($solution['cycle_id'], $solution['revision'], true);
        $result = ['status' => $outcome->snapshot->state->value, 'warnings' => $outcome->warnings] + ReleaseInstall::cycle($outcome->snapshot) + $payload;
        if ($outcome->snapshot->state === UpdateCycleState::RolledBack) {
            $result += $this->reconcile($solution['cycle_id'], (string) $solution['from']);
        }

        return $result;
    }

    public function installed(): array
    {
        return InstalledSolutions::from($this->client->store()->latest(100));
    }

    /**
     * «Сверка» after the rollback: the release before the install runs, and the place the kept solution's SitePack
     * filled holds none of the site's own records again.
     *
     * @return array{reconcile: string, reconcile_left: list<string>}
     */
    private function reconcile(string $cycleId, string $before): array
    {
        $client = $this->client;
        $left = [];
        if ((new ReleasePointer($client->siteRoot()))->current() !== $before) {
            $left[] = 'release';
        }
        try {
            [$bytes, $signature, $directory] = SolutionVerifier::files(SolutionFolder::of($client->siteRoot(), $cycleId));
            $kept = (new SolutionVerifier($client->verifier()))->verify($bytes, $signature, $client->installedVersion(), $directory);
            if ($kept->sitepack !== null) {
                foreach ($this->content->blockers($kept->sitepack['path']) as $blocker) {
                    $left[] = $blocker['label'] . ': ' . $blocker['records'];
                }
            }
        } catch (Throwable $exception) {
            $left[] = $exception instanceof RuntimeException && preg_match('/\A[a-z][a-z0-9_.-]{0,99}\z/D', $exception->getMessage()) === 1
                ? $exception->getMessage() : 'solution_reconcile_failed';
        }

        return ['reconcile' => $left === [] ? 'unchanged' : 'differs', 'reconcile_left' => $left];
    }
}
