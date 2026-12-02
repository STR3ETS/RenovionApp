<?php

namespace App\Http\Middleware;

use App\Os\Space;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Een demo-account werkt in de demo-omgeving: eigen tabellen, los van het
 * echte systeem (zie App\Os\Space). Elk ander account werkt op het echte
 * systeem. Na het verzoek staat de omgeving weer zoals ervoor.
 *
 * De app stuurt met elke aanroep mee met welk account het tabblad is geopend
 * (X-Os-Sessie). Is de sessie intussen van een ander account, bijvoorbeeld
 * omdat in een ander tabblad de demo is geopend of in de demo van rol is
 * gewisseld, dan gaat de aanroep niet door en laadt het tabblad opnieuw. Zo
 * kan een open scherm van het echte systeem nooit in de demo opslaan of
 * demodata binnenhalen, en andersom.
 */
class DemoSpace
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $tab = (string) $request->header('X-Os-Sessie', '');

        if ($tab !== '' && $user && $tab !== (string) $user->id) {
            return response()->json(['message' => 'Dit tabblad hoort bij een ander account. Het scherm wordt opnieuw geladen.'], 412);
        }

        return Space::run((bool) $user?->demo, fn () => $next($request));
    }
}
