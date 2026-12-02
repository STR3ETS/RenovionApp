<?php

namespace App\Os;

use App\Enums\UserRole;
use App\Models\OsRow;
use App\Models\User;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * De demo-omgeving: een volledig gevuld systeem om te laten zien en mee te
 * oefenen, zonder dat er iets in het echte systeem verandert.
 *
 *  - De gegevens staan in eigen tabellen (zie Space). De beginstand staat
 *    in database/os/demo.json: de regels van de staat (pad => waarde) op de
 *    ankerdag. Hij begon als de demodata van het prototype en is daarna in
 *    de demo zelf aangevuld met alles wat de app erbij kreeg; snapshot()
 *    (php artisan os:demo --bewaar) schrijft de demo van dat moment terug als
 *    nieuwe beginstand. Bij het vullen schuiven alle datums mee naar vandaag,
 *    zodat de planning, de taken en de facturen er altijd actueel uitzien.
 *  - Er is één demo-account per rol (users.demo). Wie in de demo zit, wisselt
 *    bovenaan van rol: dat is echt inloggen als dat account, dus de server
 *    geeft precies wat die rol krijgt (een klant alleen zijn eigen project).
 *  - Demo-accounts krijgen nooit mail, en wat er in de demo met mensen
 *    gebeurt, maakt of wijzigt geen accounts (People::reconcile).
 *  - Elke nacht wordt de demo opnieuw gevuld (routes/console.php).
 */
final class Demo
{
    /** De dag waarop de demodata "vandaag" is (een vrijdag); alles schuift vanaf hier mee. */
    public const ANKER = '2026-10-30';

    /**
     * Eén account per rol, gekoppeld aan een persoon uit de demodata.
     * De eerste is het account waarmee je de demo binnenkomt.
     *
     * @var list<array{0: UserRole, 1: string, 2: string}> rol, persoon in de staat, naam
     */
    private const ACCOUNTS = [
        [UserRole::Admin, 'raphael', 'Raphael'],
        [UserRole::Directie, 'imad', 'Imad'],
        [UserRole::Sales, 'joris', 'Joris Kuipers'],
        [UserRole::Calculator, 'sanne', 'Sanne de Wit'],
        [UserRole::Projectleider, 'hanneke', 'Hanneke Vos'],
        [UserRole::Werkvoorbereider, 'fatima', 'Fatima Ouali'],
        [UserRole::Inkoper, 'u-inkoop', 'Bart Willems'],
        [UserRole::Administratie, 'u-admin', 'Lisa Hoekman'],
        [UserRole::Uitvoerder, 'mehmet', 'Mehmet Yildiz'],
        [UserRole::Onderaannemer, 'rob', 'Rob Jansen'],
        [UserRole::Klant, 'u-klant', 'Marieke Jansen'],
    ];

    private const MAANDEN = ['januari', 'februari', 'maart', 'april', 'mei', 'juni', 'juli', 'augustus', 'september', 'oktober', 'november', 'december'];

    private const MND = ['jan', 'feb', 'mrt', 'apr', 'mei', 'jun', 'jul', 'aug', 'sep', 'okt', 'nov', 'dec'];

    /** Het e-mailadres waarmee je de demo van buitenaf binnenkomt. */
    public static function login(): string
    {
        return Str::lower((string) config('services.renovion.demo_login', 'demo@renovion.nl'));
    }

    private static function mail(UserRole $role): string
    {
        $login = self::login();

        return $role === self::ACCOUNTS[0][0] ? $login : str_replace('@', '-'.$role->value.'@', $login);
    }

    public function exists(): bool
    {
        return User::query()->where('demo', true)->exists();
    }

