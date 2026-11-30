<?php

declare(strict_types=1);

namespace Larena\Licensing\Catalog;

use Larena\Licensing\Site\SiteAddons;
use Larena\Licensing\Site\SiteLicensing;

/**
 * The functions this site knows now: the shipped catalog as the base, plus what the server names that it does not list
 * yet ({@see CapabilityCatalog::withServerKnown()}) — the kept signed snapshot (it changes after a refresh, a trial or a
 * coupon) and the kept addon list. Read again on each call, so a trial just granted is known at once.
 *
 * A small public read for other packages too (the update client, the admin): `catalog()` instead of the shipped one.
 */
final readonly class KnownCapabilities
{
    public function __construct(
        private CapabilityCatalog $shipped,
        private SiteLicensing $licensing,
        private ?string $addonsPath = null,
    ) {
    }

    /** The catalog the package ships, unchanged. */
    public function shipped(): CapabilityCatalog
    {
        return $this->shipped;
    }

    public function catalog(): CapabilityCatalog
    {
        $kept = $this->addonsPath === null ? null : SiteAddons::keptAt($this->addonsPath);

        return $this->shipped->withServerKnown($this->licensing->status()->snapshot, $kept['addons'] ?? []);
    }

    public function get(string $id): ?CatalogCapability
    {
        return $this->catalog()->get($id);
    }
}
