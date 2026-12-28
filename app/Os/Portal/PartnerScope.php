<?php

namespace App\Os\Portal;

use App\Models\OsRow;
use App\Models\User;
use App\Os\Layout;

/**
 * Wat een onderaannemer ziet en mag in het partnerportaal.
 *
 * Hij ziet zijn eigen bedrijfsdossier, de prijsaanvragen waarvoor hij is
 * uitgenodigd of die hij gegund kreeg (zonder budget en zonder de prijzen van
 * anderen), zijn eigen werkbonnen en klussen, en van de projecten alleen
 * naam en adres. Hij levert zijn documenten aan, dient een prijs in en
 * werkt zijn werkbonnen bij; goedkeuren en keuren doet Renovion.
 *
 * In het portaal geeft hij ook zijn beschikbaarheid door (partnerBesch), stelt
 * hij vragen (partnerVragen) en dient hij facturen in (partnerFact). Daarvan
 * ziet hij alleen wat van zijn eigen bedrijf is; koppelen aan een project,
 * antwoorden en goedkeuren doet Renovion.
 *
 * Sinds ronde 39 (prototype van 10 december 2026): facturen gaan via subInv (indienen, daarna is de route van
 * Renovion), overeenkomsten die Renovion aanbiedt staan in pdocs (de partner tekent ze), en een nieuw
 * rekeningnummer zet hij klaar in pendingBank; Renovion controleert het en zet het pas dan in iban/giban.
 */
final class PartnerScope
{
    private const WHOLE_READ = ['v', 'seq', 'prefs', 'autoInit'];

    /** Wat Renovion over een partner beslist; dat past hij zelf niet aan. */
    private const SUB_LOCKED = ['keurmerk', 'blocked', 'blockReden', 'rating', 'checks', 'idCheck', 'raam', 'opdrachten', 'empId', 'tarief', 'tariefUit'];

    /** Bankgegevens: tijdens het aanmelden vult de partner ze zelf in, daarna alleen via pendingBank (controle door Renovion). */
    private const SUB_BANK = ['iban', 'giban'];

    /** Velden van een werkbon die de partner zelf invult. */
    /** Wat de partner zelf in het portaal aanlevert: één regel per bericht, altijd met zijn eigen bedrijf in `sub`. */
    private const OWN = ['partnerBesch', 'partnerVragen', 'partnerFact'];

    private const WB_FIELDS = ['uren', 'checklist', 'fotos', 'materialen', 'opm', 'obstakels', 'getekend', 'notitie', 'notities', 'opmerking', 'eind', 'log', 'handtekening', 'sig', 'start', 'pauze'];

    private const WB_OWN_STATUS = ['uitgegeven', 'uitvoering', 'controle'];

    private const PROJECT_FIELDS = ['id', 'naam', 'adres', 'plaats', 'type', 'phase', 'leider', 'progress', 'planned', 'kleur', 'start', 'eind'];

    private const EMP_FIELDS = ['id', 'naam', 'rol', 'type', 'tel', 'mail', 'sysrol', 'status'];