    /**
     * De demo-accounts, aangemaakt als ze er nog niet zijn. Een nieuw account
     * krijgt een willekeurig wachtwoord dat niemand kent: binnenkomen gaat via
     * de knop in het gebruikersmenu (directie) of met het wachtwoord uit
     * password().
     *
     * @return array<string, User> rol (label) => account
     */
    public function accounts(): array
    {
        $out = [];
        foreach (self::ACCOUNTS as [$role, $person, $name]) {
            $mail = self::mail($role);
            $account = User::query()->whereRaw('lower(email) = ?', [$mail])->first();
            if ($account && ! $account->demo) {
                // Het adres is van een echt account: dat blijft van hem, deze rol doet in de demo niet mee.
                continue;
            }
            $account ??= new User(['email' => $mail, 'password' => Str::random(40)]);
            $account->forceFill([
                'name' => $name,
                'role' => $role,
                'active' => true,
                'person_id' => $person,
                'must_change_password' => false,
                'demo' => true,
            ])->save();
            $out[$role->label()] = $account;
        }

        return $out;
    }

    /** Het account waarmee je binnenkomt (Superadmin), of null als zijn adres van een echt account is. */
    public function entry(): ?User
    {
        return $this->accounts()[self::ACCOUNTS[0][0]->label()] ?? null;
    }

    /** Accounts en gegevens klaarzetten als ze er nog niet zijn. */
    public function ensure(): void
    {
        $this->accounts();
        if (! Space::run(true, fn () => OsRow::query()->exists())) {
            $this->fill();
        }
    }

    /** Een nieuw wachtwoord voor het account waarmee je binnenkomt, om de demo aan iemand anders te geven. */
    public function password(): ?string
    {
        $entry = $this->entry();
        if (! $entry) {
            return null;
        }
        $password = People::newPassword();
        $entry->forceFill(['password' => $password, 'must_change_password' => false])->save();

        return $password;
    }

    /**
     * Vul de demo (opnieuw) met de demodata, met de datums van vandaag. Open
     * schermen krijgen de verse gegevens bij hun volgende ronde: wat er niet
     * meer hoort, komt als verwijderd door.
     */
    public function fill(?DateTimeImmutable $today = null): void
    {
        $today ??= new DateTimeImmutable(now()->toDateString(), new DateTimeZone('UTC'));
        $rows = self::rows($today);

        Space::run(true, function () use ($rows) {
            DB::transaction(function () use ($rows) {
                $meta = Space::table('os_meta');
                DB::table($meta)->insertOrIgnore(['id' => 1, 'rev' => 0]);
                $rev = (int) DB::table($meta)->where('id', 1)->lockForUpdate()->value('rev') + 1;
                DB::table($meta)->where('id', 1)->update(['rev' => $rev]);
                $now = now();

                // Wat een vorige keer al als verwijderd is doorgegeven, kan nu echt weg.
                OsRow::query()->whereNull('value')->delete();
                OsRow::query()->whereNotIn('path', array_keys($rows))->update(['value' => null, 'rev' => $rev, 'updated_by' => null, 'updated_at' => $now]);

                $insert = [];
                foreach ($rows as $path => $value) {
                    $insert[] = ['path' => $path, 'collection' => Layout::collectionOf($path), 'value' => $value, 'rev' => $rev, 'updated_by' => null, 'created_at' => $now, 'updated_at' => $now];
                }
                foreach (array_chunk($insert, 200) as $chunk) {
                    OsRow::query()->upsert($chunk, ['path'], ['collection', 'value', 'rev', 'updated_by', 'updated_at']);
                }

                DB::table(Space::table('os_changes'))->delete();
                DB::table(Space::table('os_changes'))->insert(['rev' => $rev, 'user_id' => null, 'paths' => json_encode(['#demodata']), 'created_at' => $now]);
                DB::table(Space::table('os_agent_runs'))->delete();
            });
            Cache::forget(Space::key('os-lease:automations'));
        });
    }

