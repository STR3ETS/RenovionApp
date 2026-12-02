<?php

namespace App\Http\Controllers\Os;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Os\Demo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * De demo-omgeving in en uit: openen vanuit je eigen account (directie),
 * van rol wisselen, opnieuw vullen en weer terug. Wat de demo is, staat in
 * App\Os\Demo.
 */
class DemoController extends Controller
{
    /** De sessie onthoudt van wie de demo is geopend, zodat "Demo verlaten" weer bij het eigen account uitkomt. */
    private const TERUG = 'demo.terug';

    public function __construct(private readonly Demo $demo) {}

    /** Superadmin en directie openen de demo vanuit hun eigen account, zonder apart wachtwoord. */
    public function open(Request $request): RedirectResponse
    {
        $user = $request->user();
        abort_unless(! $user->demo && $user->role->isManagement(), 403);

        $this->demo->ensure();
        $entry = $this->demo->entry();
        abort_unless($entry !== null, 409, 'Het adres van het demo-account is in gebruik door een echt account.');

        $this->become($request, $entry);
        $request->session()->put(self::TERUG, $user->id);

        return redirect('/');
    }

    /** Van rol wisselen is inloggen als het demo-account van die rol: de server geeft dan precies wat die rol krijgt. */
    public function role(Request $request): JsonResponse
    {
        abort_unless($request->user()->demo, 403);
        $label = (string) $request->validate(['rol' => ['required', 'string', 'max:40']])['rol'];

        $account = Demo::account($label);
        if (! $account) {
            return response()->json(['message' => 'Deze rol is er in de demo niet.'], 404);
        }
        $this->become($request, $account);

        return response()->json(['url' => url('/')]);
    }

    /** Alles terug naar de beginstand, met de datums van vandaag. */
    public function refill(Request $request): JsonResponse
    {
        abort_unless($request->user()->demo, 403);
        $this->demo->fill();

        return response()->json(['ok' => true]);
    }

    /** Een inlog om de demo aan iemand anders te geven; alleen wie de demo vanuit zijn eigen account opende. */
    public function password(Request $request): JsonResponse
    {
        abort_unless($request->user()->demo && $this->owner($request), 403);
        $password = $this->demo->password();
        abort_unless($password !== null, 409);

        return response()->json(['mail' => Demo::login(), 'wachtwoord' => $password, 'url' => route('login')]);
    }

    /** Terug naar je eigen account; wie met het demo-account zelf inlogde, logt uit. */
    public function leave(Request $request): RedirectResponse
    {
        abort_unless($request->user()->demo, 403);
        $owner = $this->owner($request);

        if ($owner) {
            $request->session()->forget(self::TERUG);
            Auth::login($owner);
            $request->session()->regenerate();

            return redirect('/');
        }

        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }

    /** Het eigen account van wie de demo opende, als dat er nog is. */
    private function owner(Request $request): ?User
    {
        $id = $request->session()->get(self::TERUG);

        return $id ? User::query()->where('id', $id)->where('active', true)->where('demo', false)->first() : null;
    }

    private function become(Request $request, User $account): void
    {
        Auth::login($account);
        $request->session()->regenerate();
    }
}
