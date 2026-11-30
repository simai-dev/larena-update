<?php

declare(strict_types=1);

namespace Larena\UpdateClient\Packages;

use Illuminate\Contracts\Translation\Translator;
use Larena\Licensing\Catalog\CapabilityCatalog;
use Larena\Licensing\Catalog\CatalogCapability;
use Throwable;

/**
 * What the site says of a closed package it has no right to (matrix 17): «Нет права на дополнение «Чат»» with
 * «Попробовать 14 дней» (only when the capability catalog makes its function trial eligible, with its `trial_days`) and
 * «Купить», never «нет лицензии». The addon is the package's function in larena/licensing's capability catalog (the
 * shipped one unless given): its `package_baseline` capability, else its first paid one; its title is the catalog's
 * `title_key`. The actions are the admin's own: the trial is «Дополнения»' POST `larena.admin.addons.trial` with the
 * capability, buying is «Дополнения» (`/admin/addons`, the shop links are there); in the console the trial is
 * `php artisan larena:licensing:trial <capability>`.
 */
final readonly class AddonOffer
{
    public const string REASON = 'update_batch_addon_not_licensed';

    public const string TRIAL_ROUTE = 'larena.admin.addons.trial';

    public const string ADDONS_PATH = '/admin/addons';

    private const string WORDS = 'larena-update-client::integrity.addon.';

    public function __construct(
        public string $package,
        public string $capability,
        public string $titleKey,
        public ?int $trialDays,
    ) {
    }

    /** The addon of a closed package from the capability catalog; null when the catalog names none for it. */
    public static function of(string $package, ?CapabilityCatalog $catalog = null): ?self
    {
        try {
            $catalog ??= CapabilityCatalog::shipped();
            $found = null;
            foreach ($catalog->all() as $capability) {
                if (!$capability instanceof CatalogCapability || $capability->package !== $package || $capability->isFree()) {
                    continue;
                }
                if ($found === null || ($capability->kind === 'package_baseline' && $found->kind !== 'package_baseline')) {
                    $found = $capability;
                }
            }
        } catch (Throwable) {
            return null;
        }
        if ($found === null) {
            return null;
        }
        $days = $found->trialEligible ? ($found->trialDays ?? 14) : null;

        return new self($package, $found->id, $found->titleKey, $days !== null && $days > 0 ? $days : null);
    }

    /** The addon's title in the site's language; the package name when the catalog's words are not there. */
    public function title(?Translator $translator): string
    {
        if ($translator === null) {
            return $this->package;
        }
        try {
            $title = $translator->get($this->titleKey);
        } catch (Throwable) {
            return $this->package;
        }

        return is_string($title) && $title !== '' && $title !== $this->titleKey ? $title : $this->package;
    }

    /** «Нет права на дополнение «Чат»». */
    public function sentence(?Translator $translator): string
    {
        $title = $this->title($translator);

        return self::words($translator, 'not_licensed', ['title' => $title], 'No right to the addon «' . $title . '»');
    }

    /** «Попробовать 14 дней» or null when the addon has no trial. */
    public function trialLabel(?Translator $translator): ?string
    {
        if ($this->trialDays === null) {
            return null;
        }
        $fallback = 'Try ' . $this->trialDays . ' days';
        if ($translator === null) {
            return $fallback;
        }
        try {
            $text = $translator->choice(self::WORDS . 'try', $this->trialDays, ['days' => $this->trialDays]);
        } catch (Throwable) {
            return $fallback;
        }

        return $text !== '' && $text !== self::WORDS . 'try' ? $text : $fallback;
    }

    public function buyLabel(?Translator $translator): string
    {
        return self::words($translator, 'buy', [], 'Buy');
    }

    /**
     * The sentence with its actions in plain text, for the console: «Нет права на дополнение «Чат». Попробовать 14 дней:
     * php artisan larena:licensing:trial larena.capability.chat.base. Купить: /admin/addons.»
     */
    public function text(?Translator $translator): string
    {
        $parts = [$this->sentence($translator)];
        if (($trial = $this->trialLabel($translator)) !== null) {
            $parts[] = $trial . ': php artisan larena:licensing:trial ' . $this->capability;
        }
        $parts[] = $this->buyLabel($translator) . ': ' . self::ADDONS_PATH;

        return implode('. ', $parts) . '.';
    }

    /**
     * For a screen and `--json`: the addon, its title, the sentence and the actions (`trial` only with a trial: the
     * admin route and the capability to post; `buy`: «Дополнения»).
     *
     * @return array{package:string, capability:string, title:string, text:string, trial:?array{label:string, route:string, capability:string, days:int, command:string}, buy:array{label:string, path:string}}
     */
    public function toArray(?Translator $translator): array
    {
        $trial = $this->trialLabel($translator);

        return [
            'package' => $this->package,
            'capability' => $this->capability,
            'title' => $this->title($translator),
            'text' => $this->sentence($translator),
            'trial' => $trial === null || $this->trialDays === null ? null : [
                'label' => $trial, 'route' => self::TRIAL_ROUTE, 'capability' => $this->capability, 'days' => $this->trialDays,
                'command' => 'php artisan larena:licensing:trial ' . $this->capability,
            ],
            'buy' => ['label' => $this->buyLabel($translator), 'path' => self::ADDONS_PATH],
        ];
    }

    /** @param array<string,string|int> $replace */
    private static function words(?Translator $translator, string $key, array $replace, string $fallback): string
    {
        if ($translator === null) {
            return $fallback;
        }
        try {
            $text = $translator->get(self::WORDS . $key, $replace);
        } catch (Throwable) {
            return $fallback;
        }

        return is_string($text) && $text !== '' && $text !== self::WORDS . $key ? $text : $fallback;
    }
}
