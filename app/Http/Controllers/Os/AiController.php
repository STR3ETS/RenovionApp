<?php

namespace App\Http\Controllers\Os;

use App\Http\Controllers\Controller;
use App\Os\Ai\ActionException;
use App\Os\Ai\Agents;
use App\Os\Ai\AiUnavailable;
use App\Os\Ai\Assist;
use App\Os\Ai\Nova;
use App\Os\Ai\OfferWriter;
use App\Os\Ai\WorkOrderReader;
use App\Os\StateStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Nova (vragen en voorstellen bevestigen) en de agents (een ronde laten
 * werken, en beslissen over hun voorstellen).
 */
class AiController extends Controller
{
    /** Hoeveel foto's of pdf's er in één keer mee kunnen bij Foto inscannen. */
    private const SCAN_MAX = 6;

    public function ask(Request $request, Nova $nova): JsonResponse
    {
        abort_if($request->user()->isExternal(), 403);
        $data = $request->validate([
            'vraag' => ['required', 'string', 'max:60000'],
            'geschiedenis' => ['array', 'max:40'],
            'geschiedenis.*.r' => ['string'],
            'geschiedenis.*.t' => ['nullable', 'string'],
            'project' => ['nullable', 'string', 'max:40'],
            'werkwijze' => ['nullable', 'in:advies,bevestigen,auto'],
            'scherm' => ['nullable', 'string', 'max:80'],
        ]);

        try {
            return response()->json($nova->ask(
                $request->user(), $data['vraag'], $data['geschiedenis'] ?? [], $data['project'] ?? null,
                $data['werkwijze'] ?? 'bevestigen', $data['scherm'] ?? 'vandaag',
            ));
        } catch (AiUnavailable $e) {
            return response()->json(['message' => $e->getMessage()], 503);
        }
    }

    /** Foto inscannen: Nova leest een of meer foto's of pdf's en doet met de instructie van de gebruiker een voorstel. */
    public function scan(Request $request, Nova $nova): JsonResponse
    {
        abort_if($request->user()->isExternal(), 403);
        $data = $request->validate([
            'instructie' => ['required', 'string', 'max:4000'],
            'bestanden' => ['required', 'array', 'min:1', 'max:'.self::SCAN_MAX],
            'bestanden.*.type' => ['required', 'in:image/jpeg,image/png,image/webp,image/gif,application/pdf'],
            'bestanden.*.data' => ['required', 'string', 'max:14000000'],
            'project' => ['nullable', 'string', 'max:40'],
            'werkwijze' => ['nullable', 'in:advies,bevestigen'],
        ]);
        @set_time_limit(240);

        return $this->assist(fn () => $nova->ask(
            $request->user(), $data['instructie'], [], $data['project'] ?? null, $data['werkwijze'] ?? 'bevestigen', 'Foto inscannen',
            array_map(fn ($f) => ['type' => $f['type'], 'data' => $f['data']], $data['bestanden']),
        ));
    }

