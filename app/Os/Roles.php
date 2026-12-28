<?php

namespace App\Os;

use App\Enums\UserRole;
use App\Models\OsRow;
use App\Models\User;

/**
 * Eigen rollen, door de directie gemaakt in Teambeheer (S.rollen in de staat:
 * {id, naam, basis, erbij, niet}). Een eigen rol bouwt altijd voort op een
 * vaste interne rol (basis): die staat op het account (users.role) en bepaalt
 * wat de server toestaat. Welke schermen erbij komen of wegvallen, regelt de
 * app (rolPerm in app.js), net als bij de vaste rollen.
 */
final class Roles
{
    public static function isRolePath(string $path): bool
    {
        return str_starts_with($path, 'rollen/') && ! str_ends_with($path, '/#order');
    }

    /** De vaste rol achter een rolnaam uit de staat (sysrol); onbekend wordt de kleinste interne rol. */
    public static function base(?string $label): UserRole
    {
        $fixed = self::fixed($label);
        if ($fixed || $label === null || $label === '') {
            return $fixed ?? UserRole::Uitvoerder;
        }

        $custom = self::custom($label);
        $base = $custom ? self::fixed($custom['basis'] ?? null) : null;

        // Een eigen rol is nooit directie, klant of onderaannemer, wat er ook in de regel staat.
        return $base && ! $base->isManagement() && ! $base->isExternal() ? $base : UserRole::Uitvoerder;
    }

    /** Hoort deze rolnaam bij de vaste rol $role, zelf of als eigen rol op die basis? */
    public static function is(?string $label, string $role): bool
    {
        return $label === $role || ($label !== null && $label !== '' && self::base($label)->label() === $role);
    }

    /** De rolnaam zoals het systeem hem toont: de eigen rol als iemand die heeft, anders de rol van het account. */
    public static function label(User $user): string
    {
        if ($user->person_id && ! $user->isExternal()) {
            $json = OsRow::query()->whereIn('path', ['emps/'.$user->person_id, 'extraUsers/'.$user->person_id])->whereNotNull('value')->value('value');
            $label = $json ? (json_decode($json, true)['sysrol'] ?? null) : null;
            if (is_string($label) && ! self::fixed($label) && self::custom($label)) {
                return $label;
            }
        }

        return $user->role->label();
    }

    private static function fixed(?string $label): ?UserRole
    {
        foreach (UserRole::cases() as $role) {
            if ($role->label() === $label) {
                return $role;
            }
        }

        return null;
    }

    /** @return array<string, mixed>|null */
    private static function custom(string $name): ?array
    {
        foreach (OsRow::query()->where('collection', 'rollen')->whereNotNull('value')->where('path', '!=', 'rollen/#order')->pluck('value') as $json) {
            $role = json_decode((string) $json, true);
            if (is_array($role) && ($role['naam'] ?? null) === $name) {
                return $role;
            }
        }

        return null;
    }
}
