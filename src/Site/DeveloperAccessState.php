<?php

declare(strict_types=1);

namespace Larena\Licensing\Site;

/**
 * Where the site's partner developer key stands (Specs §5.6), for diagnostics and the admin card «Ключ разработчика».
 *
 * - `none`: no developer key is kept;
 * - `missing`: a key is kept, but no access has been fetched for it yet (or the server could not be reached at once);
 * - `active`: a verified access of this product, `state: active`, before its `valid_until` — the site is a
 *   development copy (reason `developer_key`) and closed packages of `packages` come with the key;
 * - `expired`: past `valid_until`, or the server says the key ended (`developer_key_expired`);
 * - `revoked`: the access or the server says the key was revoked (`developer_key_revoked`);
 * - `unknown`: the server does not know the key (`developer_key_unknown`: mistyped, another product's);
 * - `invalid`: the kept access does not verify (signature, signer, format, other product).
 *
 * Only `active` gives development.
 */
enum DeveloperAccessState: string
{
    case None = 'none';
    case Missing = 'missing';
    case Active = 'active';
    case Expired = 'expired';
    case Revoked = 'revoked';
    case Unknown = 'unknown';
    case Invalid = 'invalid';
}