    /** @return array{person: ?string, sid: ?string, rfqs: list<string>, pids: list<string>, blocks: list<string>} */
    public static function for(User $user): array
    {
        $person = $user->person_id;
        $sid = null;
        $mail = strtolower($user->email);

        foreach (OsRow::query()->where('collection', 'subs')->whereNotNull('value')->where('path', 'not like', '%/#order')->pluck('value') as $json) {
            $s = Json::decode($json);
            if (is_object($s) && (($person && (($s->id ?? null) === $person || ($s->empId ?? null) === $person)) || strtolower((string) ($s->mail ?? '')) === $mail)) {
                $sid = (string) $s->id;
                break;
            }
        }

        $rfqs = [];
        $pids = [];
        if ($sid) {
            foreach (OsRow::query()->where('collection', 'rfqs')->whereNotNull('value')->where('path', 'not like', '%/#order')->pluck('value') as $json) {
                $r = Json::decode($json);
                if (is_object($r) && (in_array($sid, (array) ($r->invited ?? []), true) || ($r->awardedTo ?? null) === $sid)) {
                    $rfqs[] = (string) $r->id;
                    $pids[] = (string) ($r->pid ?? '');
                }
            }
        }

        // Ook het project van een overeenkomst per klus, van een factuur die Renovion voor hem koppelde en van een facturatiebon die hij kreeg
        if ($sid) {
            foreach (OsRow::query()->whereIn('collection', ['pdocs', 'subInv', 'fbons'])->whereNotNull('value')->where('path', 'not like', '%/#order')->pluck('value') as $json) {
                $x = Json::decode($json);
                if (is_object($x) && ($x->sid ?? null) === $sid && ! in_array($x->status ?? null, ['ingetrokken', 'concept'], true)) {
                    $pids[] = (string) ($x->pid ?? '');
                }
            }
        }

        $blocks = [];
        if ($person) {
            foreach (OsRow::query()->whereIn('collection', ['werkbonnen', 'blocks'])->whereNotNull('value')->where('path', 'not like', '%/#order')->get(['collection', 'path', 'value']) as $row) {
                $x = Json::decode($row->value);
                if (is_object($x) && ($x->emp ?? null) === $person) {
                    $pids[] = (string) ($x->pid ?? '');
                    if ($row->collection === 'blocks') {
                        $blocks[] = (string) $x->id;
                    }
                }
            }
        }

        return ['person' => $person, 'sid' => $sid, 'rfqs' => $rfqs, 'pids' => array_values(array_unique(array_filter($pids))), 'blocks' => $blocks];
    }

    public function read(array $scope, string $path, string $collection, string $value): ?string
    {
        $key = Layout::keyOf($path);

        if ($key === null) {
            return in_array($collection, self::WHOLE_READ, true) || preg_match('/^r\d+[a-z]*$/', $collection) ? $value : null;
        }

        if ($key === '#order') {
            $keys = (array) (Json::decode($value) ?? []);
            $visible = match ($collection) {
                'subs' => array_filter([$scope['sid']]),
                'rfqs' => $scope['rfqs'],
                'projects' => $scope['pids'],
                'blocks' => $scope['blocks'],
                'emps' => $keys,
                'werkbonnen' => null,
                'partnerBesch', 'partnerVragen', 'partnerFact' => $this->ownKeys($collection, $scope['sid']),
                'subInv', 'pdocs' => $this->ownKeys($collection, $scope['sid'], 'sid'),
                'inkoop' => $this->ownKeys($collection, $scope['sid'], 'bySub'),
                'fbons' => $this->ownKeys($collection, $scope['sid'], 'sid'),
                default => [],
            };
            if ($visible === null) {
                return Json::encode(array_values(array_filter($keys, fn ($k) => $this->ownWorkOrder($scope, $k))));
            }

            return Json::encode(array_values(array_filter($keys, fn ($k) => in_array($k, $visible, true))));
        }

        $item = Json::decode($value);

        return match ($collection) {
            'subs' => $key === $scope['sid'] ? $value : null,
            'rfqs' => in_array($key, $scope['rfqs'], true) ? Json::encode($this->rfq($item, $scope['sid'])) : null,
            'werkbonnen' => is_object($item) && ($item->emp ?? null) === $scope['person'] ? $value : null,
            'blocks' => in_array($key, $scope['blocks'], true) ? $value : null,
            'klus' => in_array($key, $scope['blocks'], true) ? $value : null,
            'projects' => in_array($key, $scope['pids'], true) ? Json::encode($this->project($item)) : null,
            'emps' => $key === $scope['person'] ? $value : Json::encode($this->pick($item, $scope['sid'] && is_object($item) && ($item->sub ?? null) === $scope['sid'] ? [...self::EMP_FIELDS, 'sub', 'certs'] : self::EMP_FIELDS, ['certs' => [], 'afwezig' => []])),
            'subInv', 'pdocs' => $scope['sid'] && is_object($item) && ($item->sid ?? null) === $scope['sid'] ? $value : null,
            'inkoop' => $scope['sid'] && is_object($item) && ($item->bySub ?? null) === $scope['sid'] ? $value : null,
            'fbons' => ($slip = $this->ownSlip($scope['sid'], $item)) ? Json::encode($slip) : null,
            'partnerBesch', 'partnerVragen', 'partnerFact' => $scope['sid'] && is_object($item) && ($item->sub ?? null) === $scope['sid'] ? $value : null,
            default => null,
        };
    }

