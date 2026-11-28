<?php

declare(strict_types=1);

namespace Larena\Licensing\Laravel;

use Closure;
use Illuminate\Contracts\Translation\Translator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Larena\Licensing\Site\SiteDataAccess;
use Larena\Licensing\Site\SiteDataDecision;

/**
 * Route middleware `larena.licensing.write:<capability>[,<limit>[,<operation>]]` (matrices 20, 26): a write to a
 * function's data is refused on the server before the controller runs when {@see SiteDataAccess::write()} says no —
 * a removed addon, a function the licence does not hold, above a plan limit after the grace period. Reading (GET,
 * HEAD, OPTIONS) always passes; an export route does not take this middleware, so export stays available.
 *
 * A refusal changes nothing: JSON callers get 403 `{error, message, mode}`; a form goes back to its page with the words
 * in the session (`larena-licensing.refused`), or 403 with the words when there is no page to go back to.
 */
final readonly class LicensingWriteGuard
{
    public const string ALIAS = 'larena.licensing.write';
    public const string SESSION_KEY = 'larena-licensing.refused';

    public function __construct(private SiteDataAccess $data, private Translator $translator)
    {
    }

    public function handle(Request $request, Closure $next, string $capability, ?string $limit = null, ?string $operation = null): mixed
    {
        if (in_array($request->getMethod(), ['GET', 'HEAD', 'OPTIONS'], true)) {
            return $next($request);
        }
        $operation ??= $request->getMethod() === 'DELETE' ? SiteDataAccess::DELETE : SiteDataAccess::WRITE;
        $decision = $this->data->write($capability, $operation, $limit !== null && $limit !== '' ? $limit : null);
        if ($decision->allowed) {
            return $next($request);
        }
        $message = self::words($this->translator, $decision);
        if ($request->expectsJson()) {
            return new JsonResponse(['error' => $decision->reasonCode, 'message' => $message, 'mode' => $decision->mode], 403);
        }
        $back = (string) $request->headers->get('referer', '');
        $host = parse_url($back, PHP_URL_HOST);
        if ($back !== '' && is_string($host) && strcasecmp($host, $request->getHost()) === 0 && $request->hasSession()) {
            $request->session()->flash(self::SESSION_KEY, ['tone' => 'warning', 'message' => $message, 'reason' => $decision->reasonCode]);

            return new RedirectResponse($back, 303);
        }

        return new Response($message, 403, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }

    /** A refusal in words (`larena-licensing::licensing.data.<reason>`), the reason code when there are none. */
    public static function words(Translator $translator, SiteDataDecision $decision): string
    {
        $key = 'larena-licensing::licensing.data.' . $decision->reasonCode;
        $text = (string) $translator->get($key, [
            'used' => (string) $decision->used, 'allowed' => (string) $decision->allowedCount,
            'date' => $decision->graceUntil?->format('d.m.Y') ?? '',
        ]);
        if ($text !== $key) {
            return $text;
        }
        $fallback = 'larena-licensing::licensing.data.read_only';
        $said = (string) $translator->get($fallback);

        return $said !== $fallback ? $said . ' (' . $decision->reasonCode . ')' : $decision->reasonCode;
    }
}