    /** Haal de demo helemaal weg: de gegevens, de accounts en hun sessies. */
    public function remove(): void
    {
        Space::run(true, function () {
            OsRow::query()->delete();
            foreach (['os_changes', 'os_meta', 'os_agent_runs'] as $table) {
                DB::table(Space::table($table))->delete();
            }
            Cache::forget(Space::key('os-lease:automations'));
        });

        $ids = User::query()->where('demo', true)->pluck('id')->all();
        if ($ids && config('session.driver') === 'database') {
            DB::table(config('session.table', 'sessions'))->whereIn('user_id', $ids)->delete();
        }
        User::query()->where('demo', true)->delete();
    }

    /**
     * De beginstand als regels (pad => JSON), met alle datums verschoven naar $today.
     *
     * @return array<string, string>
     */
    public static function rows(DateTimeImmutable $today): array
    {
        $utc = new DateTimeZone('UTC');
        $json = self::shift(file_get_contents(database_path('os/demo.json')), new DateTimeImmutable(self::ANKER, $utc), $today);
        $rows = [];
        foreach (get_object_vars(json_decode($json, false, flags: JSON_THROW_ON_ERROR)) as $path => $value) {
            if (! str_starts_with($path, '~') && Layout::isValidPath($path)) {
                $rows[$path] = $value;
            }
        }

        // De zes maanden van de marketingcijfers eindigen in de lopende maand.
        if (isset($rows['mkt']->maanden) && is_array($rows['mkt']->maanden)) {
            $n = count($rows['mkt']->maanden);
            $month = (int) $today->format('n');
            $rows['mkt']->maanden = array_map(fn (int $i) => self::MND[((($month - 1 - $n + $i) % 12) + 12) % 12], range(1, $n));
        }

        return array_map(fn ($value) => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), $rows);
    }

    /**
     * Bewaar de demo zoals hij nu is als nieuwe beginstand (database/os/demo.json),
     * met de datums teruggeschoven naar de ankerdag. Voor wie de demodata bijwerkt:
     * richt de demo in door de app te gebruiken en bewaar hem daarna. Wat per
     * gebruiker is (gelezen berichten, Academy) gaat niet mee.
     *
     * @return int het aantal regels
     */
    public function snapshot(?DateTimeImmutable $today = null): int
    {
        $utc = new DateTimeZone('UTC');
        $today ??= new DateTimeImmutable(now()->toDateString(), $utc);
        $rows = Space::run(true, fn () => OsRow::query()->whereNotNull('value')->where('collection', '!=', '~user')->orderBy('collection')->orderBy('id')->pluck('value', 'path')->all());

        $lines = [];
        foreach ($rows as $path => $value) {
            $lines[] = json_encode((string) $path, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES).': '.$value;
        }
        $json = self::shift("{\n".implode(",\n", $lines)."\n}\n", $today, new DateTimeImmutable(self::ANKER, $utc));
        json_decode($json, false, flags: JSON_THROW_ON_ERROR);
        file_put_contents(database_path('os/demo.json'), $json);

        return count($rows);
    }

    /**
     * Schuif elke datum in de tekst mee van $from naar $to, in werkdagen: de
     * ankerdag wordt vandaag (in het weekend: de vrijdag ervoor), een maandag blijft een
     * werkdag en twee weken later blijft twee weken later. Ook datums in
     * lopende tekst ("8 oktober 2026", "20 nov", "week 45") gaan mee, en de
     * nummers (PD-2026-0041) krijgen het lopende jaar.
     */
    public static function shift(string $text, DateTimeImmutable $from, DateTimeImmutable $to): string
    {
        $utc = new DateTimeZone('UTC');
        $anchor = new DateTimeImmutable($from->format('Y-m-d'), $utc);
        $today = new DateTimeImmutable($to->format('Y-m-d'), $utc);
        $delta = self::index($today) - self::index($anchor);
        if ($delta === 0) {
            return $text;
        }
        $year = (int) $anchor->format('Y');
        $move = function (int $y, int $m, int $d) use ($delta, $utc): ?DateTimeImmutable {
            if (! checkdate($m, $d, $y)) {
                return null;
            }

            return self::day(self::index(new DateTimeImmutable(sprintf('%04d-%02d-%02d', $y, $m, $d), $utc)) + $delta);
        };

        // 2026-10-30
        $text = preg_replace_callback('/(?<![\d-])(20\d\d)-(\d\d)-(\d\d)(?!\d)/', fn ($m) => $move((int) $m[1], (int) $m[2], (int) $m[3])?->format('Y-m-d') ?? $m[0], $text);
        // 30-10-2026
        $text = preg_replace_callback('/(?<![\d-])(\d\d)-(\d\d)-(20\d\d)(?!\d)/', fn ($m) => $move((int) $m[3], (int) $m[2], (int) $m[1])?->format('d-m-Y') ?? $m[0], $text);
        // 8 oktober 2026, 8 oktober
        $text = preg_replace_callback('/\b(\d{1,2}) ('.implode('|', self::MAANDEN).')( 20\d\d)?\b/u', function ($m) use ($move, $year) {
            $date = $move(isset($m[3]) ? (int) $m[3] : $year, array_search($m[2], self::MAANDEN, true) + 1, (int) $m[1]);

            return $date ? $date->format('j').' '.self::MAANDEN[(int) $date->format('n') - 1].(isset($m[3]) ? ' '.$date->format('Y') : '') : $m[0];
        }, $text);
        // 20 nov
        $text = preg_replace_callback('/\b(\d{1,2}) ('.implode('|', array_diff(self::MND, ['mei'])).')\b/u', function ($m) use ($move, $year) {
            $date = $move($year, array_search($m[2], self::MND, true) + 1, (int) $m[1]);

            return $date ? $date->format('j').' '.self::MND[(int) $date->format('n') - 1] : $m[0];
        }, $text);
        // week 45
        $weeks = (int) round($delta / 5);
        $text = preg_replace_callback('/\b([Ww]eek|wk) (\d{1,2})\b/u', fn ($m) => $m[1].' '.(((((int) $m[2] - 1 + $weeks) % 52) + 52) % 52 + 1), $text);

        // Nummers krijgen het jaar van vandaag, zoals nieuwe nummers in de app.
        $now = $today->format('Y');
        if ($now !== (string) $year) {
            $text = preg_replace('/\b([A-Z]{1,4})-'.$year.'-(\d{3,5})\b/', '$1-'.$now.'-$2', $text);
        }

        return $text;
    }

    /** Het werkdagnummer van een datum (een weekenddag telt als de vrijdag ervoor). */
    private static function index(DateTimeImmutable $date): int
    {
        $days = intdiv($date->getTimestamp(), 86400) + 3; // 1 januari 1970 was een donderdag; zo is maandag 0
        $week = intdiv($days, 7);

        return $week * 5 + min($days % 7, 4);
    }

    private static function day(int $index): DateTimeImmutable
    {
        $days = intdiv($index, 5) * 7 + $index % 5 - 3;

        return (new DateTimeImmutable('@'.($days * 86400)))->setTimezone(new DateTimeZone('UTC'));
    }

    /**
     * Wat het scherm van een demo-account over de demo moet weten: de rollen
     * om tussen te wisselen (in de volgorde van ACCOUNTS).
     *
     * @return list<array{rol: string, naam: string}>
     */
    public static function roles(): array
    {
        $have = User::query()->where('demo', true)->where('active', true)->pluck('role')->map(fn ($r) => $r instanceof UserRole ? $r->value : (string) $r)->all();
        $out = [];
        foreach (self::ACCOUNTS as [$role, , $name]) {
            if (in_array($role->value, $have, true)) {
                $out[] = ['rol' => $role->label(), 'naam' => $name];
            }
        }

        return $out;
    }

    /** Het demo-account van een rol (label), of null. */
    public static function account(string $label): ?User
    {
        $role = UserRole::fromLabel($label);
        if ($role->label() !== $label) {
            return null;
        }

        return User::query()->where('demo', true)->where('active', true)->where('role', $role->value)->first();
    }
}
