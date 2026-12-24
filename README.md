# Larena Licensing

Runtime licensing layer that decides which package, bundle and capability features are available to a site, with signed entitlement snapshots, trial restrictions, subscription/expiration policies, environment-aware licenses, limits and explainable locks.

## The site's licence (owner decisions 2026-11-25)

Code asks for a right to a function, `SiteLicensing::allows('telephony.ai_voice')` (or the `LicensingRuntime`
contract), never for a plan. Paid or free is catalog data: the signed snapshot lists what the site has, the shipped
capability catalog makes its `free` functions free for everyone, and `larena-licensing.free_capabilities` adds the
site's own.

- **Catalog.** `resources/catalog/capabilities.json` is generated from the Specs capability registry
  (`specs/capabilities/registry.json`: id, package, tier, trial, area, what a function needs, always on; capabilities
  it marks `planned` are left out) by `composer run catalog:refresh`; sites have no Specs checkout. `composer run catalog:check`
  (in the quality gate) checks it, its words in `resources/lang/{en,ru}/capabilities.php`, and that it matches a fresh
  build when Specs is found (skipped without it). `Catalog\SiteCapabilities` is the read model for screens: every
  function with its words, package, tier, trial (and `trial_days`, its length from the registry) and the site's decision (`allowed`, `development`, `needs_licence`).

- **Snapshot.** The registration server's envelope `{"entitlement": "<exact bytes>", "signature": "{\"key_id\",\"signature\"}"}`,
  Ed25519 over the exact bytes; the update server hands the same envelope to the site at `GET <source>/entitlement`.
  The entitlement is `larena.entitlement` schema_version 1 (`snapshot_key`, `site`, `product`, `status`,
  `capabilities`, `issued_at`, `valid_until`) with optional site fields: `site_hosts` (addresses the snapshot is for),
  `updates_until` (`{"<package>|*": "<ATOM date>"}`) and `fresh_until` (how long it stays fresh; at most a year),
  and `trials` (`{"<capability>": "<ATOM end>"}`: the exact end of each trial that alone holds a listed
  capability). The trial end shown for a function is `trials[<capability>]`, else, while the status is `trial`, `fresh_until`.
  `limits` (`{"<limit id>": <count>}`, e.g. `{"storage.records": 1000}`) is what the plan allows at most; a limit it
  does not name is not limited. `downgraded_at` (ATOM) is when the main licence moved to an offer with lower limits:
  the downgrade grace period starts there (else at the first sight above the limit); a later one restarts it.