    public function confirm(Request $request, Nova $nova, string $proposal): JsonResponse
    {
        abort_if($request->user()->isExternal(), 403);
        $files = $request->validate([
            'bestanden' => ['nullable', 'array', 'max:'.self::SCAN_MAX],
            'bestanden.*.naam' => ['required', 'string', 'max:200'],
            'bestanden.*.url' => ['required', 'string', 'regex:#^/os/bestanden/[0-9a-f-]{36}$#'],
        ])['bestanden'] ?? [];

        try {
            $result = $nova->confirm($request->user(), $proposal, array_map(fn ($f) => ['naam' => $f['naam'], 'url' => $f['url']], $files));
        } catch (ActionException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($result + ['rows' => $this->rowsSince($request)]);
    }

    /** De gebruiker verbetert zelf velden in een voorstel van Nova; er wordt nog niets uitgevoerd. */
    public function amend(Request $request, Nova $nova, string $proposal): JsonResponse
    {
        abort_if($request->user()->isExternal(), 403);
        $edits = $request->validate([
            'velden' => ['required', 'array', 'min:1', 'max:200'],
            'velden.*.actie' => ['required', 'integer', 'min:0'],
            'velden.*.factuur' => ['nullable', 'integer', 'min:0'],
            'velden.*.veld' => ['required', 'string', 'max:60'],
            'velden.*.waarde' => ['present', 'nullable'],
        ])['velden'];

        try {
            return response()->json($nova->amend($request->user(), $proposal, $edits));
        } catch (ActionException $e) {
            return response()->json(['message' => $e->getMessage(), 'veld' => $e->field], 422);
        }
    }

    public function decide(Request $request, Agents $agents, string $approval): JsonResponse
    {
        abort_if($request->user()->isExternal(), 403);
        $ok = $request->validate(['besluit' => ['required', 'in:ok,nee']])['besluit'] === 'ok';

        try {
            $result = $agents->decide($request->user(), $approval, $ok);
        } catch (ActionException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($result + ['rows' => $this->rowsSince($request)]);
    }

    /** Directie laat de agents nu een ronde werken in plaats van op de volgende planning te wachten. */
    public function round(Request $request, Agents $agents): JsonResponse
    {
        abort_unless($request->user()->role->isManagement(), 403);

        try {
            $done = $agents->round();
        } catch (AiUnavailable $e) {
            return response()->json(['message' => $e->getMessage()], 503);
        }

        return response()->json(['uitvoeringen' => $done, 'rows' => $this->rowsSince($request)]);
    }

    /** Een foto of scan van een papieren werkbon uitlezen; de gebruiker controleert de velden. */
    public function readWorkOrder(Request $request, WorkOrderReader $reader): JsonResponse
    {
        abort_if($request->user()->isExternal(), 403);
        $data = $request->validate([
            'type' => ['required', 'string', 'max:40'],
            'data' => ['required', 'string', 'max:14000000'],
        ]);

        try {
            return response()->json($reader->read($request->user(), $data['type'], $data['data']));
        } catch (AiUnavailable $e) {
            return response()->json(['message' => $e->getMessage()], 503);
        }
    }

    /** Nova schrijft mee aan een offerteblok; het resultaat is een voorstel. */
    public function writeOffer(Request $request, OfferWriter $writer): JsonResponse
    {
        abort_if($request->user()->isExternal(), 403);
        $data = $request->validate([
            'project' => ['required', 'string', 'max:40'],
            'modus' => ['required', 'in:'.implode(',', OfferWriter::MODES)],
            'opdracht' => ['nullable', 'string', 'max:2000'],
            'tekst' => ['nullable', 'string', 'max:20000'],
            'blok' => ['nullable', 'string', 'max:80'],
        ]);

        try {
            return response()->json($writer->write($request->user(), $data['project'], $data['modus'], (string) ($data['opdracht'] ?? ''), (string) ($data['tekst'] ?? ''), (string) ($data['blok'] ?? 'tekstblok')));
        } catch (AiUnavailable $e) {
            return response()->json(['message' => $e->getMessage()], 503);
        }
    }

    /** Nova vult de intake in uit een spraakmemo, gesprek, mail, document of fotobeschrijvingen (voorstel per veld). */
    public function intake(Request $request, Assist $assist): JsonResponse
    {
        abort_if($request->user()->isExternal(), 403);
        $data = $request->validate([
            'project' => ['required', 'string', 'max:40'],
            'bron' => ['required', 'string', 'max:40'],
            'tekst' => ['required', 'string', 'max:30000'],
        ]);

        return $this->assist(fn () => $assist->intake($request->user(), $data['project'], $data['bron'], $data['tekst']));
    }

    /** Nova verbetert één offerteblok en zegt wat er veranderde. */
    public function block(Request $request, Assist $assist): JsonResponse
    {
        abort_if($request->user()->isExternal(), 403);
        $data = $request->validate([
            'project' => ['required', 'string', 'max:40'],
            'modus' => ['required', 'in:'.implode(',', Assist::BLOCK_MODES)],
            'opdracht' => ['nullable', 'string', 'max:2000'],
            'blok' => ['nullable', 'string', 'max:80'],
            'titel' => ['nullable', 'string', 'max:200'],
            'tekst' => ['nullable', 'string', 'max:20000'],
        ]);

        return $this->assist(fn () => $assist->block($request->user(), $data['project'], $data['modus'], (string) ($data['opdracht'] ?? ''), (string) ($data['blok'] ?? 'tekst'), (string) ($data['titel'] ?? ''), (string) ($data['tekst'] ?? '')));
    }

    /** Nova past de toon van de hele offerte aan, of loopt hem na (scan). */
    public function offer(Request $request, Assist $assist): JsonResponse
    {
        abort_if($request->user()->isExternal(), 403);
        $data = $request->validate([
            'project' => ['required', 'string', 'max:40'],
            'modus' => ['required', 'in:scan,'.implode(',', Assist::OFFER_MODES)],
            'opdracht' => ['nullable', 'string', 'max:2000'],
            'blokken' => ['required', 'array', 'max:40'],
            'blokken.*.id' => ['required', 'string', 'max:60'],
            'blokken.*.naam' => ['nullable', 'string', 'max:120'],
            'blokken.*.tekst' => ['nullable', 'string', 'max:20000'],
            'begroting' => ['nullable', 'array'],
        ]);
        $blocks = array_map(fn ($b) => ['id' => $b['id'], 'naam' => (string) ($b['naam'] ?? ''), 'tekst' => (string) ($b['tekst'] ?? '')], $data['blokken']);

        return $this->assist(fn () => $data['modus'] === 'scan'
            ? ['meldingen' => $assist->scan($request->user(), $data['project'], $blocks, (array) ($data['begroting'] ?? []))]
            : $assist->offer($request->user(), $data['project'], $data['modus'], (string) ($data['opdracht'] ?? ''), $blocks));
    }

    /** Nova leest een bon of inkoopfactuur (foto of pdf) voor de kosten van een project. */
    public function receipt(Request $request, Assist $assist): JsonResponse
    {
        abort_if($request->user()->isExternal(), 403);
        $data = $request->validate([
            'project' => ['required', 'string', 'max:40'],
            'type' => ['required', 'string', 'max:40'],
            'data' => ['required', 'string', 'max:14000000'],
        ]);

        return $this->assist(fn () => $assist->receipt($request->user(), $data['project'], $data['type'], $data['data']));
    }

    /** Facturatiebon inscannen in een dossier: Nova leest de papieren bon; de medewerker maakt er een facturatiebon van Renovion Groep van. */
    public function slip(Request $request, Assist $assist): JsonResponse
    {
        abort_if($request->user()->isExternal(), 403);
        $data = $request->validate([
            'project' => ['required', 'string', 'max:40'],
            'bestanden' => ['required', 'array', 'min:1', 'max:'.self::SCAN_MAX],
            'bestanden.*.type' => ['required', 'in:image/jpeg,image/png,image/webp,image/gif,application/pdf'],
            'bestanden.*.data' => ['required', 'string', 'max:14000000'],
        ]);
        @set_time_limit(240);

        return $this->assist(fn () => $assist->slip($request->user(), $data['project'], array_map(fn ($f) => ['type' => $f['type'], 'data' => $f['data']], $data['bestanden'])));
    }

    /** Nova zet een begroting of offerte (pdf, foto of tekst) om naar regels voor de begrotingstool. */
    public function budget(Request $request, Assist $assist): JsonResponse
    {
        abort_if($request->user()->isExternal(), 403);
        $data = $request->validate([
            'project' => ['required', 'string', 'max:40'],
            'tekst' => ['nullable', 'string', 'max:60000'],
            'type' => ['nullable', 'string', 'max:40'],
            'data' => ['nullable', 'string', 'max:24000000'],
        ]);
        if (trim((string) ($data['tekst'] ?? '')) === '' && empty($data['data'])) {
            return response()->json(['message' => 'Kies een pdf of foto, of plak de tekst van de begroting.'], 422);
        }
        @set_time_limit(240);

        return $this->assist(fn () => $assist->budget($request->user(), $data['project'], trim((string) ($data['tekst'] ?? '')), $data['type'] ?? null, $data['data'] ?? null));
    }

    private function assist(\Closure $run): JsonResponse
    {
        try {
            return response()->json($run());
        } catch (AiUnavailable $e) {
            return response()->json(['message' => $e->getMessage()], 503);
        }
    }

    /** Wat er sinds de stand van de app veranderde, zodat het scherm meteen bijwerkt. */
    private function rowsSince(Request $request): array
    {
        return app(StateStore::class)->since($request->user(), max(0, (int) $request->input('since', 0)), (int) $request->header('X-Os-Indeling', '1'));
    }
}
