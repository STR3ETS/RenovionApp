<?php

namespace App\Http\Controllers\Os;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Os\Ai\Claude;
use App\Os\Demo;
use App\Os\Invites;
use App\Os\People;
use App\Os\Roles;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;

/**
 * De schil van Renovion Groep: één pagina, de app regelt de schermen zelf.
 */
class ShellController extends Controller
{
    public function show(Request $request): View
    {
        $user = $request->user();
        // Meekijken: $user is dan de klant, $door de medewerker die kijkt (zie de middleware Meekijken).
        $door = $request->attributes->get('meekijken');
        if ($door) {
            Log::info('Meekijken met klant', ['door' => $door->id, 'klant' => $user->id, 'scherm' => $request->path()]);
        }

        return view('os', [
            'boot' => [
                'demo' => $this->demo($request, $door ?? $user),
                // het account van de sessie: de app stuurt het met elke aanroep mee (middleware DemoSpace)
                'sessie' => ($door ?? $user)->id,
                'meekijken' => $door ? ['person' => $user->person_id, 'naam' => $user->name, 'door' => $door->name] : null,
                'user' => [
                    'id' => $user->id,
                    'naam' => $user->name,
                    'mail' => $user->email,
                    'rol' => Roles::label($user), // een eigen rol uit Teambeheer heet zoals hij daar heet
                    'person' => $user->person_id,
                ],
                'today' => now()->toDateString(),
                'debug' => app()->isLocal(),
                'ai' => Claude::enabled(),
                'mail' => Invites::enabled() && ! $user->demo, // in de demo gaat er nooit mail uit
                'csrf' => csrf_token(),
                'urls' => [
                    'state' => route('os.state'),
                    'sync' => route('os.sync'),
                    'pull' => route('os.pull'),
                    'lease' => route('os.lease'),
                    'files' => route('os.files.store'),
                    'logout' => route('logout'),
                    'password' => route('os.password', ['person' => '__ID__']),
                    'tool' => asset('os/begtool.html'),
                    'nova' => route('os.nova'),
                    'novaAmend' => route('os.nova.amend', ['proposal' => '__ID__']),
                    'novaConfirm' => route('os.nova.confirm', ['proposal' => '__ID__']),
                    'agentDecide' => route('os.agents.decide', ['approval' => '__ID__']),
                    'agentRound' => route('os.agents.round'),
                    'workOrderRead' => route('os.workorder.read'),
                    'offerWrite' => route('os.offer.write'),
                    'aiIntake' => route('os.ai.intake'),
                    'aiBlock' => route('os.ai.block'),
                    'aiOffer' => route('os.ai.offer'),
                    'aiReceipt' => route('os.ai.receipt'),
                    'aiBudget' => route('os.ai.budget'),
                    'aiSlip' => route('os.ai.slip'),
                    'aiScan' => route('os.ai.scan'),
                ],
            ],
        ]);
    }

    /**
     * Voor een demo-account: de rollen om tussen te wisselen en de ingangen
     * van de demo. Voor de directie op het echte systeem: waar de demo opent.
     *
     * @return array<string, mixed>|null
     */
    private function demo(Request $request, User $user): ?array
    {
        if (! $user->demo) {
            return $user->role->isManagement() ? ['open' => route('demo.open')] : null;
        }

        return [
            'rol' => $user->role->label(),
            'rollen' => Demo::roles(),
            'login' => Demo::login(),
            // wie de demo vanuit zijn eigen account opende, kan terug en kan een inlog voor iemand anders maken
            'eigen' => $request->session()->has('demo.terug'),
            'urls' => [
                'rol' => route('demo.role'),
                'opnieuw' => route('demo.refill'),
                'wachtwoord' => route('demo.password'),
                'verlaten' => route('demo.leave'),
            ],
        ];
    }

    /** Het app-manifest, zodat Renovion Groep op het beginscherm kan. */
    public function manifest(): Response
    {
        $manifest = [
            'name' => 'Renovion Groep',
            'short_name' => 'Renovion',
            'description' => 'Eén platform voor het hele bouwproject.',
            'lang' => 'nl',
            'start_url' => '/vandaag',
            'scope' => '/',
            'display' => 'standalone',
            'orientation' => 'any',
            'background_color' => '#0D1A2E',
            'theme_color' => '#0D1A2E',
            'icons' => [
                ['src' => '/os/img/icon-i192.png', 'sizes' => '192x192', 'type' => 'image/png'],
                ['src' => '/os/img/icon-i512.png', 'sizes' => '512x512', 'type' => 'image/png'],
                ['src' => '/os/img/icon-m512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'],
            ],
        ];

        return response(json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 200, ['Content-Type' => 'application/manifest+json']);
    }

    /**
     * Een nieuw wachtwoord voor iemand uit het team (alleen directie). De
     * persoon krijgt een mail met een nieuwe inloglink; het wachtwoord en de
     * link komen ook één keer terug in beeld.
     */
    public function password(Request $request, string $person): JsonResponse
    {
        abort_unless($request->user()->role->isManagement(), 403);
        if ($request->user()->demo) {
            return response()->json(['message' => 'In de demo worden geen wachtwoorden gemaakt en geen mails verstuurd.'], 422);
        }

        $account = User::query()->where('demo', false)->where('person_id', $person)->first();
        if (! $account) {
            return response()->json(['message' => 'Deze persoon heeft nog geen account. Vul een e-mailadres in en sla op; dan maakt het systeem er een.'], 404);
        }

        $password = People::temporaryPassword($account);

        return response()->json(Invites::describe($account, $password, $request->user(), again: true));
    }
}
