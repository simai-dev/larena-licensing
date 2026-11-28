<?php

declare(strict_types=1);

// Larena Licensing on the site (owner decisions 2026-11-25): one signed entitlement snapshot is the site's only
// source of rights. Code asks for a right to a function; what is paid or free is catalog data.
return [
    // The product the snapshot must name (the update client's LARENA_UPDATE_PRODUCT).
    'product' => env('LARENA_UPDATE_PRODUCT', 'larena'),

    /*
     * Public Ed25519 keys that may sign an entitlement snapshot: key id => base64 of the 32-byte public key. The
     * distribution ships them in the site's `config/larena-entitlement-keys.php` (same format) and they are added
     * to these. A site or a test stand adds its own in `.env`: LARENA_LICENSING_TRUSTED_KEYS=id=base64,id2=base64.
     * A list of its own, not the release keys: the snapshot key is online on the registration server, the release
     * key is offline, and an online key must never be able to sign code.
     */
    'trusted_keys' => \Larena\Licensing\Site\TrustedKeys::parse(env('LARENA_LICENSING_TRUSTED_KEYS')),

    // Key ids no longer trusted even when listed (the update client's revoked ids count too).
    'revoked_key_ids' => array_values(array_filter(array_map('trim', explode(',', (string) env('LARENA_LICENSING_REVOKED_KEY_IDS', ''))))),

    // Catalog data: the shipped catalog (resources/catalog/capabilities.json, from the Specs registry) makes every
    // `free` capability free for every site, without a snapshot. This list is the site's own addition to it: making a
    // function free is data here or in the registry, not code. Paid, trial and enterprise ones need the snapshot.
    'free_capabilities' => [],

    // The kept snapshot; empty: storage/app/larena/licensing/snapshot.json (outside the web root, shared by releases).
    'snapshot_path' => env('LARENA_LICENSING_SNAPSHOT_PATH'),

    // The site key entered in the admin («Лицензия и обновления»); empty: storage/app/larena/licensing/site-key (0600).
    // LARENA_UPDATE_SITE_KEY in `.env` stands over it.
    'site_key_path' => env('LARENA_LICENSING_SITE_KEY_PATH'),

    // The partner developer key (`ldk_…`, Specs §5.6) entered in the admin or with `larena:licensing:developer-key`;
    // empty: storage/app/larena/licensing/developer-key (0600). Never set in `.env`: a config cache would hold it.
    'developer_key_path' => env('LARENA_LICENSING_DEVELOPER_KEY_PATH'),
    // The key's signed access from `POST <source>/developer`; empty: storage/app/larena/licensing/developer-access.json.
    'developer_access_path' => env('LARENA_LICENSING_DEVELOPER_ACCESS_PATH'),

    // The addon list kept from Larena Server's `GET <source>/addons`; empty: storage/app/larena/licensing/addons.json.
    'addons_path' => env('LARENA_LICENSING_ADDONS_PATH'),

    // Matrix 20: addons whose code was removed and whose data is kept read-only; empty: storage/app/larena/licensing/removed-addons.json.
    'removed_addons_path' => env('LARENA_LICENSING_REMOVED_ADDONS_PATH'),

    // Matrix 26, plan downgrade: above a limit of the snapshot (`limits`) everything still works this many days with a
    // warning, then creation and editing above the limit are refused; reading, deleting and export stay. Owner data
    // (2026-11-28: 30 days), not code. Since when the site is above each limit: storage/app/larena/licensing/downgrades.json.
    'downgrade_grace_days' => (int) env('LARENA_LICENSING_DOWNGRADE_GRACE_DAYS', 30),
    'downgrades_path' => env('LARENA_LICENSING_DOWNGRADES_PATH'),

    // «Купить» when an addon names no shop page of its own: the external shop's address (https), or empty for coupons only.
    'shop_url' => env('LARENA_LICENSING_SHOP_URL'),

    // The site's own address the test-address rule and the snapshot's `site_hosts` read; empty: app.url (APP_URL).
    'site_url' => env('LARENA_LICENSING_SITE_URL'),

    // The daily refresh (`larena:licensing:refresh` through the site's scheduler), when the site has a site key or a
    // developer key (its access is asked for again).
    // Sources, the site key and timeouts are the update client's (`update-client.sources`, `.site_key`, `.download`).
    'refresh' => [
        'daily_at' => env('LARENA_LICENSING_REFRESH_AT', '04:17'),
    ],
];
