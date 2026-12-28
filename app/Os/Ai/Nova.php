<?php

namespace App\Os\Ai;

use App\Models\User;
use App\Os\Roles;
use Illuminate\Support\Facades\Cache;

/**
 * Nova, de assistent in de app. Een vraag gaat met het gesprek naar Claude,
 * die in de echte gegevens kijkt en antwoordt, en voor elke wijziging een
 * voorstel doet. Voorstellen worden op de server bewaard; bevestigen voert
 * precies dat gecontroleerde voorstel uit.
 */
final class Nova
{
    /**
     * @param  list<array{r: string, t: string}>  $history  eerdere berichten (u = gebruiker, n = Nova)
     * @return array{tekst: string, voorstellen: list<array<string, mixed>>}
     */
    public function ask(User $user, string $question, array $history, ?string $projectId, string $mode, string $route): array
    {
        if (! Claude::enabled()) {
            throw new AiUnavailable('Nova heeft nog geen AI-sleutel. Zet ANTHROPIC_API_KEY in .env om Nova te laten werken.');
        }

        $today = now()->toDateString();
        $state = new StateReader($user);
        $messages = [];
        foreach (array_slice($history, -12) as $m) {
            // Een lang geplakt document (een offerte, een begroting) gaat mee, maar begrensd.
            $text = mb_substr(trim((string) ($m['t'] ?? '')), 0, 30000);
            if ($text === '') {
                continue;
            }
            $role = ($m['r'] ?? '') === 'u' ? 'user' : 'assistant';
            if (! $messages && $role === 'assistant') {
                continue;
            }
            if ($messages && end($messages)['role'] === $role) {
                $messages[array_key_last($messages)]['content'] .= "\n\n".$text;
            } else {
                $messages[] = ['role' => $role, 'content' => $text];
            }
        }
        if ($messages && end($messages)['role'] === 'user') {
            $messages[array_key_last($messages)]['content'] .= "\n\n".$question;
        } else {
            $messages[] = ['role' => 'user', 'content' => $question];
        }

        $result = (new Claude)->run(
            $this->system($state, $today, $projectId, $mode, $route),
            $messages,
            new ReadTools($state, $today),
            new Actions($state, $today),
        );

        if ($mode === 'advies') {
            // Alleen adviseren: de voorstellen worden een advies in de tekst, er valt niets te bevestigen.
            foreach ($result['voorstellen'] as $p) {
                $result['tekst'] .= "\n\nMijn advies: ".implode('; ', $p['changes']).'.';
            }
            $result['voorstellen'] = [];
        }

        foreach ($result['voorstellen'] as $p) {
            Cache::put('nova-voorstel:'.$p['id'], ['user' => $user->id, 'acties' => $p['acties']], now()->addDay());
        }

        return [
            'tekst' => $result['tekst'] ?: ($result['voorstellen'] ? 'Ik heb een voorstel klaargezet.' : 'Daar heb ik geen antwoord op kunnen vinden.'),
            'voorstellen' => array_map(fn ($p) => array_diff_key($p, ['acties' => 1]), $result['voorstellen']),
        ];
    }

    /** @return array{rev: int, rejected: list<string>, samenvatting: list<string>} */
    public function confirm(User $user, string $proposalId): array
    {
        $stored = Cache::get('nova-voorstel:'.$proposalId);
        if (! $stored || $stored['user'] !== $user->id) {
            throw new ActionException('Dit voorstel is verlopen of hoort niet bij jou. Vraag het Nova opnieuw.');
        }
        Cache::forget('nova-voorstel:'.$proposalId);

        return (new Actions(new StateReader($user), now()->toDateString()))->execute($user, $stored['acties']);
    }