    public function write(array $scope, string $path, ?string $old, ?string $new): bool|string
    {
        $collection = Layout::collectionOf($path);
        $key = Layout::keyOf($path);

        if ($key === null) {
            return $collection === 'seq' ? Json::maxMerge($old, $new) : false;
        }
        if ($key === '#order') {
            return Json::mergeOrder($old, $new, fn () => true);
        }
        if ($new === null) {
            return false;
        }

        $item = Json::decode($new);
        $prev = Json::decode($old);

        switch ($collection) {
            case 'subs':
                if ($key !== $scope['sid'] || ! is_object($prev) || ! is_object($item)) {
                    return false;
                }
                // Tijdens het aanmelden (keurmerk "nieuw") rondt de partner de aanmelding af: dan gaat het dossier
                // naar "in beoordeling". Het tarief bepaalt altijd Renovion, ook tijdens het aanmelden.
                $onboarding = ($prev->keurmerk ?? null) === 'nieuw';
                $done = $onboarding && ($item->keurmerk ?? null) === 'beoordeling' && Json::get($item, 'inv.done') === true;
                foreach ($onboarding ? self::SUB_LOCKED : [...self::SUB_LOCKED, ...self::SUB_BANK] as $field) {
                    if (property_exists($prev, $field)) {
                        $item->{$field} = $prev->{$field};
                    } else {
                        unset($item->{$field});
                    }
                }
                if ($done) {
                    $item->keurmerk = 'beoordeling';
                }

                // Documenten levert de partner zelf aan (net als in het prototype); het keurmerk geeft Renovion.
                return Json::encode($item);

            case 'rfqs':
                if (! in_array($key, $scope['rfqs'], true) || ! is_object($prev)) {
                    return false;
                }
                $out = clone $prev;
                $bids = array_values(array_filter((array) ($prev->bids ?? []), fn ($b) => ($b->sub ?? null) !== $scope['sid']));
                $mine = array_values(array_filter((array) ($item->bids ?? []), fn ($b) => is_object($b) && ($b->sub ?? null) === $scope['sid']));
                $out->bids = [...$bids, ...array_slice($mine, 0, 1)];

                return Json::encode($out);

            case 'werkbonnen':
                if (! is_object($prev) || ($prev->emp ?? null) !== $scope['person'] || ! is_object($item)) {
                    return false;
                }
                $out = Json::onlyFields($prev, $item, self::WB_FIELDS);
                if (in_array($item->status ?? '', self::WB_OWN_STATUS, true) && in_array($prev->status ?? '', self::WB_OWN_STATUS, true)) {
                    $out->status = $item->status;
                }

                return Json::encode($out);

            case 'klus':
                return in_array($key, $scope['blocks'], true);

            case 'emps':
                // Certificaten van zijn eigen vakmensen houdt de partner zelf bij; de rest van een vakman is van Renovion.
                if (! is_object($prev) || ! is_object($item) || ! ($key === $scope['person'] || ($scope['sid'] && ($prev->sub ?? null) === $scope['sid']))) {
                    return false;
                }

                return Json::encode(Json::onlyFields($prev, $item, ['certs']));

            case 'subInv':
                return $prev === null ? $this->invoice($scope, $key, $item) : false;

            case 'pdocs':
                return $this->signDoc($scope, $prev, $item);

            case 'inkoop':
                return $prev === null ? $this->receipt($scope, $key, $item) : false;

            case 'partnerBesch':
            case 'partnerVragen':
            case 'partnerFact':
                return $this->own($collection, $scope, $key, $prev, $item);

            case 'notifs':
            case 'outbox':
            case 'ai.audit':
                return $prev === null;

            default:
                return false;
        }
    }

