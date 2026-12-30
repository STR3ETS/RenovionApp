<?php

namespace App\Os\Ai;

use Anthropic\Client;
use App\Models\User;

/**
 * Nova bij de onderdelen van ronde 37-39 van het prototype. Het prototype deed dit met vaste regels in de browser;
 * hier doet Claude het. Alles is een voorstel: de gebruiker vinkt aan, past aan of zet terug.
 *
 *  - intake():  intakevelden uit een spraakmemo, gesprek, mail, document of de onderschriften bij foto's
 *  - block():   één offerteblok verbeteren (spelling, zinsbouw, netjes, korter ...) met de lijst van wijzigingen
 *  - offer():   de toon van alle tekstblokken van een offerte (persoonlijker, je-vorm ...)
 *  - scan():    een offerte nalopen: taalfouten en wat niet klopt met de begroting
 *  - receipt(): een bon of inkoopfactuur lezen (foto of pdf)
 *  - slip():    een papieren facturatiebon lezen, als begin van een facturatiebon van Renovion Groep
 */
final class Assist
{
    public const INTAKE_FIELDS = [
        'wensen' => 'Wensen en gewenst resultaat', 'situatie' => 'Bestaande situatie', 'afmetingen' => 'Afmetingen',
        'aandacht' => 'Bouwkundige aandachtspunten', 'bereikbaarheid' => 'Bereikbaarheid', 'vergunning' => 'Vergunningen / onderzoeken',
        'budget' => 'Budgetindicatie', 'startWens' => 'Gewenste start',
    ];

    public const BLOCK_MODES = ['spelling', 'zinsbouw', 'netjes', 'korter', 'langer', 'persoonlijker', 'zakelijker', 'vrij'];

    public const OFFER_MODES = ['persoonlijker', 'zakelijker', 'korter', 'warmer', 'overtuigender', 'je', 'u', 'vrij'];

    private const STYLE = 'Je werkt voor Renovion Groep BV, een renovatiebedrijf in Westzaan (stucwerk, schilderwerk, tegelwerk, badkamers, complete renovaties). Schrijf in het Nederlands. Verzin geen prijzen, datums, garantietermijnen, merken of andere feiten die niet in de gegevens staan. Geen middelpunt (·) en geen lange gedachtestreepjes.';

    /** @return array{velden: array<string, string>, twijfel: string} */
    public function intake(User $user, string $projectId, string $bron, string $text): array
    {
        $p = $this->project($user, $projectId);
        $props = [];
        foreach (self::INTAKE_FIELDS as $k => $label) {
            $props[$k] = ['type' => 'string', 'description' => $label.'. Leeg als de bron er niets over zegt.'];
        }
        $schema = ['type' => 'object', 'properties' => [
            'velden' => ['type' => 'object', 'properties' => $props, 'required' => array_keys($props), 'additionalProperties' => false],
            'twijfel' => ['type' => 'string', 'description' => 'Wat onduidelijk was of nagevraagd moet worden; leeg als alles duidelijk is'],
        ], 'required' => ['velden', 'twijfel'], 'additionalProperties' => false];

        $data = $this->ask(
            self::STYLE.' Je vult de intake van een renovatieproject in uit wat de medewerker bij de klant opnam. Zet per veld alleen wat de bron daarover zegt, in korte zakelijke zinnen. Laat een veld leeg als de bron er niets over zegt.',
            "Project: {$p['naam']} ({$p['type']})\nBestaande intake: ".json_encode($p['intake'] ?? new \stdClass, JSON_UNESCAPED_UNICODE)."\n\nBron ({$bron}):\n{$text}",
            $schema, 2500,
        );

        return ['velden' => array_filter(array_map(fn ($v) => trim((string) $v), (array) ($data['velden'] ?? [])), fn ($v) => $v !== ''), 'twijfel' => trim((string) ($data['twijfel'] ?? ''))];
    }

