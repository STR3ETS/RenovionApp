<?php

namespace App\Os;

use App\Enums\UserRole;
use App\Models\OsRow;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Medewerkers en extra gebruikers in de staat (emps, extraUsers) zijn de
 * mensen van Renovion Groep; een inlogaccount (users) hoort bij elk van hen met
 * een e-mailadres. Deze klasse houdt die twee gelijk en bewaakt dat alleen
 * superadmin en directie rollen, status en e-mailadressen wijzigen.
 */
final class People
{
    /** Velden die bepalen wie waar bij kan. */
    private const SENSITIVE = ['sysrol', 'status', 'mail', 'scope'];

    public static function isPersonPath(string $path): bool
    {
        return str_starts_with($path, 'emps/') || str_starts_with($path, 'extraUsers/');
    }

    /** Een partnerbedrijf (subs) logt in op het partnerportaal met het e-mailadres van het bedrijf. */
    public static function isPartnerPath(string $path): bool
    {
        return str_starts_with($path, 'subs/') && ! str_ends_with($path, '/#order');
    }

    /**
     * Wie geen directie is, kan van een bestaande persoon de toegang niet
     * veranderen (rol, status, e-mail, projectrechten) en kan niemand
     * superadmin of directie maken. Die velden houden dan hun oude waarde.
     */
    public function guard(User $user, string $path, ?string $old, ?string $new): ?string
    {
        if (! self::isPersonPath($path) || str_ends_with($path, '/#order')) {
            return $new;
        }

        if ($user->role->isManagement()) {
            // Ook de directie haalt zichzelf niet weg: anders zit je zonder account.
            return $new === null && $old !== null && Layout::keyOf($path) === $user->person_id ? $old : $new;
        }

        $oldPerson = $old !== null ? json_decode($old, true) : null;

        if ($new === null) {
            // Alleen de directie haalt mensen weg.
            return $old;
        }

        $person = json_decode($new, true);
        if (! is_array($person)) {
            return $old;
        }

        if (is_array($oldPerson)) {
            foreach (self::SENSITIVE as $field) {
                if (array_key_exists($field, $oldPerson)) {
                    $person[$field] = $oldPerson[$field];
                } else {
                    unset($person[$field]);
                }
            }
        } elseif (in_array($person['sysrol'] ?? null, ['Superadmin', 'Directie'], true)) {
            $person['sysrol'] = 'Uitvoerder';
        }

        return json_encode($person, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Na het opslaan: accounts bijwerken voor de mensen die veranderden.
     * Een nieuw account krijgt een uitnodiging per mail met een inloglink
     * (Invites). Het tijdelijke wachtwoord en de link komen één keer terug,
     * zodat de directie ze ook zelf kan doorgeven.
     *
     * @param  array<string, array{0: ?string, 1: ?string}>  $accepted
     * @return list<array{naam: string, mail: string, wachtwoord: string, link: string, gemaild: bool}>
     */
    public function reconcile(User $actor, array $accepted): array
    {
        // De demo-omgeving heeft vaste demo-accounts (App\Os\Demo): wat daar met mensen gebeurt, maakt of wijzigt geen account en verstuurt geen mail.
        if (Space::isDemo()) {
            return [];
        }

        $created = [];
        $this->syncRoles($accepted);

        foreach ($accepted as $path => [, $value]) {
            $partner = self::isPartnerPath($path);
            if ((! self::isPersonPath($path) && ! $partner) || str_ends_with($path, '/#order')) {
                continue;
            }

            $personId = Layout::keyOf($path);
            $person = $value !== null ? json_decode($value, true) : null;
            if ($partner && is_array($person)) {
                // Een partner heeft geen rol of status in de staat: altijd onderaannemer, actief zolang het bedrijf bestaat.
                // Het account heet naar de contactpersoon: zo begint de uitnodiging met zijn naam, niet met de bedrijfsnaam.
                $person = ['naam' => trim((string) ($person['contact'] ?? '')) ?: ($person['naam'] ?? ''), 'mail' => $person['mail'] ?? '', 'sysrol' => 'Onderaannemer', 'status' => 'actief'];
                if (! empty($value) && ($sub = json_decode($value, true)) && ! empty($sub['empId'])) {
                    continue; // gekoppeld aan een medewerker van het type partner: die heeft het account
                }
            }

            if (! is_array($person)) {
                // Persoon verwijderd (Teambeheer, alleen de directie): het account gaat helemaal weg, het werk blijft staan.
                // Een partnerbedrijf dat verdwijnt, houdt een gesloten account.
                $ids = User::query()->where('demo', false)->where('person_id', $personId)->pluck('id')->all();
                $this->endSessions($ids);
                if ($partner) {
                    User::query()->whereIn('id', $ids)->update(['active' => false]);
                } elseif ($ids) {
                    User::query()->whereIn('id', $ids)->delete();
                    foreach ($ids as $id) {
                        // eigen regels van die gebruiker (gelezen chatberichten, Academy)
                        OsRow::query()->where('path', 'like', '~'.$id.'/%')->delete();
                    }
                }

                continue;
            }

            $mail = Str::lower(trim((string) ($person['mail'] ?? '')));
            // demo-accounts horen bij de demo-omgeving en doen hier niet mee
            $account = User::query()->where('demo', false)->where('person_id', $personId)->first()
                ?? ($mail !== '' ? User::query()->where('demo', false)->whereRaw('lower(email) = ?', [$mail])->first() : null);

            $active = ($person['status'] ?? 'actief') !== 'gedeactiveerd';
            $role = Roles::base($person['sysrol'] ?? null); // een eigen rol krijgt de rechten van zijn vaste rol

            if (! $account) {
                if ($mail === '' || ! filter_var($mail, FILTER_VALIDATE_EMAIL) || ! $active
                    || User::query()->whereRaw('lower(email) = ?', [$mail])->exists()) { // het adres van een demo-account
                    continue;
                }

                $password = self::newPassword();
                $account = User::query()->create([
                    'name' => (string) ($person['naam'] ?? $mail),
                    'email' => $mail,
                    'password' => $password,
                    'must_change_password' => true,
                    'role' => $role,
                    'active' => true,
                    'person_id' => $personId,
                ]);
                // "stil": de klant krijgt toegang via de knop in een mail uit de outbox (de offerte), niet via een losse uitnodiging.
                if (empty($person['stil'])) {
                    $created[] = Invites::describe($account, $password, $actor);
                }

                continue;
            }

            $changes = [
                'name' => (string) ($person['naam'] ?? $account->name),
                'role' => $role,
                'active' => $active,
                'person_id' => $personId,
            ];
            if ($mail !== '' && filter_var($mail, FILTER_VALIDATE_EMAIL) && $mail !== Str::lower($account->email)
                && ! User::query()->whereRaw('lower(email) = ?', [$mail])->exists()) {
                $changes['email'] = $mail;
            }
            $wasActive = $account->active;
            $account->update($changes);

            if ($wasActive && ! $active) {
                $this->endSessions([$account->id]);
            }
        }

        return $created;
    }

    /**
     * Een eigen rol die op een andere vaste rol gaat voortbouwen, wijzigt de
     * accounts van iedereen die hem al heeft.
     *
     * @param  array<string, array{0: ?string, 1: ?string}>  $accepted
     */
    private function syncRoles(array $accepted): void
    {
        $names = [];
        foreach ($accepted as $path => [$old, $value]) {
            if (Roles::isRolePath($path)) {
                foreach ([$old, $value] as $json) {
                    $names[] = $json !== null ? (json_decode($json, true)['naam'] ?? null) : null;
                }
            }
        }
        $names = array_filter($names);
        if (! $names) {
            return;
        }

        foreach (OsRow::query()->whereIn('collection', ['emps', 'extraUsers'])->whereNotNull('value')->get(['path', 'value']) as $row) {
            $person = json_decode((string) $row->value, true);
            if (is_array($person) && in_array($person['sysrol'] ?? null, $names, true)) {
                User::query()->where('demo', false)->where('person_id', Layout::keyOf($row->path))->update(['role' => Roles::base($person['sysrol'])->value]);
            }
        }
    }

    /**
     * Zet een nieuw tijdelijk wachtwoord: de gebruiker kiest bij de volgende
     * keer inloggen zelf een eigen wachtwoord, open sessies gaan dicht.
     */
    public static function temporaryPassword(User $account): string
    {
        $password = self::newPassword();
        $account->forceFill(['password' => $password, 'must_change_password' => true, 'active' => true])->save();
        (new self)->endSessions([$account->id]);

        return $password;
    }

    public static function newPassword(): string
    {
        // Leesbaar door te geven: geen tekens die op elkaar lijken.
        $alphabet = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $out = '';
        for ($i = 0; $i < 12; $i++) {
            $out .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        return $out;
    }

    /** @param  list<int>  $userIds */
    private function endSessions(array $userIds): void
    {
        if ($userIds && config('session.driver') === 'database') {
            DB::table(config('session.table', 'sessions'))->whereIn('user_id', $userIds)->delete();
        }
    }
}