    /**
     * Beschikbaarheid, vragen en facturen van de partner zelf. Hij zet er nieuwe bij voor zijn eigen bedrijf en
     * trekt een beschikbaarheid of factuur in zolang Renovion er nog niets mee deed; de status verder is van Renovion.
     */
    private function own(string $collection, array $scope, string $key, mixed $prev, mixed $item): bool|string
    {
        $sid = $scope['sid'];
        if (! $sid || ! is_object($item) || ($item->sub ?? null) !== $sid || (string) ($item->id ?? '') !== $key) {
            return false;
        }
        $text = fn (string $field, int $max) => mb_substr(trim((string) (is_scalar($item->{$field} ?? null) ? $item->{$field} : '')), 0, $max);
        $date = fn (string $field) => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) (is_scalar($item->{$field} ?? null) ? $item->{$field} : '')) === 1 ? (string) $item->{$field} : null;
        $today = now()->toDateString();

        if ($prev !== null) {
            // Bestaand: alleen wijzigen of intrekken wat nog open staat (een vraag blijft staan zoals hij is gesteld).
            $open = ['partnerBesch' => 'open', 'partnerFact' => 'ingediend'][$collection] ?? null;
            if (! is_object($prev) || ($prev->sub ?? null) !== $sid || $open === null || ($prev->status ?? null) !== $open) {
                return false;
            }
            $out = clone $prev;
            if (($item->status ?? null) === 'ingetrokken') {
                $out->status = 'ingetrokken';
            } elseif ($collection === 'partnerBesch') {
                $van = $date('van');
                $tot = $date('tot');
                if ($van && $tot && $tot >= $van) {
                    $out->van = $van;
                    $out->tot = $tot;
                    $out->note = $text('note', 500);
                }
            }

            return Json::encode($out);
        }

        if ($collection === 'partnerBesch') {
            $van = $date('van');
            $tot = $date('tot');

            return $van && $tot && $tot >= $van
                ? Json::encode(['id' => $key, 'sub' => $sid, 'van' => $van, 'tot' => $tot, 'note' => $text('note', 500), 'd' => $today, 'status' => 'open'])
                : false;
        }

        if ($collection === 'partnerVragen') {
            $txt = $text('txt', 4000);

            return $txt === '' ? false : Json::encode(array_filter([
                'id' => $key, 'sub' => $sid, 'van' => 'partner', 'naam' => $text('naam', 120), 'txt' => $txt,
                'd' => $today, 'tijd' => $text('tijd', 5), 'over' => $text('over', 160),
            ], fn ($v) => $v !== ''));
        }

        $url = $text('url', 200);
        if (! is_numeric($item->bedrag ?? null) || (float) $item->bedrag <= 0 || $text('nr', 60) === '' || ($url !== '' && ! str_starts_with($url, '/os/bestanden/'))) {
            return false;
        }
        $btw = (int) (is_numeric($item->btw ?? null) ? $item->btw : 21);

        return Json::encode(array_filter([
            'id' => $key, 'sub' => $sid, 'nr' => $text('nr', 60), 'datum' => $date('datum') ?? $today, 'bedrag' => round((float) $item->bedrag, 2),
            'btw' => in_array($btw, [0, 9, 21], true) ? $btw : 21,
            'oms' => $text('oms', 300), 'ref' => $text('ref', 160), 'pid' => $text('pid', 40), 'bestand' => $text('bestand', 200), 'url' => $url,
            'd' => $today, 'status' => 'ingediend',
        ], fn ($v) => $v !== ''));
    }

    /**
     * Een nieuwe factuur van de partner: altijd van zijn eigen bedrijf, met status ingediend, op een eigen klus of
     * zonder project (zijn klus stond er niet bij); dan koppelt Renovion hem bij het beoordelen.
     */
    private function invoice(array $scope, string $key, mixed $item): bool|string
    {
        $sid = $scope['sid'];
        if (! $sid || ! is_object($item) || (string) ($item->id ?? '') !== $key || ($item->sid ?? null) !== $sid) {
            return false;
        }
        $text = fn (mixed $v, int $max) => mb_substr(trim((string) (is_scalar($v) ? $v : '')), 0, $max);
        $pid = $text($item->pid ?? '', 40);
        if (! is_numeric($item->bedrag ?? null) || (float) $item->bedrag <= 0 || $text($item->nr ?? '', 60) === '' || ($pid !== '' && ! in_array($pid, $scope['pids'], true))) {
            return false;
        }
        // Hoort de factuur bij een facturatiebon, dan ligt het project vast: dat van de bon.
        $slip = $this->slip($sid, $text($item->fbon ?? '', 40));
        $pid = $slip ? (string) ($slip->pid ?? '') : $pid;
        $today = now()->toDateString();
        $file = null;
        if (is_object($item->file ?? null)) {
            $url = $text($item->file->url ?? '', 200);
            $file = array_filter(['naam' => $text($item->file->naam ?? '', 200), 'size' => is_numeric($item->file->size ?? null) ? (int) $item->file->size : null, 'url' => str_starts_with($url, '/os/bestanden/') ? $url : null], fn ($v) => $v !== null && $v !== '');
        }
        $d = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($item->d ?? '')) === 1 ? (string) $item->d : $today;

        return Json::encode(array_filter([
            'id' => $key, 'sid' => $sid, 'pid' => $pid, 'nr' => $text($item->nr, 60), 'd' => $d, 'in' => $today,
            'bedrag' => round((float) $item->bedrag, 2), 'verlegd' => (bool) ($item->verlegd ?? true), 'oms' => $text($item->oms ?? '', 300),
            'file' => $file ?: null, 'fbon' => $slip ? (string) $slip->nr : null, 'bron' => 'portal', 'st' => 'ingediend',
            'log' => [['st' => 'ingediend', 'd' => $today, 'door' => $text(Json::get($item, 'log.0.door') ?? '', 120), 'txt' => 'Ingediend via partnerportaal']],
        ], fn ($v) => $v !== null && $v !== ''));
    }

    /** De facturatiebon met dit nummer, als die naar dit partnerbedrijf is verstuurd. */
    private function slip(?string $sid, string $nr): ?object
    {
        return $nr === '' ? null : $this->ownSlip($sid, Json::decode(OsRow::query()->where('path', 'fbons/'.$nr)->value('value')));
    }

    /**
     * Een facturatiebon zoals de partner hem ziet: alleen de zijne en pas als hij verstuurd is, zonder het ingescande origineel
     * (daar staan de afspraken van Renovion met de opdrachtgever op) en zonder wat kantoor er intern bij houdt.
     */
    private function ownSlip(?string $sid, mixed $slip): ?object
    {
        if (! $sid || ! is_object($slip) || ($slip->sid ?? null) !== $sid || ($slip->status ?? null) !== 'verzonden') {
            return null;
        }
        $out = clone $slip;
        // Van een gecorrigeerde bon ziet hij alleen welke datum de vervangen versie had.
        if (is_array($out->corr ?? null)) {
            $out->corr = array_map(fn ($c) => (object) ['was' => (object) ['d' => Json::get($c, 'was.d')]], $out->corr);
        }
        unset($out->scan, $out->bronNr, $out->door);

        return $out;
    }

    /** Een bon die de partner inlevert (ronde 39w): komt ter controle bij de projectleider, op een eigen klus. */
    private function receipt(array $scope, string $key, mixed $item): bool|string
    {
        $sid = $scope['sid'];
        if (! $sid || ! is_object($item) || (string) ($item->nr ?? '') !== $key || ($item->bySub ?? null) !== $sid || ! in_array((string) ($item->pid ?? ''), $scope['pids'], true)
            || ! is_numeric($item->bedrag ?? null) || (float) $item->bedrag <= 0) {
            return false;
        }
        $text = fn (mixed $v, int $max) => mb_substr(trim((string) (is_scalar($v) ? $v : '')), 0, $max);
        $today = now()->toDateString();
        $file = null;
        if (is_object($item->file ?? null)) {
            $url = $text($item->file->url ?? '', 200);
            $file = array_filter(['naam' => $text($item->file->naam ?? '', 200), 'size' => is_numeric($item->file->size ?? null) ? (int) $item->file->size : null, 'url' => str_starts_with($url, '/os/bestanden/') ? $url : null], fn ($v) => $v !== null && $v !== '');
        }

        return Json::encode(array_filter([
            'nr' => $key, 'lev' => $text($item->lev ?? '', 120), 'pid' => (string) $item->pid, 'po' => '', 'datum' => $today, 'verval' => now()->addDays(30)->toDateString(),
            'bedrag' => round((float) $item->bedrag, 2), 'status' => 'ontvangen', 'soort' => in_array($item->soort ?? 'm', ['m', 'e', 'v', 'o'], true) ? ($item->soort ?? 'm') : 'm',
            'ch' => '', 'file' => $file ?: null, 'bySub' => $sid, 'door' => $text($item->door ?? '', 120), 'oms' => $text($item->oms ?? '', 300),
        ], fn ($v) => $v !== null));
    }

    /** Een aangeboden overeenkomst tekenen: alleen van aangeboden naar getekend, met naam, datum en tijd. */
    private function signDoc(array $scope, mixed $prev, mixed $item): bool|string
    {
        if (! $scope['sid'] || ! is_object($prev) || ! is_object($item) || ($prev->sid ?? null) !== $scope['sid'] || ($prev->status ?? null) !== 'aangeboden' || ($item->status ?? null) !== 'getekend') {
            return false;
        }
        $naam = mb_substr(trim((string) (is_scalar($item->signedBy ?? null) ? $item->signedBy : '')), 0, 120);
        if ($naam === '') {
            return false;
        }
        $out = clone $prev;
        $out->status = 'getekend';
        $out->signedBy = $naam;
        $out->signedAt = now()->toDateString();
        $out->sigT = mb_substr((string) (is_scalar($item->sigT ?? null) ? $item->sigT : ''), 0, 8);

        return Json::encode($out);
    }

    /** @return list<string> de sleutels in een eigen collectie die van dit partnerbedrijf zijn */
    private function ownKeys(string $collection, ?string $sid, string $field = 'sub'): array
    {
        if (! $sid || ! in_array($collection, [...self::OWN, 'subInv', 'pdocs', 'inkoop', 'fbons'], true)) {
            return [];
        }
        $keys = [];
        foreach (OsRow::query()->where('collection', $collection)->whereNotNull('value')->where('path', 'not like', '%/#order')->get(['path', 'value']) as $row) {
            $x = Json::decode($row->value);
            if (is_object($x) && ($x->{$field} ?? null) === $sid && ($collection !== 'fbons' || ($x->status ?? null) === 'verzonden')) {
                $keys[] = (string) Layout::keyOf($row->path);
            }
        }

        return $keys;
    }

    private function ownWorkOrder(array $scope, string $key): bool
    {
        $x = Json::decode(OsRow::query()->where('path', 'werkbonnen/'.$key)->value('value'));

        return is_object($x) && ($x->emp ?? null) === $scope['person'];
    }

    private function rfq(object $r, ?string $sid): object
    {
        $r->bids = array_values(array_filter((array) ($r->bids ?? []), fn ($b) => is_object($b) && ($b->sub ?? null) === $sid));
        $r->invited = array_values(array_filter((array) ($r->invited ?? []), fn ($s) => $s === $sid));
        unset($r->budget, $r->marge, $r->verkoop, $r->sale);

        return $r;
    }

    private function project(object $p): object
    {
        return $this->pick($p, self::PROJECT_FIELDS, [
            'clientId' => '', 'begroting' => null, 'offerte' => null, 'docs' => [], 'activity' => [], 'intake' => new \stdClass,
            'termijnen' => [], 'uren' => [], 'regieMat' => [], 'mw' => [], 'kosten' => 0, 'waarde' => 0, 'bouw' => new \stdClass,
        ]);
    }

    private function pick(mixed $item, array $fields, array $defaults = []): object
    {
        $out = (object) $defaults;
        foreach ($fields as $field) {
            if (is_object($item) && property_exists($item, $field)) {
                $out->{$field} = $item->{$field};
            }
        }

        return $out;
    }
}