    /** @return array{tekst: string, titel: string, wijzigingen: list<array{oud: string, nieuw: string}>, wat: string} */
    public function block(User $user, string $projectId, string $mode, string $instruction, string $blockName, string $title, string $text): array
    {
        $p = $this->project($user, $projectId);
        $task = match ($mode) {
            'spelling' => 'Verbeter alleen spelling, grammatica, leestekens en hoofdletters. Verander verder niets aan de inhoud of de stijl.',
            'zinsbouw' => 'Verbeter de zinsbouw: splits te lange zinnen, haal vulwoorden weg en maak het vloeiend. Behoud alle inhoud.',
            'netjes' => 'Maak de tekst netjes: spelling, grammatica, zinsbouw, afkortingen voluit en consequent in de u-vorm. Behoud alle inhoud.',
            'korter' => 'Maak de tekst korter en krachtiger. Behoud alle afspraken en feiten.',
            'langer' => 'Vul de tekst aan met één of twee nuttige zinnen of punten die passen bij dit onderdeel en dit project. Verzin geen feiten.',
            'persoonlijker' => 'Maak de tekst persoonlijker voor deze klant, met wat de klant in de intake vertelde.',
            'zakelijker' => 'Maak de tekst zakelijker en formeler, in de u-vorm, zonder uitroeptekens.',
            default => 'Opdracht van de gebruiker: '.$instruction,
        };
        $schema = ['type' => 'object', 'properties' => [
            'tekst' => ['type' => 'string', 'description' => 'De nieuwe tekst. Zelfde opmaak als de huidige: alinea\'s gescheiden door een lege regel, opsommingen als regels die beginnen met "• ", bij afspraken en voorwaarden regels met "titel | tekst | status".'],
            'titel' => ['type' => 'string', 'description' => 'De titel, verbeterd als dat nodig was, anders ongewijzigd'],
            'wijzigingen' => ['type' => 'array', 'description' => 'De belangrijkste wijzigingen, hooguit 12', 'items' => ['type' => 'object', 'properties' => [
                'oud' => ['type' => 'string'], 'nieuw' => ['type' => 'string'],
            ], 'required' => ['oud', 'nieuw'], 'additionalProperties' => false]],
            'wat' => ['type' => 'string', 'description' => 'In één korte zin wat je deed'],
        ], 'required' => ['tekst', 'titel', 'wijzigingen', 'wat'], 'additionalProperties' => false];

        $data = $this->ask(
            self::STYLE.' Je verbetert één onderdeel van een offerte. Schrijf warm maar zakelijk, concreet en zonder grote woorden. Is er niets te verbeteren, geef dan dezelfde tekst terug en een lege lijst wijzigingen.',
            "Onderdeel: {$blockName}\nTitel: {$title}\nProject: ".$this->context($user, $p)."\n\nHuidige tekst:\n".($text !== '' ? $text : '(leeg)')."\n\nOpdracht: {$task}",
            $schema, 4000,
        );

        return [
            'tekst' => trim((string) ($data['tekst'] ?? '')), 'titel' => trim((string) ($data['titel'] ?? $title)),
            'wijzigingen' => array_values(array_slice(array_filter((array) ($data['wijzigingen'] ?? []), 'is_array'), 0, 12)),
            'wat' => trim((string) ($data['wat'] ?? '')),
        ];
    }

