<?php

declare(strict_types=1);

namespace Larena\Licensing\Site;

/**
 * Whether this installation is a copy for development, which gets every capability without a snapshot (owner
 * decision 2026-11-25). The site binds {@see AnyDevelopmentAccess} over the partner developer key
 * ({@see DeveloperKeyAccess}, reason `developer_key`) and the test addresses ({@see TestAddresses}, reason
 * `development_address`): either gives development.
 */
interface DevelopmentAccess
{
    /** The reason code when the site is a development copy, else null. */
    public function reason(string $siteHost): ?string;
}
