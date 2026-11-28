<?php

declare(strict_types=1);

namespace Larena\Licensing\Laravel\Console;

use Illuminate\Console\Command;
use Larena\Licensing\Site\SiteDataAccess;
use Larena\Licensing\Site\SiteDeveloperKey;
use Larena\Licensing\Site\SiteLicensing;
use Larena\Licensing\Site\SnapshotRefused;
use Larena\Licensing\Site\SnapshotSource;
use Larena\Licensing\Site\SnapshotStore;

/**
 * `larena:licensing:refresh`: asks the update source for this site's signed snapshot with the site key and keeps it
 * when it verifies. Prints the state and reason codes only — never the key, the snapshot or the signature. A failure
 * keeps the last good snapshot. After a refresh it looks at the counted plan limits, so a downgrade's grace period
 * starts even on a site whose admin nobody opens.
 *
 * With a partner developer key kept, it asks for the key's signed access too (`developer_key=…` line, Specs §5.6); a
 * site with only a developer key (no site key) refreshes just that.
 */
final class LicensingRefreshCommand extends Command
{
    protected $signature = 'larena:licensing:refresh';

    protected $description = 'Fetch the signed entitlement snapshot of this site and keep it.';

    public function handle(SiteLicensing $licensing, SnapshotSource $source, SiteDataAccess $data, SiteDeveloperKey $developer): int
    {
        $developerOk = true;
        if ($developer->overview()['key_set']) {
            $result = $developer->refresh();
            $developerOk = $result->done;
            $line = LicensingDeveloperKeyCommand::summary($result, $developer->overview());
            if ($result->done) {
                $this->info($line);
            } else {
                $this->error($line);
            }
            if (!$source->hasSiteKey()) {
                return $developerOk ? self::SUCCESS : self::FAILURE;
            }
        }

        return $this->snapshot($licensing, $source, $data) && $developerOk ? self::SUCCESS : self::FAILURE;
    }

    private function snapshot(SiteLicensing $licensing, SnapshotSource $source, SiteDataAccess $data): bool
    {
        try {
            $snapshot = $licensing->accept($source->fetch(), SnapshotStore::REFRESH);
        } catch (SnapshotRefused $refused) {
            $this->error('licensing_refresh_refused_snapshot: ' . $refused->reason());

            return false;
        } catch (\RuntimeException $failure) {
            try {
                $licensing->markSeen();
            } catch (\RuntimeException) {
                // The kept snapshot stays as it is; the refresh failure is what matters here.
            }
            $this->error($failure->getMessage());

            return false;
        }
        $status = $licensing->status();
        // A lower plan limit starts its grace period on the first sight: the daily refresh looks even when nobody opens the admin.
        $over = count($data->overLimits());
        $this->info('state=' . $status->state->value . ' reason=' . $status->reasonCode . ' licence=' . $snapshot->licenceStatus
            . ' capabilities=' . count($snapshot->capabilities) . ' over_limits=' . $over);

        return true;
    }
}
