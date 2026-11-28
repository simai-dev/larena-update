<?php

declare(strict_types=1);

namespace Larena\UpdateClient\Laravel\Console;

use Larena\UpdateClient\Laravel\SiteUpdateClient;
use Larena\UpdateClient\Solutions\SolutionRefused;
use Larena\UpdateClient\Solutions\SolutionVerifier;
use RuntimeException;
use Throwable;

/**
 * `larena:solution:settings <kept solution folder> --key=… --actor=…` — the «settings» step of a solution install
 * (§14 stage 4, S3), run by the install cycle from the new release (`php <new release>/artisan …`), so the setting
 * definitions of the packages the solution brings are known. Not for people: `larena:solution:install` runs it.
 *
 * It verifies the signed `solution.json` again with this site's release keys (a solution that does not verify writes
 * nothing) and writes only the named keys — the ones the solution's packages declare — through larena/setting's
 * `ScopedSettings` (the owner of site settings: its checks, its audit and its history), at the installation's level.
 * A key the solution does not carry is `solution_setting_missing`; a key the settings refuse is
 * `solution_setting_refused` naming the key, never the value. Without larena/setting: `solution_settings_unsupported`.
 */
final class SolutionSettingsCommand extends UpdateCommand
{
    protected $signature = 'larena:solution:settings
        {path : The kept solution folder}
        {--key=* : A setting key to write (declared by the solution\'s packages)}
        {--actor= : The administrator subject_ref the settings are written as}
        {--json : Render a machine-readable result}';

    protected $description = 'Write a checked solution\'s declared settings (the install cycle runs it from the new release).';

    protected $hidden = true;

    public function handle(SiteUpdateClient $client): int
    {
        return $this->respond(function () use ($client): array {
            $actor = $this->actor();
            $keys = array_values(array_unique(array_filter(array_map('trim', (array) $this->option('key')), static fn (string $key): bool => $key !== '')));
            if ($keys === []) {
                throw new RuntimeException('solution_settings_none');
            }
            [$bytes, $signature, $directory] = SolutionVerifier::files((string) $this->argument('path'));
            try {
                $solution = (new SolutionVerifier($client->verifier()))->verify($bytes, $signature, $client->installedVersion(), $directory);
            } catch (SolutionRefused $refused) {
                return ['status' => 'failed', 'reason' => $refused->getMessage()];
            }
            $settingsClass = \Larena\Setting\Runtime\ScopedSettings::class;
            if (!class_exists($settingsClass) || !$this->laravel->bound($settingsClass)) {
                return ['status' => 'failed', 'reason' => 'solution_settings_unsupported'];
            }
            /** @var \Larena\Setting\Runtime\ScopedSettings $settings */
            $settings = $this->laravel->make($settingsClass);
            $written = [];
            foreach ($keys as $key) {
                if (!array_key_exists($key, $solution->settings)) {
                    return ['status' => 'failed', 'reason' => 'solution_setting_missing', 'key' => $key, 'written' => $written];
                }
                try {
                    $settings->put($key, $solution->settings[$key], $actor);
                } catch (Throwable) {
                    return ['status' => 'failed', 'reason' => 'solution_setting_refused', 'key' => $key, 'written' => $written];
                }
                $written[] = $key;
            }

            return ['status' => 'written', 'solution' => $solution->id, 'version' => $solution->version, 'written' => $written];
        }, static fn (array $payload): array => [($payload['status'] === 'written' ? 'Written: ' : 'Not written: ')
            . implode(', ', (array) ($payload['written'] ?? [])) . (isset($payload['reason']) ? ' (' . $payload['reason'] . (isset($payload['key']) ? ', ' . $payload['key'] : '') . ')' : '')], ['written']);
    }
}