    /**
     * @param  list<array{id: string, naam: string, tekst: string}>  $blocks
     * @return array{blokken: list<array{id: string, tekst: string}>, wat: string}
     */
    public function offer(User $user, string $projectId, string $mode, string $instruction, array $blocks): array
    {
        $p = $this->project($user, $projectId);
        $task = match ($mode) {
            'persoonlijker' => 'Maak de offerte persoonlijker voor deze klant (vooral inleiding en aanpak), met wat de klant in de intake vertelde.',
            'zakelijker' => 'Maak de toon zakelijker en compacter: u-vorm, geen uitroeptekens, geen overbodige bijvoeglijke naamwoorden.',
            'korter' => 'Kort alle teksten in tot de kern. Behoud alle afspraken en feiten.',
            'warmer' => 'Maak de toon warmer en hartelijker, vooral in de inleiding en de aanpak.',
            'overtuigender' => 'Maak de offerte overtuigender: benadruk zekerheden die al in de tekst of de gegevens staan (vaste prijs, één aanspreekpunt, meerwerk alleen na akkoord). Verzin niets.',
            'je' => 'Zet alle teksten in de je-vorm.',
            'u' => 'Zet alle teksten in de u-vorm.',
            default => 'Opdracht van de gebruiker voor de hele offerte: '.$instruction.'. Moet er een nieuw onderwerp bij, zet dat dan in het onderdeel waar het het best past.',
        };
        $schema = ['type' => 'object', 'properties' => [
            'blokken' => ['type' => 'array', 'description' => 'Alleen de onderdelen die je veranderde', 'items' => ['type' => 'object', 'properties' => [
                'id' => ['type' => 'string'], 'tekst' => ['type' => 'string'],
            ], 'required' => ['id', 'tekst'], 'additionalProperties' => false]],
            'wat' => ['type' => 'string', 'description' => 'In één korte zin wat je deed'],
        ], 'required' => ['blokken', 'wat'], 'additionalProperties' => false];

        $data = $this->ask(
            self::STYLE.' Je past de toon van een hele offerte aan. Houd de opmaak van elk onderdeel aan (lege regel tussen alinea\'s, "• " voor opsommingen, "titel | tekst | status" bij afspraken en voorwaarden).',
            'Project: '.$this->context($user, $p)."\n\nOnderdelen:\n".json_encode($blocks, JSON_UNESCAPED_UNICODE)."\n\nOpdracht: {$task}",
            $schema, 8000,
        );
        $ids = array_column($blocks, 'id');

        return [
            'blokken' => array_values(array_filter((array) ($data['blokken'] ?? []), fn ($b) => is_array($b) && in_array($b['id'] ?? null, $ids, true))),
            'wat' => trim((string) ($data['wat'] ?? '')),
        ];
    }

