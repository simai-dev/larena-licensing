<?php

declare(strict_types=1);

namespace Larena\Licensing\Laravel\Console;

use Illuminate\Console\Command;
use Larena\Licensing\Site\LicenceActionResult;
use Larena\Licensing\Site\SiteDeveloperKey;

/**
 * `larena:licensing:developer-key [<key>] [--forget]`: keeps a partner developer key (Specs §5.6), asks the update
 * server for its signed access at once and prints the state: developer, packages, until when — never the key. Without
 * the argument the key is asked for without echo (so it stays out of the shell history). `--forget` removes the key and
 * its access.
 */
final class LicensingDeveloperKeyCommand extends Command
{
    protected $signature = 'larena:licensing:developer-key
        {key? : the developer key ldk_…; asked for without echo when left out}
        {--forget : remove the developer key and its access}';

    protected $description = 'Keep a partner developer key, fetch and verify its access, or forget it.';

    public function handle(SiteDeveloperKey $developer): int
    {
        if ($this->option('forget') === true) {
            return $this->report($developer->forget(), $developer);
        }
        $key = $this->argument('key');
        if (!is_string($key) || trim($key) === '') {
            $key = $this->secret('Developer key (ldk_…)');
        }

        return $this->report($developer->enter(is_string($key) ? $key : ''), $developer);
    }

    private function report(LicenceActionResult $result, SiteDeveloperKey $developer): int
    {
        $this->line(self::summary($result, $developer->overview()));
        $words = $this->laravel->make('translator')->get($result->wordsKey(), ['detail' => $result->detail]);
        if (is_string($words) && $words !== $result->wordsKey()) {
            $this->line($words);
        }

        return $result->done ? self::SUCCESS : self::FAILURE;
    }

    /**
     * One line of codes for the console and logs: the action's outcome and the access, never the key.
     *
     * @param array{state: string, reason_code: string, developer_id: ?string, packages: list<string>, valid_until: ?string} $overview
     */
    public static function summary(LicenceActionResult $result, array $overview): string
    {
        return 'developer_key=' . ($result->done ? 'done' : 'refused') . ' reason=' . $result->reasonCode
            . ($result->detail !== '' ? ' detail=' . $result->detail : '')
            . ' state=' . $overview['state'] . ' access=' . $overview['reason_code']
            . ($overview['developer_id'] !== null ? ' developer_id=' . $overview['developer_id'] : '')
            . ($overview['packages'] !== [] ? ' packages=' . implode(',', $overview['packages']) : '')
            . ($overview['valid_until'] !== null ? ' valid_until=' . $overview['valid_until'] : '');
    }
}
