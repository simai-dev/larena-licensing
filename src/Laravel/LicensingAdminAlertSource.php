<?php

declare(strict_types=1);

namespace Larena\Licensing\Laravel;

use Closure;
use Illuminate\Http\Request;
use Larena\Admin\Alerts\AdminAlert;
use Larena\Admin\Alerts\AdminAlertAction;
use Larena\Admin\Alerts\AdminAlertLevel;
use Larena\Admin\Contracts\AdminAlertSource;
use Larena\Licensing\Site\LicensingAdminSignal;
use Larena\Licensing\Site\SiteDataAccess;
use Larena\Licensing\Site\SiteLicensing;
use Throwable;

/**
 * The licence in the admin's alert bar (owner decision 2026-11-05), for people who may change the site's settings:
 * «копия для разработки», «не удалось проверить лицензию», «лицензия закончилась», «лицензия приостановлена» and
 * «лицензия отозвана» (danger, never hidden), a refused snapshot; and the data
 * (matrices 20, 26): «Дополнение удалено — данные сохранены, только чтение», «Тариф понижен: через N дней сверх
 * лимита — только чтение», with «Дополнения» to install again, try or buy; and ended updates (matrix 10b): «Обновления для <name> закончились <date>»,
 * with «Продлить» to «Дополнения». Read from the kept files only; nothing is
 * fetched on a page.
 */
final readonly class LicensingAdminAlertSource implements AdminAlertSource
{
    /**
     * @param Closure(): SiteLicensing $licensing
     * @param Closure(Request): bool $mayAct
     * @param Closure(string, array<string,string>): string $text
     * @param (Closure(): SiteDataAccess)|null $data
     * @param (Closure(string): ?string)|null $route a route's relative address, null when the site has no such route
     * @param (Closure(int): string)|null $days the plural word for a number of days
     * @param (Closure(): list<array<string, mixed>>)|null $addons the addons «Дополнения» lists (SiteAddons::list()['addons'])
     * @param (Closure(string): string)|null $words a full lang key in words (an addon's catalog title, the product's name)
     */
    public function __construct(
        private Closure $licensing,
        private bool $hasSiteKey,
        private Closure $mayAct,
        private Closure $text,
        private ?Closure $data = null,
        private ?Closure $route = null,
        private ?Closure $days = null,
        private ?Closure $addons = null,
        private ?Closure $words = null,
    ) {
    }

    public function alerts(Request $request): array
    {
        if (!($this->mayAct)($request)) {
            return [];
        }
        $signals = [];
        $signal = LicensingAdminSignal::for(($this->licensing)()->status(), $this->hasSiteKey);
        if ($signal !== null) {
            $signals[] = $signal;
        }
        if ($this->data !== null) {
            try {
                $signals = [...$signals, ...LicensingAdminSignal::forData(($this->data)())];
            } catch (Throwable) {
                // The bar never breaks a page: the data's words are skipped when their files cannot be read.
            }
        }
        if ($this->addons !== null) {
            try {
                $signals = [...$signals, ...LicensingAdminSignal::forUpdates(($this->licensing)(), ($this->addons)())];
            } catch (Throwable) {
                // The bar never breaks a page: ended updates are skipped when the addon list cannot be read.
            }
        }

        $alerts = [];
        foreach ($signals as $signal) {
            $replace = $signal->replace;
            if (isset($replace['name_key'])) {
                $said = $this->words !== null ? ($this->words)($replace['name_key']) : '';
                if ($said !== '' && $said !== $replace['name_key']) {
                    $replace['name'] = $said;
                }
                unset($replace['name_key']);
            }
            if (isset($replace['limit'])) {
                $replace['limit'] = $this->limitName($replace['limit']);
            }
            if ($signal->days !== null) {
                $replace['days'] = (string) $signal->days;
                $replace['days_word'] = $this->days !== null ? ($this->days)($signal->days) : '';
            }
            $href = $signal->route !== null && $this->route !== null ? ($this->route)($signal->route) : null;
            $alerts[] = new AdminAlert(
                $signal->id,
                match ($signal->level) {
                    'info' => AdminAlertLevel::Info,
                    'danger' => AdminAlertLevel::Danger,
                    default => AdminAlertLevel::Warning,
                },
                ($this->text)($signal->textKey, $replace),
                ($this->text)('source', []),
                null,
                $href !== null ? new AdminAlertAction(($this->text)('actions.' . $signal->textKey, []), $href) : null,
            );
        }

        return $alerts;
    }

    private function limitName(string $id): string
    {
        $key = 'limits.' . $id;
        $name = ($this->text)($key, []);

        return $name === '' || str_ends_with($name, $key) ? $id : $name;
    }
}
