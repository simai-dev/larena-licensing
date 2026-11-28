<?php

declare(strict_types=1);

namespace Larena\Licensing\Laravel\Console;

use Illuminate\Console\Command;
use Larena\Licensing\Site\DeveloperKeyAccess;
use Larena\Licensing\Site\SiteLicensing;

/**
 * `larena:licensing:status`: the state, the reason and the dates as JSON, without keys or signatures; `developer` is the
 * partner developer key's access (state, developer_id, packages, valid_until), never the key.
 */
final class LicensingStatusCommand extends Command
{
    protected $signature = 'larena:licensing:status';

    protected $description = 'Show the licence state of this site.';

    public function handle(SiteLicensing $licensing): int
    {
        $status = $licensing->status()->toArray();
        // The site binds the developer key with the package's provider; a container without it shows the licence only.
        if ($this->laravel->bound(DeveloperKeyAccess::class)) {
            $status['developer'] = $this->laravel->make(DeveloperKeyAccess::class)->status()->toArray();
        }
        $this->line((string) json_encode($status, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return self::SUCCESS;
    }
}
