<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\OsRow;
use App\Models\User;
use App\Os\Demo;
use App\Os\Space;
use DateTimeImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * De demo-omgeving: een gevuld systeem met een account per rol, in eigen
 * tabellen. Niets uit de demo komt in het echte systeem en andersom.
 */
class OsDemoTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['name' => 'Imad', 'email' => 'imad@renovion.nl', 'role' => UserRole::Admin]);
    }

    private function demo(string $rol = 'Superadmin'): User
    {
        app(Demo::class)->ensure();

        return Demo::account($rol);
    }

    /** @return Collection<string, ?string> pad => json */
    private function state(User $user)
    {
        return collect($this->actingAs($user)->getJson('/os/staat')->assertOk()->json('rows'))->mapWithKeys(fn ($r) => [$r[0] => $r[1]]);
    }

    private function sync(User $user, array $changes)
    {
        return $this->actingAs($user)->postJson('/os/opslaan', ['since' => 0, 'changes' => $changes]);
    }

    public function test_de_demo_is_gevuld_en_staat_los_van_het_echte_systeem(): void
    {
        $admin = $this->admin();
        $this->sync($admin, [['tasks/echt', json_encode(['id' => 'echt', 'titel' => 'Echte taak'])]])->assertOk();
        $live = OsRow::query()->count();

        $demo = $this->demo();
        $this->assertTrue($demo->demo);
        $rows = $this->state($demo);
        $this->assertTrue($rows->has('emps/raphael'));
        $this->assertGreaterThan(15, $rows->keys()->filter(fn ($p) => str_starts_with($p, 'projects/PD-'))->count(), 'de demo heeft projecten');
        $this->assertFalse($rows->has('tasks/echt'), 'niets van het echte systeem in de demo');

        // wat de demo opslaat, komt in de demotabellen
        $this->sync($demo, [['tasks/demo1', json_encode(['id' => 'demo1', 'titel' => 'Demotaak'])]])->assertOk();
        $this->assertSame(1, DB::table('os_demo_rows')->where('path', 'tasks/demo1')->count());
        $this->assertSame(0, DB::table('os_rows')->where('path', 'tasks/demo1')->count());
        $this->assertSame($live, DB::table('os_rows')->count(), 'het echte systeem is niet veranderd');

        // en het echte systeem ziet er niets van
        $echt = $this->state($admin);
        $this->assertTrue($echt->has('tasks/echt'));
        $this->assertFalse($echt->has('tasks/demo1'));
        $this->assertFalse($echt->has('emps/raphael'));
        $this->assertFalse(Space::isDemo(), 'na een verzoek staat de omgeving weer op het echte systeem');
    }

    public function test_demo_accounts_komen_niet_als_medewerker_in_het_echte_systeem(): void
    {
        $this->demo();
        $admin = $this->admin();

        $paths = $this->state($admin)->keys();
        $this->assertTrue($paths->contains('emps/imad'));
        $this->assertSame(1, $paths->filter(fn ($p) => str_starts_with($p, 'emps/') && $p !== 'emps/#order')->count(), 'alleen het echte account');
        $this->assertSame('imad', $admin->fresh()->person_id);
        $this->assertSame('raphael', Demo::account('Superadmin')->person_id, 'het demo-account houdt zijn eigen persoon');
    }

    public function test_van_rol_wisselen_is_inloggen_als_die_rol(): void
    {
        $demo = $this->demo();

        $this->actingAs($demo)->get('/')->assertOk()->assertSee('"rollen":[{"rol":"Superadmin"', false)->assertSee('"eigen":false', false);
        $this->actingAs($demo)->postJson('/demo/rol', ['rol' => 'Klant'])->assertOk()->assertJsonStructure(['url']);
        $klant = Demo::account('Klant');
        $this->assertAuthenticatedAs($klant);

        // de klant krijgt van de server echt alleen zijn eigen project
        $rows = $this->state($klant);
        $this->assertSame(1, $rows->keys()->filter(fn ($p) => str_starts_with($p, 'projects/PD-'))->count());
        $this->assertFalse($rows->keys()->contains(fn ($p) => str_starts_with($p, 'tasks/') && $p !== 'tasks/#order'));

        $this->actingAs($demo)->postJson('/demo/rol', ['rol' => 'Bestaat niet'])->assertNotFound();
        foreach (['Directie', 'Sales', 'Calculator', 'Projectleider', 'Werkvoorbereider', 'Inkoper', 'Administratie', 'Uitvoerder', 'Onderaannemer'] as $rol) {
            $this->assertNotNull(Demo::account($rol), $rol);
        }
    }

    public function test_alleen_directie_opent_de_demo_en_komt_weer_terug(): void
    {
        $admin = $this->admin();
        $sales = User::factory()->create(['role' => UserRole::Sales]);

        $this->actingAs($sales)->post('/demo/openen')->assertForbidden();
        $this->actingAs($admin)->postJson('/demo/rol', ['rol' => 'Klant'])->assertForbidden();
        $this->actingAs($admin)->postJson('/demo/opnieuw')->assertForbidden();
        $this->actingAs($admin)->get('/')->assertSee('"demo":{"open":', false);
        $this->actingAs($sales)->get('/')->assertSee('"demo":null', false);

        $this->actingAs($admin)->post('/demo/openen')->assertRedirect('/');
        $entry = Demo::account('Superadmin');
        $this->assertAuthenticatedAs($entry);
        $this->assertSame(Demo::login(), $entry->email);

        // in dezelfde sessie: wisselen en dan terug naar het eigen account
        $this->withSession(['demo.terug' => $admin->id])->actingAs($entry)->get('/')->assertSee('"eigen":true', false);
        $this->withSession(['demo.terug' => $admin->id])->actingAs($entry)->postJson('/demo/wachtwoord')->assertOk()->assertJson(['mail' => Demo::login()]);
        $this->withSession(['demo.terug' => $admin->id])->actingAs(Demo::account('Klant'))->post('/demo/verlaten')->assertRedirect('/');
        $this->assertAuthenticatedAs($admin);

        // wie met het demo-account zelf inlogde, logt uit en kan geen inlog voor anderen maken
        $this->actingAs($entry)->postJson('/demo/wachtwoord')->assertForbidden();
        $this->actingAs($entry)->post('/demo/verlaten')->assertRedirect('/inloggen');
        $this->assertGuest();
    }

    public function test_de_demo_maakt_geen_accounts_en_verstuurt_geen_mail(): void
    {
        Mail::fake();
        $demo = $this->demo();
        $accounts = User::query()->count();

        $this->sync($demo, [
            ['emps/nieuw', json_encode(['id' => 'nieuw', 'naam' => 'Nieuwe Collega', 'sysrol' => 'Sales', 'mail' => 'nieuw@voorbeeld.nl', 'status' => 'actief'])],
            ['emps/joris', null],
        ])->assertOk()->assertJson(['accounts' => []]);
        $this->assertSame($accounts, User::query()->count());
        $this->assertNotNull(Demo::account('Sales'), 'het demo-account van een verwijderde persoon blijft');
        $this->actingAs($demo)->postJson('/os/accounts/joris/wachtwoord')->assertStatus(422);
        $this->actingAs($demo)->post('/wachtwoord-kiezen', ['password' => 'NieuwWachtwoord123', 'password_confirmation' => 'NieuwWachtwoord123'])->assertForbidden();
        Mail::assertNothingSent();

        // op het echte systeem pakt een persoon met het adres of de naam van een demo-account dat account niet over
        $admin = $this->admin();
        $this->sync($admin, [
            ['emps/x', json_encode(['id' => 'x', 'naam' => 'Iemand', 'sysrol' => 'Directie', 'mail' => Demo::login(), 'status' => 'actief'])],
            ['emps/raphael', json_encode(['id' => 'raphael', 'naam' => 'Echte Raphael', 'sysrol' => 'Directie', 'mail' => 'raphael@renovion.nl', 'status' => 'actief'])],
        ])->assertOk();
        $entry = Demo::account('Superadmin');
        $this->assertSame('raphael', $entry->person_id);
        $this->assertSame('Raphael', $entry->name);
        $this->assertTrue($entry->demo);
        $echt = User::query()->where('email', 'raphael@renovion.nl')->firstOrFail();
        $this->assertFalse($echt->demo);
        $this->assertSame('raphael', $echt->person_id);
    }

    public function test_een_tabblad_van_een_ander_account_wordt_geweigerd(): void
    {
        $admin = $this->admin();
        $demo = $this->demo();

        // het tabblad is geopend als de admin, de sessie is intussen van het demo-account
        $this->actingAs($demo)->postJson('/os/opslaan', ['since' => 0, 'changes' => [['tasks/lek', json_encode(['id' => 'lek'])]]], ['X-Os-Sessie' => (string) $admin->id])->assertStatus(412);
        $this->actingAs($demo)->getJson('/os/wijzigingen?since=0', ['X-Os-Sessie' => (string) $admin->id])->assertStatus(412);
        $this->assertSame(0, DB::table('os_demo_rows')->where('path', 'tasks/lek')->count());
        $this->assertSame(0, DB::table('os_rows')->where('path', 'tasks/lek')->count());

        $this->actingAs($demo)->getJson('/os/wijzigingen?since=0', ['X-Os-Sessie' => (string) $demo->id])->assertOk();
        $this->actingAs($admin)->get('/')->assertSee('"sessie":'.$admin->id, false);
    }

    public function test_meekijken_met_een_klant_blijft_binnen_de_eigen_omgeving(): void
    {
        $admin = $this->admin();
        $demo = $this->demo();
        $mk = ['X-Meekijken' => 'u-klant'];

        // in de demo kijkt een demo-medewerker mee met de demo-klant
        $rows = collect($this->actingAs($demo)->getJson('/os/staat', $mk)->assertOk()->json('rows'));
        $this->assertSame(1, $rows->filter(fn ($r) => str_starts_with($r[0], 'projects/PD-'))->count());

        // vanuit het echte systeem is de demo-klant er niet
        $this->actingAs($admin)->getJson('/os/staat', $mk)->assertForbidden();
    }

    public function test_opnieuw_vullen_zet_de_demo_terug_en_laat_het_echte_systeem_met_rust(): void
    {
        $admin = $this->admin();
        $this->sync($admin, [['tasks/echt', json_encode(['id' => 'echt'])]])->assertOk();
        $demo = $this->demo();
        $this->sync($demo, [['tasks/demo1', json_encode(['id' => 'demo1'])], ['emps/raphael', json_encode(['id' => 'raphael', 'naam' => 'Aangepast', 'sysrol' => 'Superadmin', 'status' => 'actief'])]])->assertOk();
        $rev = (int) DB::table('os_demo_meta')->value('rev');

        $this->actingAs($demo)->postJson('/demo/opnieuw')->assertOk();

        $rows = $this->state($demo);
        $this->assertFalse($rows->has('tasks/demo1'));
        $this->assertSame('Raphael', json_decode($rows['emps/raphael'], true)['naam']);
        // een scherm dat open stond, krijgt de verwijdering door
        $pulled = collect($this->actingAs($demo)->getJson('/os/wijzigingen?since='.$rev)->assertOk()->json('rows'))->mapWithKeys(fn ($r) => [$r[0] => $r[1]]);
        $this->assertTrue($pulled->has('tasks/demo1'));
        $this->assertNull($pulled['tasks/demo1']);
        $this->assertTrue($this->state($admin)->has('tasks/echt'));

        // helemaal weghalen
        app(Demo::class)->remove();
        $this->assertSame(0, User::query()->where('demo', true)->count());
        $this->assertSame(0, DB::table('os_demo_rows')->count());
        $this->assertTrue($this->state($admin)->has('tasks/echt'));
    }

    public function test_datums_schuiven_in_werkdagen_mee_naar_vandaag(): void
    {
        $anker = new DateTimeImmutable(Demo::ANKER); // vrijdag 30 oktober 2026
        $tekst = '"d":"2026-10-30" ma "2026-11-02" over twee weken "2026-11-13" datum 30-10-2026, op 8 oktober 2026 en 3 nov, week 44, PD-2026-0041';

        // een dinsdag vijf weken en twee werkdagen later
        $dinsdag = Demo::shift($tekst, $anker, new DateTimeImmutable('2026-12-08'));
        $this->assertSame('"d":"2026-12-08" ma "2026-12-09" over twee weken "2026-12-22" datum 08-12-2026, op 16 november 2026 en 10 dec, week 49, PD-2026-0041', $dinsdag);

        // in het weekend telt de vrijdag ervoor; terugschuiven geeft weer de beginstand
        $zondag = Demo::shift($tekst, $anker, new DateTimeImmutable('2026-12-13'));
        $this->assertStringContainsString('"d":"2026-12-11" ma "2026-12-14"', $zondag);
        $this->assertSame($tekst, Demo::shift($dinsdag, new DateTimeImmutable('2026-12-08'), $anker));

        // een jaar later krijgen ook de nummers het nieuwe jaar
        $this->assertStringContainsString('PD-2027-0041', Demo::shift($tekst, $anker, new DateTimeImmutable('2027-03-01')));

        // de beginstand zelf is geldig en compleet
        $rows = Demo::rows(new DateTimeImmutable('2027-03-01'));
        $this->assertArrayHasKey('projects/PD-2027-0041', $rows);
        $this->assertArrayHasKey('emps/imad', $rows);
        foreach ($rows as $path => $json) {
            $this->assertNotNull(json_decode($json), $path);
        }
    }
}
