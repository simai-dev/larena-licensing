<?php

declare(strict_types=1);

namespace Larena\Licensing\Site;

use Closure;
use RuntimeException;

/**
 * The partner developer key as the admin card «Ключ разработчика» and `larena:licensing:developer-key` use it (Specs
 * §5.6): its state, developer, packages and until when the access holds; entering or replacing the key (kept, then the
 * access asked for at once), refreshing the access (the daily `larena:licensing:refresh` too) and «Забыть ключ».
 *
 * The key is written to {@see DeveloperKeyStore} and never shown again: {@see overview()} says only `key_set`. Every
 * action ends in a {@see LicenceActionResult} whose code has words in `licensing.licence.reasons` (ru, en).
 */
final readonly class SiteDeveloperKey
{
    /** Every reason an action can end with, each with words in ru and en. */
    public const array REASONS = [
        'developer_key_saved', 'developer_key_saved_not_checked', 'developer_access_refreshed', 'developer_key_forgotten',
        'developer_key_missing', 'developer_key_invalid', 'developer_key_unwritable', 'developer_access_unwritable',
        'developer_request_failed', 'developer_access_refused', 'licensing_source_missing',
        ...DeveloperKeyAccess::SERVER_REFUSALS,
    ];

    /** @param Closure(): SnapshotSource $source the update sources (the site key is not used) */
    public function __construct(
        private DeveloperKeyAccess $access,
        private DeveloperKeyStore $keys,
        private Closure $source,
        private SiteLicensing $licensing,
    ) {
    }

    /**
     * What the card shows. Dates are ATOM. Never the key.
     *
     * @return array{key_set: bool, state: string, reason_code: string, developer_id: ?string, client: ?string,
     *     packages: list<string>, issued_at: ?string, valid_until: ?string, development: bool}
     */
    public function overview(): array
    {
        $status = $this->access->status();

        return ['key_set' => $this->keys->has()] + $status->toArray() + ['development' => $status->active()];
    }

    /** Keeps the key (replacing one kept before, with its access) and asks for its access at once. */
    public function enter(#[\SensitiveParameter] string $key): LicenceActionResult
    {
        try {
            $this->keys->save($key);
        } catch (RuntimeException $failure) {
            return new LicenceActionResult(false, $failure->getMessage() === 'developer_key_invalid' ? 'developer_key_invalid' : 'developer_key_unwritable');
        }
        $this->access->forgetAccess();
        $this->licensing->reread();
        $result = $this->fetch('developer_key_saved');

        return !$result->done && $result->reasonCode === 'licensing_source_missing'
            ? new LicenceActionResult(false, 'developer_key_saved_not_checked') : $result;
    }

    /** The access of the kept key, asked for again (daily, and «Обновить» on the card). */
    public function refresh(): LicenceActionResult
    {
        return $this->keys->has() ? $this->fetch('developer_access_refreshed') : new LicenceActionResult(false, 'developer_key_missing');
    }

    /** «Забыть ключ»: the key and its access are removed. */
    public function forget(): LicenceActionResult
    {
        $this->access->forget();
        $this->licensing->reread();

        return new LicenceActionResult(true, 'developer_key_forgotten');
    }

    private function fetch(string $done): LicenceActionResult
    {
        $key = $this->keys->read();
        if ($key === null) {
            return new LicenceActionResult(false, 'developer_key_missing');
        }
        try {
            $answer = ($this->source)()->developer($key);
        } catch (DeveloperAccessRefused $refused) {
            // A refusal about the key itself ends the development copy at once; a server trouble keeps the kept access.
            try {
                $this->access->refused($refused->reason());
            } catch (DeveloperAccessRefused) {
                return new LicenceActionResult(false, 'developer_access_unwritable', true);
            }
            $this->licensing->reread();

            return new LicenceActionResult(false, in_array($refused->reason(), self::REASONS, true) ? $refused->reason() : 'developer_request_failed', true);
        } catch (RuntimeException $failure) {
            try {
                $this->access->markSeen();
            } catch (DeveloperAccessRefused) {
                // The kept access stays as it is; the failure of the request is what the person sees.
            }
            $code = $failure->getMessage();

            return new LicenceActionResult(false, $code === 'licensing_source_missing' ? $code : 'developer_request_failed', $code !== 'licensing_source_missing');
        }
        try {
            $this->access->accept($answer);
        } catch (DeveloperAccessRefused $refused) {
            return new LicenceActionResult(false, $refused->reason() === 'developer_access_unwritable' ? 'developer_access_unwritable' : 'developer_access_refused',
                true, $refused->reason());
        }
        $this->licensing->reread();

        return new LicenceActionResult(true, $done, true);
    }
}
