<?php

namespace App\Http\Middleware;

use App\Enums\UserRole;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Meekijken met een klant: een medewerker opent het systeem zoals die klant
 * het ziet (`?meekijken={persoon}` op de pagina, `X-Meekijken` op de aanroepen
 * van de app). Voor de duur van het verzoek is de klant de gebruiker, dus de
 * server levert precies wat de klant krijgt.
 *
 * Het is alleen kijken: opslaan, uploaden en al het andere dat iets verandert
 * houdt de server tegen. Het geldt per tabblad; de sessie blijft van de
 * medewerker zelf.
 */
class Meekijken
{
    /** Aanroepen die geen gewone leesactie zijn maar wel door mogen: opslaan weigert zelf alles, de beurt is voor een klant altijd nee. */
    private const DOOR = ['os.sync', 'os.lease'];

    public function handle(Request $request, Closure $next): Response
    {
        $person = trim((string) ($request->header('X-Meekijken') ?? $request->query('meekijken') ?? ''));
        if ($person === '') {
            return $next($request);
        }

        $real = $request->user();
        $klant = $real && ! $real->isExternal()
            ? User::query()->where('person_id', $person)->where('role', UserRole::Klant->value)->where('active', true)->where('demo', (bool) $real->demo)->first()
            : null;

        if (! $klant) {
            return $this->weiger($request, 'Meekijken kan alleen met een klant die toegang heeft tot het portaal.');
        }
        if (! $request->isMethodSafe() && ! $request->routeIs(...self::DOOR)) {
            return response()->json(['message' => 'Je kijkt mee met de klant: er wordt niets opgeslagen.'], 403);
        }

        $request->attributes->set('meekijken', $real);
        Auth::setUser($klant);

        try {
            return $next($request);
        } finally {
            // De sessie blijft van de medewerker (ook in de sessietabel).
            Auth::setUser($real);
        }
    }

    private function weiger(Request $request, string $message): Response
    {
        if ($request->is('os/*') || $request->expectsJson()) {
            return response()->json(['message' => $message], 403);
        }

        // De pagina zelf: gewoon het eigen scherm, zonder meekijken.
        return redirect($request->url());
    }
}