    /**
     * @param  list<array{id: string, naam: string, tekst: string}>  $blocks
     * @return list<array{id: string, soort: string, melding: string, oud: string, nieuw: string}>
     */
    public function scan(User $user, string $projectId, array $blocks, array $begroting): array
    {
        $p = $this->project($user, $projectId);
        $schema = ['type' => 'object', 'properties' => ['meldingen' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
            'id' => ['type' => 'string', 'description' => 'Id van het onderdeel'],
            'soort' => ['type' => 'string', 'enum' => ['taal', 'begroting', 'bedrag', 'naam', 'leeg', 'overig']],
            'melding' => ['type' => 'string', 'description' => 'Wat er mis is, in één korte zin'],
            'oud' => ['type' => 'string', 'description' => 'Bij taal: het foute stuk tekst precies zoals het er staat; anders leeg'],
            'nieuw' => ['type' => 'string', 'description' => 'Bij taal: de verbetering; anders leeg'],
        ], 'required' => ['id', 'soort', 'melding', 'oud', 'nieuw'], 'additionalProperties' => false]]], 'required' => ['meldingen'], 'additionalProperties' => false];

        $data = $this->ask(
            self::STYLE.' Je loopt een offerte na voordat hij naar de klant gaat. Meld: taal- en typefouten en dubbele woorden (soort taal, met oud en nieuw), werk dat in de tekst staat maar niet in de begroting (begroting), bedragen die niet kloppen met de begroting (bedrag), namen van een andere klant (naam) en lege invulvelden of placeholders (leeg). Meld alleen echte problemen.',
            'Project: '.$this->context($user, $p)."\nBegroting: ".json_encode($begroting, JSON_UNESCAPED_UNICODE)."\n\nOnderdelen:\n".json_encode($blocks, JSON_UNESCAPED_UNICODE),
            $schema, 6000,
        );
        $ids = array_column($blocks, 'id');

        return array_values(array_slice(array_filter((array) ($data['meldingen'] ?? []), fn ($m) => is_array($m) && in_array($m['id'] ?? null, $ids, true)), 0, 40));
    }

    /** @return array<string, mixed> */
    public function receipt(User $user, string $projectId, string $mediaType, string $base64): array
    {
        if (! in_array($mediaType, ['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'application/pdf'], true)) {
            throw new AiUnavailable('Dit bestand kan niet worden gelezen. Gebruik een foto (jpg of png) of een pdf.');
        }
        $p = $this->project($user, $projectId);
        $chapters = implode("\n", array_map(fn ($c) => trim(($c['code'] ?? '').' '.($c['name'] ?? '')), (array) (($p['begroting']['chapters'] ?? []))));
        $file = $mediaType === 'application/pdf'
            ? ['type' => 'document', 'source' => ['type' => 'base64', 'mediaType' => 'application/pdf', 'data' => $base64]]
            : ['type' => 'image', 'source' => ['type' => 'base64', 'mediaType' => $mediaType, 'data' => $base64]];
        $num = ['type' => ['number', 'null']];
        $schema = ['type' => 'object', 'properties' => [
            'leverancier' => ['type' => 'string'], 'factuurnummer' => ['type' => 'string'], 'datum' => ['type' => ['string', 'null'], 'description' => 'JJJJ-MM-DD'],
            'excl' => $num + ['description' => 'Bedrag excl. btw'], 'btw' => $num, 'totaal' => $num + ['description' => 'Bedrag incl. btw'],
            'regels' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['omschrijving' => ['type' => 'string'], 'bedrag' => $num], 'required' => ['omschrijving', 'bedrag'], 'additionalProperties' => false]],
            'soort' => ['type' => 'string', 'enum' => ['m', 'o', 'e', 'v'], 'description' => 'm materiaal, o onderaanneming, e materieel (huur), v overig'],
            'hoofdstuk' => ['type' => 'string', 'description' => 'Het best passende hoofdstuk uit de lijst, precies zoals het er staat, of leeg'],
            'twijfel' => ['type' => 'string', 'description' => 'Wat slecht leesbaar of onzeker was'],
        ], 'required' => ['leverancier', 'factuurnummer', 'datum', 'excl', 'btw', 'totaal', 'regels', 'soort', 'hoofdstuk', 'twijfel'], 'additionalProperties' => false];

        return $this->ask(
            self::STYLE.' Je leest een bon of inkoopfactuur voor de kosten van een project. Neem alleen over wat er echt staat.',
            [$file, ['type' => 'text', 'text' => "Project: {$p['naam']}\nHoofdstukken van de begroting:\n".($chapters ?: '(geen)')."\n\nLees deze bon of factuur uit."]],
            $schema, 3000,
        );
    }

    /**
     * "Facturatiebon inscannen" in een dossier (28 december 2026): een papieren facturatiebon van een opdrachtgever lezen als begin van
     * een facturatiebon van Renovion Groep voor de onderaannemer. Voor wie hij is, vult de medewerker zelf in.
     *
     * @param  list<array{type: string, data: string}>  $files
     * @return array{soort: string, betreft: string, regels: list<array{omschrijving: string, aantal: ?float, eenheid: string, bedrag: float}>, totaal_excl: ?float, totale_opdracht: ?float, reeds_gefactureerd: ?float, bonnummer: string, werkadres: string, kenmerken: list<array{label: string, waarde: string}>, opmerkingen: string, op_naam_van: string, twijfel: string}
     */
    public function slip(User $user, string $projectId, array $files): array
    {
        $p = $this->project($user, $projectId);
        $content = array_map(fn ($f) => $f['type'] === 'application/pdf'
            ? ['type' => 'document', 'source' => ['type' => 'base64', 'mediaType' => 'application/pdf', 'data' => $f['data']]]
            : ['type' => 'image', 'source' => ['type' => 'base64', 'mediaType' => $f['type'], 'data' => $f['data']]], $files);
        $content[] = ['type' => 'text', 'text' => "Project in ons systeem: {$p['naam']}\n\nLees deze bon uit."];

        $num = ['type' => ['number', 'null']];
        $text = ['type' => 'string'];
        $schema = ['type' => 'object', 'properties' => [
            'soort' => ['type' => 'string', 'enum' => ['bon', 'factuur', 'anders'], 'description' => 'bon: facturatiebon, werkbon, opdrachtbon of inkooporder waarop gefactureerd mag worden. factuur: een echte factuur of kassabon. anders: iets anders'],
            'betreft' => $text + ['description' => 'Korte omschrijving van het werk, bijv. "Stucwerk week 17"'],
            'regels' => ['type' => 'array', 'description' => 'Elke regel op de bon, in de volgorde van het document', 'items' => ['type' => 'object', 'properties' => [
                'omschrijving' => $text, 'aantal' => $num + ['description' => 'Aantal zoals het er staat, anders null'], 'eenheid' => $text + ['description' => 'uur, m², stuks, post ...; leeg als het er niet staat'],
                'bedrag' => ['type' => 'number', 'description' => 'Totaal van deze regel excl. btw'],
            ], 'required' => ['omschrijving', 'aantal', 'eenheid', 'bedrag'], 'additionalProperties' => false]],
            'totaal_excl' => $num + ['description' => 'Het totaal excl. btw van deze bon (nu te factureren), zoals het er staat'],
            'totale_opdracht' => $num + ['description' => 'De totale opdracht, als dat er staat'],
            'reeds_gefactureerd' => $num + ['description' => 'Wat eerder al gefactureerd is, als dat er staat'],
            'bonnummer' => $text + ['description' => 'Het nummer van deze bon; leeg als het er niet staat'],
            'werkadres' => $text + ['description' => 'Adres waar het werk is, met postcode en plaats; leeg als het er niet staat'],
            'kenmerken' => ['type' => 'array', 'description' => 'Overige nummers en gegevens van het werk, zoals werknummer en inkoopordernummer. Niet: bonnummer, werkadres, datum, contactpersoon, en geen adressen, telefoonnummers, KvK- of btw-nummers van de bedrijven op de bon', 'items' => ['type' => 'object', 'properties' => [
                'label' => $text + ['description' => 'Kort, zoals het op de bon staat, bijv. "Werknummer"'], 'waarde' => $text,
            ], 'required' => ['label', 'waarde'], 'additionalProperties' => false]],
            'opmerkingen' => $text + ['description' => 'Wat er bij opmerkingen staat over het werk; leeg als er niets staat'],
            'op_naam_van' => $text + ['description' => 'Het bedrijf waarvoor de bon volgens het document is ("voor"); leeg als het er niet staat'],
            'twijfel' => $text + ['description' => 'Wat slecht leesbaar of onzeker was, in gewone woorden; leeg als alles duidelijk is'],
        ], 'required' => ['soort', 'betreft', 'regels', 'totaal_excl', 'totale_opdracht', 'reeds_gefactureerd', 'bonnummer', 'werkadres', 'kenmerken', 'opmerkingen', 'op_naam_van', 'twijfel'], 'additionalProperties' => false];

        return self::cleanSlip($this->ask(
            self::STYLE.' Je leest een facturatiebon: een papier waarop staat wat een onderaannemer mag factureren. Wij maken er onze eigen facturatiebon van. '
            .'Neem alleen over wat er echt staat en houd bedragen, aantallen en nummers precies aan. Bedragen zijn excl. btw; staat er alleen een bedrag incl. btw, reken het dan terug met het btw-percentage op het document en zeg dat bij twijfel. '
            .'Subtotalen, btw en totalen zijn geen regels. Handgeschreven aantekeningen noem je bij twijfel.',
            $content, $schema, 4000,
        ));
    }

    /** Wat de AI van de bon las, in vaste vorm: afgekapt, bedragen op centen en zonder lege kenmerken. */
    public static function cleanSlip(array $data): array
    {
        $clean = fn ($v, int $max) => mb_substr(trim((string) preg_replace('/\s+/u', ' ', is_scalar($v) ? (string) $v : '')), 0, $max);
        $money = fn ($v) => is_numeric($v) ? round((float) $v, 2) : null;
        $lines = [];
        foreach (array_slice(array_filter((array) ($data['regels'] ?? []), 'is_array'), 0, 60) as $r) {
            $lines[] = ['omschrijving' => $clean($r['omschrijving'] ?? '', 300), 'aantal' => is_numeric($r['aantal'] ?? null) ? (float) $r['aantal'] : null,
                'eenheid' => $clean($r['eenheid'] ?? '', 20), 'bedrag' => $money($r['bedrag'] ?? null) ?? 0.0];
        }
        $refs = [];
        foreach (array_slice(array_filter((array) ($data['kenmerken'] ?? []), 'is_array'), 0, 10) as $k) {
            if (($value = $clean($k['waarde'] ?? '', 200)) !== '') {
                $refs[] = ['label' => rtrim($clean($k['label'] ?? '', 40), ': ') ?: 'Kenmerk', 'waarde' => $value];
            }
        }

        return [
            'soort' => in_array($data['soort'] ?? '', ['bon', 'factuur'], true) ? $data['soort'] : 'anders',
            'betreft' => $clean($data['betreft'] ?? '', 200), 'regels' => $lines, 'totaal_excl' => $money($data['totaal_excl'] ?? null),
            'totale_opdracht' => $money($data['totale_opdracht'] ?? null), 'reeds_gefactureerd' => $money($data['reeds_gefactureerd'] ?? null),
            'bonnummer' => $clean($data['bonnummer'] ?? '', 40), 'werkadres' => $clean($data['werkadres'] ?? '', 200), 'kenmerken' => $refs,
            'opmerkingen' => $clean($data['opmerkingen'] ?? '', 600), 'op_naam_van' => $clean($data['op_naam_van'] ?? '', 120), 'twijfel' => $clean($data['twijfel'] ?? '', 600),
        ];
    }

    /**
     * Een begroting of offerte (pdf, foto of geplakte tekst) omzetten naar hoofdstukken en regels
     * in de vorm van de begrotingstool. De app zet het resultaat pas in de begroting als de gebruiker
     * op Importeren drukt, en het is terug te draaien.
     *
     * @return array<string, mixed>
     */
    public function budget(User $user, string $projectId, string $text, ?string $mediaType, ?string $base64): array
    {
        $p = $this->project($user, $projectId);
        $rate = (float) ($p['begroting']['rate'] ?? 55);
        $content = [];
        if ($base64) {
            if (! in_array($mediaType, ['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'application/pdf'], true)) {
                throw new AiUnavailable('Dit bestand kan niet worden gelezen. Gebruik een pdf, een foto of plak de tekst.');
            }
            $content[] = $mediaType === 'application/pdf'
                ? ['type' => 'document', 'source' => ['type' => 'base64', 'mediaType' => 'application/pdf', 'data' => $base64]]
                : ['type' => 'image', 'source' => ['type' => 'base64', 'mediaType' => $mediaType, 'data' => $base64]];
        }
        $content[] = ['type' => 'text', 'text' => "Project: {$p['naam']} ({$p['type']})\nUurtarief in onze begroting: € ".number_format($rate, 2, ',', '.')
            .($text !== '' ? "\n\nTekst van het document:\n".$text : '')."\n\nZet dit document om naar een begroting."];

        $n = ['type' => 'number'];
        $line = ['type' => 'object', 'properties' => [
            'omschrijving' => ['type' => 'string', 'description' => 'De titel van de post zoals in het document, kort'],
            'toelichting' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'De punten onder de post in het document, elk punt apart en letterlijk; leeg als er geen zijn'],
            'hoeveelheid' => $n, 'eenheid' => ['type' => 'string', 'description' => 'm², m1, st, post, uur, ...'],
            'uren_per_eenheid' => $n, 'materiaal_per_eenheid' => $n, 'materieel_per_eenheid' => $n, 'onderaanneming_per_eenheid' => $n,
            'vast_bedrag' => $n + ['description' => 'Bedrag dat los van de hoeveelheid bij de regel komt; meestal 0'],
        ], 'required' => ['omschrijving', 'toelichting', 'hoeveelheid', 'eenheid', 'uren_per_eenheid', 'materiaal_per_eenheid', 'materieel_per_eenheid', 'onderaanneming_per_eenheid', 'vast_bedrag'], 'additionalProperties' => false];
        $schema = ['type' => 'object', 'properties' => [
            'hoofdstukken' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                'code' => ['type' => 'string', 'description' => 'Nummer uit het document, anders 10, 20, 30 ... in de volgorde van het document'], 'naam' => ['type' => 'string'],
                'regels' => ['type' => 'array', 'items' => $line],
            ], 'required' => ['code', 'naam', 'regels'], 'additionalProperties' => false]],
            'opties' => ['type' => 'array', 'description' => 'Keuzes voor de klant (ja/nee, meerwerkopties) die niet in het totaal zitten', 'items' => ['type' => 'object', 'properties' => [
                'omschrijving' => ['type' => 'string'], 'toelichting' => ['type' => 'string'], 'hoeveelheid' => $n, 'eenheid' => ['type' => 'string'], 'prijs' => $n + ['description' => 'Prijs per eenheid excl. btw, 0 als onbekend'],
            ], 'required' => ['omschrijving', 'toelichting', 'hoeveelheid', 'eenheid', 'prijs'], 'additionalProperties' => false]],
            'totaal_excl' => ['type' => ['number', 'null'], 'description' => 'Totaal excl. btw zoals het in het document staat'],
            'opmerkingen' => ['type' => 'string', 'description' => 'Kort, in gewone woorden zonder veldnamen: wat onzeker was en hoe je prijzen hebt verdeeld (bijv. "één prijs per m² staat als onderaanneming")'],
        ], 'required' => ['hoofdstukken', 'opties', 'totaal_excl', 'opmerkingen'], 'additionalProperties' => false];

        return $this->ask(
            self::STYLE.' Je zet een begroting of offerte (ook van een ander bedrijf, of gemaakt met een AI-chat) om naar onze begrotingstool. '
            .'Houd altijd de volgorde van het document aan. Heeft het document hoofdstukken, neem die over met hun posten. Is het één lijst met posten zonder hoofdstukken, maak dan van elke post een eigen hoofdstuk met de titel van de post als naam (codes 10, 20, 30 ... in de volgorde van het document) en die post als regel erin. '
            .'Per post: omschrijving is de titel, toelichting zijn de punten eronder (elk punt apart, niet samenvoegen), plus hoeveelheid en eenheid. Kopjes, adressen, handtekeningblokken, voorwaarden en betaaltermijnen zijn geen regels. '
            .'Prijzen per eenheid, excl. btw: noemt het document uren, dan uren_per_eenheid (uren per eenheid, niet in euro); arbeid alleen in euro reken je om met ons uurtarief; materiaal, materieel (huur) en onderaanneming apart als het document dat splitst. '
            .'Staat er alleen één prijs per eenheid of een totaalbedrag per post, zet die prijs per eenheid dan in onderaanneming_per_eenheid (bij een totaal: hoeveelheid 1, eenheid post) en zeg dat in opmerkingen. '
            .'Algemene kosten, winst en risico of opslagen in het document neem je niet als regel over; die rekent onze begroting zelf. Verzin geen posten of prijzen. In opmerkingen schrijf je gewone woorden (uren, materiaal, onderaanneming), geen veldnamen.',
            $content, $schema, 16000,
        );
    }

    private function project(User $user, string $projectId): array
    {
        if (! Claude::enabled()) {
            throw new AiUnavailable('Nova heeft nog geen AI-sleutel (ANTHROPIC_API_KEY).');
        }
        $p = (new StateReader($user))->project($projectId);
        if (! $p) {
            throw new AiUnavailable('Dit project is niet gevonden.');
        }

        return $p + ['naam' => '', 'type' => ''];
    }

    private function context(User $user, array $p): string
    {
        $state = new StateReader($user);
        $c = $state->client($p['clientId'] ?? null) ?? [];

        return json_encode([
            'project' => $p['naam'] ?? '', 'soort_werk' => $p['type'] ?? '', 'adres' => trim(($p['adres'] ?? '').', '.($p['plaats'] ?? ''), ', '),
            'klant' => $c['naam'] ?? '', 'contactpersoon' => $c['contact'] ?? '', 'zakelijk' => ($c['soort'] ?? '') === 'Zakelijk',
            'intake' => $p['intake'] ?? [], 'projectleider' => $state->personName($p['leider'] ?? null),
        ], JSON_UNESCAPED_UNICODE);
    }

    /** @param  string|array  $content */
    private function ask(string $system, string|array $content, array $schema, int $maxTokens): array
    {
        try {
            $message = (new Client(apiKey: (string) config('services.anthropic.key')))->messages->create(
                model: Claude::model(),
                maxTokens: $maxTokens,
                system: $system,
                outputConfig: ['effort' => 'low', 'format' => ['type' => 'json_schema', 'schema' => $schema]],
                messages: [['role' => 'user', 'content' => $content]],
            );
        } catch (\Throwable $e) {
            report($e);
            throw new AiUnavailable('Nova kon dit nu niet doen. Probeer het zo opnieuw.', previous: $e);
        }
        foreach ($message->content as $block) {
            if ($block->type === 'text' && is_array($data = json_decode($block->text, true))) {
                return $data;
            }
        }

        throw new AiUnavailable('Nova kon dit nu niet doen. Probeer het zo opnieuw.');
    }
}
