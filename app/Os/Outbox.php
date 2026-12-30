<?php

namespace App\Os;

use App\Enums\UserRole;
use App\Mail\OutboxMail;
use App\Models\OsFile;
use App\Models\OsRow;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * De outbox gaat echt de deur uit (besluit 19 december 2026).
 *
 * De app zet een mail in de outbox (`outbox/{sleutel}`) met de inhoud al
 * ingevuld (`mail`: aanhef, kop, alinea's, knop, groet; zie "Mails echt
 * versturen" in app.js). Na het opslaan verstuurt de server elke nieuwe regel
 * die een medewerker aanmaakte, in de huisstijl, en zet de uitkomst terug in
 * dezelfde regel: `st` (verzonden, mislukt, geen-adres, geen-mailserver,
 * whatsapp), `op` en `fout`. Bij een offerte of factuur krijgt wie hem
 * verstuurde een bevestiging, en van elke offerte gaat een kopie naar kantoor
 * (30 december 2026, adres in de Huisstijl, leeg = geen kopie).
 *
 * Nooit: in de demo-omgeving, voor regels van een klant of partner (die mogen
 * ook outbox-regels maken), of voor regels die er al stonden.
 */
final class Outbox
{
    private const MONTHS = ['januari', 'februari', 'maart', 'april', 'mei', 'juni', 'juli', 'augustus', 'september', 'oktober', 'november', 'december'];

    /** @var array<int, array{user: User, keys: list<string>}> per gebruiker wat er na dit verzoek weg moet */
    private array $pending = [];

    private bool $registered = false;

    /**
     * Na een opslag: onthoud de nieuwe outbox-regels en verstuur ze zodra het
     * antwoord de deur uit is (de app wacht er dan niet op).
     *
     * @param  array<string, array{0: ?string, 1: ?string}>  $accepted  pad => [oud, nieuw]
     */
    public function collect(User $user, array $accepted): void
    {
        if (Space::isDemo() || $user->demo || $user->isExternal()) {
            return;
        }

        $keys = [];
        foreach ($accepted as $path => [$old, $new]) {
            if ($old === null && $new !== null && str_starts_with($path, 'outbox/') && ! str_ends_with($path, '/#order')) {
                $keys[] = $path;
            }
        }
        if (! $keys) {
            return;
        }

        $this->pending[$user->id] ??= ['user' => $user, 'keys' => []];
        array_push($this->pending[$user->id]['keys'], ...$keys);

        if (! $this->registered) {
            $this->registered = true;
            app()->terminating(fn () => $this->flush());
        }
    }

    /** Verstuur wat er klaarstaat (ook los te roepen, bijvoorbeeld vanuit een script). */
    public function flush(): void
    {
        $pending = $this->pending;
        $this->pending = [];
        $this->registered = false;

        foreach ($pending as ['user' => $user, 'keys' => $keys]) {
            $updates = [];
            foreach (array_unique($keys) as $path) {
                $json = OsRow::query()->where('path', $path)->value('value');
                $entry = $json ? json_decode($json, true) : null;
                if (! is_array($entry) || isset($entry['st'])) {
                    continue;
                }
                $updates[] = [$path, json_encode($this->send($user, $entry), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)];
            }
            if ($updates) {
                // De uitkomst terug in de staat: de app ziet hem bij de volgende ronde.
                app(StateStore::class)->apply($user, $updates);
            }
        }
    }

    /**
     * Verstuur één mail en geef de regel terug met de uitkomst erin.
     *
     * @param  array<string, mixed>  $entry
     * @return array<string, mixed>
     */
    public function send(User $user, array $entry): array
    {
        $to = trim((string) ($entry['aan'] ?? ''));
        $now = now()->timezone('Europe/Amsterdam')->toIso8601String();

        if (stripos($to, 'whatsapp') === 0) {
            return $entry + ['st' => 'whatsapp', 'op' => $now];
        }
        if (! filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return $entry + ['st' => 'geen-adres', 'op' => $now, 'fout' => $to === '' ? 'Er is geen e-mailadres.' : '"'.$to.'" is geen e-mailadres.'];
        }
        if (! Invites::enabled()) {
            return $entry + ['st' => 'geen-mailserver', 'op' => $now, 'fout' => 'Er is geen mailserver gekoppeld.'];
        }

        $content = $this->content($entry);
        if (! $content['tekst'] && ! $content['kop']) {
            return $entry + ['st' => 'mislukt', 'op' => $now, 'fout' => 'De mail heeft geen tekst (gemaakt in een oude versie van de app). Ververs de pagina en verstuur hem opnieuw.'];
        }

        $soort = (string) ($entry['soort'] ?? '');
        try {
            Mail::to($to)->send(new OutboxMail((string) ($entry['onderwerp'] ?? ''), $content, $this->house($soort), $this->replyTo($soort), $this->files($entry)));
        } catch (Throwable $e) {
            report($e);

            return $entry + ['st' => 'mislukt', 'op' => $now, 'fout' => 'Versturen lukte niet. Probeer het later opnieuw.'];
        }
        Log::info('Mail verstuurd', ['aan' => $to, 'onderwerp' => $entry['onderwerp'] ?? '', 'door' => $user->email]);

        $entry += ['st' => 'verzonden', 'op' => $now];
        // Een offerte kan ook uit de Mailbuilder komen (sjabloon m6, Offerte beschikbaar).
        $offer = $soort === 'offerte' || ($entry['tpl'] ?? '') === 'm6';
        if ($offer || $soort === 'factuur') {
            $sender = trim((string) $user->email);
            if ($this->notify($sender, $user, $entry, $to, $offer ? $content['tekst'] : [])) {
                $entry['bevestiging'] = $sender;
            }
            $office = $offer ? $this->house()['offkopie'] : '';
            if (strcasecmp($office, $sender) !== 0 && $this->notify($office, $user, $entry, $to, $content['tekst'], true)) {
                $entry['kopie'] = $office;
            }
        }

        return $entry;
    }

    /**
     * Wat er in de mail komt, veilig: alleen tekst, de server maakt de opmaak.
     * Een knop naar het klant- of partnerportaal krijgt hier zijn adres: wie
     * nog geen eigen wachtwoord koos, krijgt de persoonlijke link waarmee hij
     * meteen binnen is.
     *
     * @param  array<string, mixed>  $entry
     * @return array{aanhef: string, kop: string, tekst: list<string>, knop: ?array{label: string, url: string}, groet: list<string>, vorm: string}
     */
    public function content(array $entry): array
    {
        $m = is_array($entry['mail'] ?? null) ? $entry['mail'] : [];
        $lines = fn ($v) => array_values(array_filter(array_map(fn ($x) => trim((string) $x), is_array($v) ? $v : preg_split('/\n\s*\n/', (string) $v)), fn ($x) => $x !== ''));

        $tekst = $lines($m['tekst'] ?? ($entry['tekst'] ?? []));
        $knop = null;
        if (is_array($m['knop'] ?? null) && trim((string) ($m['knop']['label'] ?? '')) !== '') {
            $url = $this->buttonUrl($m['knop'], $entry);
            if ($url) {
                $knop = ['label' => trim((string) $m['knop']['label']), 'url' => $url];
            }
        }

        return [
            'aanhef' => trim((string) ($m['aanhef'] ?? '')),
            'kop' => trim((string) ($m['kop'] ?? '')),
            'tekst' => $tekst,
            'knop' => $knop,
            'groet' => $lines(is_array($m['groet'] ?? null) ? $m['groet'] : explode("\n", (string) ($m['groet'] ?? ''))),
            'vorm' => ($m['vorm'] ?? 'u') === 'je' ? 'je' : 'u',
        ];
    }

    /**
     * Bijlagen die al in de app staan (`bijlagen`: [{naam, url}] met een url /os/bestanden/{id}), samen hoogstens 15 MB.
     * Bij een facturatiebon maakt de server de bon zelf als pdf, van de versie die op de server staat.
     *
     * @return list<array{path?: string, data?: string, name: string, mime: string}>
     */
    private function files(array $entry): array
    {
        $out = [];
        $total = 0;
        if (($entry['soort'] ?? '') === 'facturatiebon') {
            $nr = (string) ($entry['ref'] ?? '');
            $out[] = ['data' => SlipPdf::forNumber($nr), 'name' => "Facturatiebon {$nr}.pdf", 'mime' => 'application/pdf'];
        }
        foreach ((array) ($entry['bijlagen'] ?? []) as $b) {
            if (! is_array($b) || ! preg_match('#/os/bestanden/([0-9a-f-]{36})#i', (string) ($b['url'] ?? ''), $m)) {
                continue;
            }
            $file = OsFile::query()->find($m[1]);
            if (! $file || ! Storage::disk('local')->exists($file->disk_path) || ($total += (int) $file->size) > 15_000_000) {
                continue;
            }
            $name = trim((string) ($b['naam'] ?? '')) ?: $file->name;
            $out[] = ['path' => $file->disk_path, 'name' => Str::ascii($name) ?: 'bijlage', 'mime' => $file->mime];
        }

        return $out;
    }

    /** @param  array<string, mixed>  $knop */
    private function buttonUrl(array $knop, array $entry): ?string
    {
        $base = rtrim((string) config('app.url'), '/');

        return match ((string) ($knop['doel'] ?? '')) {
            'portaal' => $this->portalUrl((string) ($entry['pid'] ?? ''), '/servicehub'),
            'partner' => $this->partnerUrl((string) ($entry['sid'] ?? '')),
            'app' => $base.'/'.ltrim(preg_replace('#[^a-z0-9/_\-]#i', '', (string) ($knop['pad'] ?? '')), '/'),
            default => null,
        };
    }

    /** Het klantportaal voor dit project: de uitnodigingslink als de klant nog geen eigen wachtwoord heeft. */
    private function portalUrl(string $pid, string $path): ?string
    {
        $project = $pid !== '' ? json_decode((string) OsRow::query()->where('path', 'projects/'.$pid)->value('value'), true) : null;
        if (! is_array($project)) {
            return null;
        }
        $cid = (string) ($project['clientId'] ?? '');

        // Elke klanttoegang (extraUser met rol Klant) op een project van dezelfde klant geeft toegang tot dit project.
        foreach (OsRow::query()->where('collection', 'extraUsers')->where('path', 'not like', '%#order')->whereNotNull('value')->get(['path', 'value']) as $row) {
            $person = json_decode((string) $row->value, true);
            if (! is_array($person) || ($person['sysrol'] ?? '') !== 'Klant' || ($person['status'] ?? '') === 'gedeactiveerd') {
                continue;
            }
            $scope = (string) ($person['scope'] ?? '');
            $scoped = $scope === $pid ? $project : json_decode((string) OsRow::query()->where('path', 'projects/'.$scope)->value('value'), true);
            if (! is_array($scoped) || (string) ($scoped['clientId'] ?? '') !== $cid) {
                continue;
            }
            $account = User::query()->where('demo', false)->where('person_id', Layout::keyOf($row->path))->where('active', true)->first();
            if ($account) {
                return $account->must_change_password ? Invites::link($account) : rtrim((string) config('app.url'), '/').$path;
            }
        }

        return null;
    }

    private function partnerUrl(string $sid): ?string
    {
        $base = rtrim((string) config('app.url'), '/').'/partner';
        if ($sid === '') {
            return $base;
        }
        $sub = json_decode((string) OsRow::query()->where('path', 'subs/'.$sid)->value('value'), true);
        $ids = array_filter([$sid, is_array($sub) ? ($sub['empId'] ?? null) : null]);
        $account = User::query()->where('demo', false)->whereIn('person_id', $ids)->where('active', true)->where('role', UserRole::Onderaannemer)->first();

        return $account && $account->must_change_password ? Invites::link($account) : $base;
    }

    /**
     * Meld dat een offerte of factuur is verstuurd: aan wie hem verstuurde, en bij een offerte ook aan kantoor.
     * Geen gewone cc: in de knop van de klant kan zijn persoonlijke inloglink zitten. Wie die opent is ingelogd als
     * de klant, en na het kiezen van een wachtwoord werkt hij voor de klant niet meer. Hier gaat de knop naar het dossier.
     *
     * @param  list<string>  $sent  de tekst die de klant kreeg, komt eronder
     */
    private function notify(string $mail, User $user, array $entry, string $to, array $sent, bool $office = false): bool
    {
        if (! filter_var($mail, FILTER_VALIDATE_EMAIL) || strcasecmp($mail, $to) === 0) {
            return false;
        }

        $soort = ($entry['soort'] ?? '') === 'factuur' ? 'Factuur' : 'Offerte';
        $project = ($entry['pid'] ?? '') ? json_decode((string) OsRow::query()->where('path', 'projects/'.$entry['pid'])->value('value'), true) : null;
        $ref = trim((string) ($entry['ref'] ?? ($soort === 'Offerte' ? ($project['offerte']['nr'] ?? '') : '')));
        $naam = Str::ucfirst(trim((string) $user->name) ?: 'collega');
        $tijd = now()->timezone('Europe/Amsterdam');
        $content = [
            'aanhef' => $office ? '' : 'Hoi '.strtok($naam, ' ').',',
            'kop' => trim($soort.' '.$ref).' is verstuurd',
            'tekst' => array_values(array_filter([
                trim(($soort === 'Offerte' ? 'De offerte' : 'De factuur').' '.$ref).' is op '.$tijd->day.' '.self::MONTHS[$tijd->month - 1].' om '.$tijd->format('H:i').($office ? ' door '.$naam : '').' per mail verstuurd naar '.$to.'.',
                is_array($project) ? 'Project: '.($project['naam'] ?? '').' ('.($project['id'] ?? '').').' : null,
                'Onderwerp van de mail: "'.($entry['onderwerp'] ?? '').'".',
                ...($sent ? ['Dit stond in de mail:', ...$sent] : []),
            ])),
            'knop' => is_array($project) ? ['label' => 'Dossier openen', 'url' => rtrim((string) config('app.url'), '/').'/project-'.strtolower((string) $project['id'])] : null,
            'groet' => [],
            'vorm' => 'je',
        ];

        try {
            Mail::to($mail)->send(new OutboxMail(($office ? 'Kopie: ' : 'Bevestiging: ').lcfirst(trim($soort.' '.$ref)).' is verstuurd', $content, $this->house(), $office ? $user->email : null));

            return true;
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }

    /**
     * Bedrijfsgegevens uit de Huisstijl (Documenten → Huisstijl), voor de voet. Bij een facturatiebon is het
     * mailadres dat voor inkoopfacturen: daar hoort de factuur binnen te komen.
     */
    private function house(string $soort = ''): array
    {
        $prefs = json_decode((string) OsRow::query()->where('path', 'prefs')->value('value'), true);
        $h = is_array($prefs['huis'] ?? null) ? $prefs['huis'] : [];
        $mail = (string) ($h['mail'] ?? config('services.renovion.reply_to', 'info@renoviongroep.nl'));
        $inkoop = trim((string) ($h['inkoop'] ?? 'inkoop@renoviongroep.nl'));

        return [
            'naam' => (string) ($h['naam'] ?? 'Renovion Groep BV'),
            'adres' => trim(implode(', ', array_filter([(string) ($h['adres'] ?? ''), trim(($h['pc'] ?? '').' '.($h['plaats'] ?? ''))]))),
            'tel' => (string) ($h['tel'] ?? '+31 6 395 353 00'),
            'mail' => $soort === 'facturatiebon' && filter_var($inkoop, FILTER_VALIDATE_EMAIL) ? $inkoop : $mail,
            'kvk' => (string) ($h['kvk'] ?? ''),
            'offkopie' => trim((string) ($h['offkopie'] ?? 'info@renoviongroep.nl')),
        ];
    }

    /** Waar een antwoord heen gaat: het algemene adres, bij een facturatiebon het adres voor inkoopfacturen (daar komt de factuur binnen). */
    private function replyTo(string $soort): ?string
    {
        $mail = $this->house($soort)['mail'];

        return filter_var($mail, FILTER_VALIDATE_EMAIL) ? $mail : (config('services.renovion.reply_to') ?: null);
    }
}