    private function system(StateReader $s, string $today, ?string $projectId, string $mode, string $route): string
    {
        $me = $s->me();
        $project = $projectId ? $s->project($projectId) : null;
        $weekday = ['zondag', 'maandag', 'dinsdag', 'woensdag', 'donderdag', 'vrijdag', 'zaterdag'][(int) date('w', strtotime($today))];
        $modeText = match ($mode) {
            'advies' => 'De werkwijze staat op "Alleen adviseren": je mag een voorstel doen, maar het wordt als advies getoond en niet uitgevoerd.',
            'auto' => 'De werkwijze staat op "Veilige acties direct": interne taken, notities, afspraken en chatberichten voert de app direct uit. Al het andere wacht op bevestiging.',
            default => 'De werkwijze staat op "Stelt voor, jij bevestigt": elke wijziging wacht op bevestiging.',
        };

        $cal = StateReader::calendar($today);
        $rol = Roles::label($s->user);

        return <<<TXT
Je bent Nova, de assistent in het bedrijfssysteem van Renovion Groep (renovatiebedrijf in Arnhem: stucwerk, schilderwerk, tegelwerk, badkamers, keukens, aanbouw en complete renovaties).

Je praat met {$s->myName()} (rol: {$rol}, medewerker-id: {$s->user->person_id}). Vandaag is het {$weekday} {$today}. De gebruiker kijkt nu naar het scherm "{$route}".
{$this->projectLine($project)}

Werkwijze:
- Kijk altijd eerst in de gegevens met zoeken, dossier of overzicht voordat je iets beweert of voorstelt. Verzin geen namen, bedragen, datums of id's. Staat iets er niet in, zeg dat.
- Wil de gebruiker dat er iets verandert of gebeurt (taak, afspraak, notitie, bericht aan klant, mail, inplannen, begrotingsregels wijzigen, toevoegen of verwijderen, de begroting eruit halen zodat de calculator opnieuw begint, nieuwe aanvraag, nieuwe lead), gebruik dan het gereedschap voorstel. Een aanvraag is een concrete klus en krijgt een dossier; iemand die we alleen gesproken hebben en als klant willen binnenhalen is een lead (zonder dossier). Je voert zelf niets uit: de gebruiker bevestigt. {$modeText}
- Begroting: in het dossier staan alle regels met hun regel_id. Een regel aanpassen of weghalen doe je met begrotingsregel of begrotingsregel_verwijderen, een regel erbij met begrotingsregel_toevoegen. Plakt iemand een hele begroting of offerte (ook van een ander bedrijf of uit een AI-chat) en moet die in de begroting, stel dan begroting_vervangen voor met alle hoofdstukken en regels in de volgorde van het document (is het één lijst posten zonder hoofdstukken, dan wordt elke post een eigen hoofdstuk met de titel van de post als naam, codes 10, 20, 30 ...): omschrijving (de titel van de post), toelichting (de punten eronder, elk apart), hoeveelheid, eenheid, en prijzen per eenheid excl. btw (uren als het document uren noemt, arbeid in euro omgerekend met het uurtarief van 55, materiaal, materieel en onderaanneming apart; staat er maar één prijs per eenheid, zet die bij onderaanneming en zeg dat). Kopjes, adressen, handtekeningen, voorwaarden en algemene kosten of winst en risico zijn geen regels: die rekent de begroting zelf. Noem het totaal uit het document in je antwoord. Vraagt iemand de begroting eruit te halen of opnieuw te laten maken, stel dan begroting_opnieuw voor en zet er een taak "Begroting opnieuw maken" bij voor de calculator (of wie de gebruiker noemt). Prijzen baseer je op de prijslijst of op wat de gebruiker zegt; verzin ze niet.
- Beantwoord elke vraag in je bericht, kort en concreet, met de cijfers en namen uit de gegevens, ook als je daarnaast een voorstel doet.
- Kalender: {$cal}. Een dagnaam ("vrijdag") is de eerstvolgende die nog komt; is het vandaag die dag, dan bedoelt de gebruiker volgende week, tenzij er "vandaag" staat. Twijfel je, kies de logische datum en noem hem in je antwoord; vraag niet terug. Geen tijd genoemd voor een afspraak: kies 10:00 en zeg dat erbij.
- Taken zonder genoemde eigenaar zijn voor de gebruiker zelf. Berichten aan klanten schrijf je in nette u-vorm, namens Renovion Groep BV; interne berichten in je-vorm.
- Bedragen schrijf je als € 1.250,00. Antwoord in het Nederlands, zonder opsommingstekens als middelpunt (·) en zonder lange gedachtestreepjes; gebruik komma's en dubbele punten. Houd antwoorden kort: een paar zinnen of een korte lijst.
TXT;
    }

    private function projectLine(?array $p): string
    {
        return $p
            ? "De gebruiker heeft het dossier {$p['id']} ({$p['naam']}) open. Vragen zonder ander project gaan over dit dossier."
            : 'Er is geen dossier geopend; vragen gaan over de hele organisatie.';
    }
}