- **Keys.** `config/larena-entitlement-keys.php` of the site plus `LARENA_LICENSING_TRUSTED_KEYS` (`id=base64,…`);
  revoked ids (`LARENA_LICENSING_REVOKED_KEY_IDS`, and the update client's) win. Not the release keys: the snapshot
  key is online, the release key offline.
- **Rules.** The states (`active`, `stale`, `expired`, `suspended`, `revoked`, `missing`, `invalid`, `development`), licence end (variant C),
  test addresses and the trial are shared rules: they live in Specs only, see [Shared rules](#shared-rules). Here:
  anything not allowed is denied with a reason code (`snapshot_missing`, `licensing_signature_invalid`,
  `licensing_key_revoked`, `licence_suspended`, `licence_revoked`, `capability_not_entitled`, `trial_ended`, …). A suspended or
  revoked licence closes every paid addon in «Дополнения» (`closed`, `closed_reason`) and puts a danger item in the bar.
- **Data (matrices 20, 26).** `Site\SiteDataAccess` answers on the server, before a write, what may be done with a
  function's data; nothing is ever dropped, reading and export are always allowed. A removed addon
  (`addonRemoved($package)`, written by the update client's `larena:update:remove`) is read-only (`addon_removed`) until
  its package is installed again (`addonInstalled`), which brings editing back on the same data. Above a plan limit
  counted by the owning package (`Site\SiteUsage::register('<limit id>', fn (): int => …)`) everything works through
  the grace period (`downgrade_grace_days`, 30, configuration data) with a warning (`plan_downgrade_grace`), then
  creating and editing are refused (`plan_limit_exceeded`), deleting stays; at the limit one more is `plan_limit_reached`.
  Write routes take the middleware `larena.licensing.write:<capability>[,<limit>[,<operation>]]` (403 or back with the
  words); services call `assertWrite()` (`Site\SiteDataReadOnly`). The alert bar says «Дополнение удалено — данные
  сохранены, только чтение» and «Тариф понижен: через N дней сверх лимита — только чтение» with «Дополнения».
- **Developer key (Specs §5.6).** A partner developer key `ldk_…` makes the site a development copy (reason
  `developer_key`, state `development`) beside the test addresses (`Site\AnyDevelopmentAccess` over
  `Site\DeveloperKeyAccess` and `Site\TestAddresses`: either gives development). The site sends `POST <source>/developer`
  with the key only as `Authorization: Bearer` and no body; the answer `{"access": "<exact bytes>", "signature":
  "{\"key_id\",\"signature\"}"}` is a `larena.developer-access` schema_version 1 (`developer_id`, `client`, `product`,
  `packages` vendor/name or `*`, `state`, `issued_at`, `valid_until`) signed by an entitlement key the site trusts for its
  snapshot. Development only while it verifies, names this product, says `active` and is before `valid_until` (the
  clock set back gains nothing); else `DeveloperAccessState` `expired`, `revoked`, `unknown` or `invalid` with the code
  of the failed check. A server refusal about the key (`developer_key_revoked`, `_expired`, `_unknown`, `_required`)
  drops the kept access at once; a server trouble keeps it until its end. `DeveloperKeyAccess::keyFor($package)` hands
  the key to the update client for the closed packages the access lists. `Site\SiteDeveloperKey` is the admin card
  «Ключ разработчика» (state, developer, packages, valid until, enter or replace, «Забыть ключ»), words in
  `larena-licensing::licensing.licence.developer.*` and `.reasons.*`.
- **Store.** Files in `storage/app/larena/licensing/`: `snapshot.json` (the kept snapshot), `site-key` (a key entered in
  the admin, 0600; `LARENA_UPDATE_SITE_KEY` stands over it), `addons.json` (the addon list), `removed-addons.json`
  (removed addons, data kept), `last-refusal.json` (why the site last did not get its licence: code and time, until an
  answer is accepted), `downgrades.json` (since when the site is above each limit), `developer-key` (the
  developer key, 0600, never in `.env` or a config cache) and `developer-access.json` (its signed access); no table, no
  migration.
- **Commands.** `larena:licensing:refresh` (daily through the scheduler while the site has a site key or a developer
  key; the update client's sources, site key and timeouts; with a developer key its access too), `larena:licensing:load
  <file>` (sites without network; the file must name the site's address), `larena:licensing:status` (with `developer`:
  state, developer_id, packages, valid_until), `larena:licensing:trial <capability>`, `larena:licensing:developer-key
  [<key>] [--forget]` (keeps the key, asks for its access at once; without the argument the key is asked for without
  echo). They print codes only, never a key.
- **Trial («Попробовать бесплатно»).** `SiteTrial::request($capability)` sends `POST <source>/trial` with the refresh's
  sources and site key and JSON `{"capability": "<id>"}`, verifies the answer exactly like a refresh and keeps it only
  when it verifies. Only for a paid function the catalog marks `trial_eligible`; others, a test address (no trial
  needed) and a site without a key are answered without a request. Every reason has words in ru and en
  (`larena-licensing::licensing.trial.reasons.*`). The admin's «Возможности сайта» and the installer call it.
- **Admin.** The state goes to the admin's alert bar (`larena/licensing`); the public site never changes. The admin's
  section «Лицензия и обновления» reads `Site\SiteLicence` (the state and dates, the last refusal, on a
  development copy the kept licence for showing only, «Обновить сейчас», a snapshot file,
  the site key, never shown back), `Site\SiteCoupon` (`POST <source>/coupon` with `{"code"}`, Larena Server's shape of
  2026-11-26; sent only after an ordinary refresh was accepted and kept, else `coupon_not_sent` and the coupon is
  unspent; the answer verified like a refresh; a refusal it does not know is `coupon_refused_code` with the server's
  code in `detail` (`coupon_redeem_refused_code` at the redemption), never a lost connection; no answer to the redemption, or
  `registration_unavailable` there, is `coupon_redeem_unanswered`, and `license_signature_invalid` there is
  `coupon_answer_refused`: the coupon may
  be spent) and `Site\SiteAddons` (`GET <source>/addons`, `larena.addon-list`,
  kept in a file; each addon's state decided again from the signed snapshot). Words: `larena-licensing::licensing.licence.*`.

## Shared rules

Shared knowledge lives only in Larena Specs (owner decision 2026-11-26, variant C). `docs/specs-links.json` names the
Specs sections this package relies on, read at one Specs commit; `composer run specs-links:check` (in the quality gate)
checks that each still exists and has not changed since. When Specs changes a linked section, read it, change the
package if needed and move `specs_commit` forward. The main source is `docs/architecture/larena-licensing-updates-purchase.md`.

Canonical specifications are in `simai/larena-specs`.
