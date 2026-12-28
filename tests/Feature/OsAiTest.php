<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\OsRow;
use App\Models\User;
use App\Os\Ai\ActionException;
use App\Os\Ai\Actions;
use App\Os\Ai\Agents;
use App\Os\Ai\Assist;
use App\Os\Ai\ReadTools;
use App\Os\Ai\Signals;
use App\Os\Ai\StateReader;
use App\Os\Portal\ClientScope;
use App\Os\StateStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Nova en de agents zonder echte AI-aanroep: wat er gecontroleerd, uitgevoerd
 * en afgeschermd wordt.
 */
class OsAiTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['name' => 'Imad', 'role' => UserRole::Admin]);
        app(StateStore::class)->ensureInstalled();
        $this->rows([
            'clients/c1' => ['id' => 'c1', 'naam' => 'Familie de Boer', 'tel' => '', 'mail' => 'anna@example.nl'],
            'projects/PD-1' => ['id' => 'PD-1', 'naam' => 'Badkamer de Boer', 'clientId' => 'c1', 'phase' => 2, 'intake' => new \stdClass, 'activity' => [],
                'begroting' => ['rate' => 50, 'staart' => [], 'chapters' => [['code' => '10', 'name' => 'Sloop', 'pars' => [['lines' => [['id' => 'l1', 't' => 'line', 'd' => 'Tegels verwijderen', 'q' => 10, 'u' => 'm2', 'n' => 0, 'm' => 0, 'e' => 0, 'o' => 0, 'v' => 0]]]]]]]],
            'projects/#order' => ['PD-1'],
        ]);
    }

    private function rows(array $rows): void
    {
        app(StateStore::class)->apply($this->admin, array_map(fn ($p, $v) => [$p, json_encode($v)], array_keys($rows), $rows));
    }

    private function row(string $path): mixed
    {
        return json_decode((string) OsRow::query()->where('path', $path)->value('value'), true);
    }

    private function actions(?User $user = null): Actions
    {
        return new Actions(new StateReader($user ?? $this->admin), now()->toDateString());
    }

    public function test_nova_leest_het_adres_van_de_klant_los_van_het_projectadres(): void
    {
        $this->rows([
            'clients/c1' => ['id' => 'c1', 'naam' => 'Familie de Boer', 'tel' => '', 'mail' => 'anna@example.nl', 'adres' => 'Kerkstraat 1', 'postcode' => '6811 AB', 'plaats' => 'Arnhem'],
            'projects/PD-1' => ['id' => 'PD-1', 'naam' => 'Badkamer de Boer', 'clientId' => 'c1', 'phase' => 2, 'adres' => 'Dorpsweg 9', 'plaats' => 'Velp', 'intake' => new \stdClass, 'activity' => []],
        ]);

        $file = (new ReadTools(new StateReader($this->admin), now()->toDateString()))->run('dossier', ['project_id' => 'PD-1']);

        $this->assertStringContainsString('adres klant Kerkstraat 1, 6811 AB Arnhem', $file);
        $this->assertStringContainsString('Projectadres: Dorpsweg 9, Velp', $file);
        $this->assertSame('Ede', StateReader::address(['plaats' => 'Ede']));
    }

    public function test_een_voorstel_met_een_onbekend_project_of_persoon_wordt_teruggestuurd(): void
    {
        $this->expectException(ActionException::class);
        $this->actions()->check([['type' => 'taak', 'titel' => 'Bellen', 'project_id' => 'PD-999']]);
    }

    public function test_een_voorstel_zonder_verplicht_veld_wordt_teruggestuurd(): void
    {
        try {
            $this->actions()->check([['type' => 'afspraak', 'titel' => 'Intake', 'datum' => '2026-11-23']]);
            $this->fail('verwachtte een fout');
        } catch (ActionException $e) {
            $this->assertStringContainsString('tijd', $e->getMessage());
        }
    }

    public function test_bevestigde_acties_komen_echt_in_de_staat(): void
    {
        $result = $this->actions()->execute($this->admin, [
            ['type' => 'taak', 'titel' => 'Tegels uitzoeken', 'project_id' => 'PD-1', 'eigenaar' => 'imad', 'deadline' => '2026-11-27', 'prioriteit' => 'hoog'],
            ['type' => 'afspraak', 'titel' => 'Terugbellen', 'datum' => '2026-11-23', 'tijd' => '09:00', 'project_id' => 'PD-1', 'soort' => 'terug'],
            ['type' => 'begrotingsregel', 'project_id' => 'PD-1', 'regel_id' => 'l1', 'uren_per_eenheid' => 0.5, 'materiaal_per_eenheid' => 4],
            ['type' => 'klantbericht', 'project_id' => 'PD-1', 'tekst' => 'Wij bellen u maandag.'],
        ]);

        $this->assertSame([], $result['rejected']);
        $tasks = collect(OsRow::query()->where('collection', 'tasks')->where('path', 'not like', '%#order')->pluck('value'))->map(fn ($v) => json_decode($v, true));
        $this->assertSame('Tegels uitzoeken', $tasks->first()['titel']);
        $this->assertSame('hoog', $tasks->first()['prio']);
        $this->assertCount(1, $this->row('tasks/#order'));
        $project = $this->row('projects/PD-1');
        $this->assertSame(0.5, $project['begroting']['chapters'][0]['pars'][0]['lines'][0]['n']);
        $this->assertCount(4, $project['activity']);
        $this->assertStringContainsString('"intake":{}', OsRow::query()->where('path', 'projects/PD-1')->value('value'), 'een leeg object blijft een object');
        $this->assertSame('09:00', collect(OsRow::query()->where('collection', 'agenda')->where('path', 'not like', '%#order')->pluck('value'))->map(fn ($v) => json_decode($v, true))->first()['tijd']);
        $this->assertSame('renovion', collect(OsRow::query()->where('collection', 'klantBerichten')->where('path', 'not like', '%#order')->pluck('value'))->map(fn ($v) => json_decode($v, true))->first()['van']);
    }

    public function test_nova_wijzigt_voegt_toe_verwijdert_en_haalt_de_begroting_eruit(): void
    {
        $this->assertStringContainsString('"l1","10 Sloop","Tegels verwijderen"', (new ReadTools(new StateReader($this->admin), now()->toDateString()))->run('dossier', ['project_id' => 'PD-1']));

        $this->actions()->execute($this->admin, [
            ['type' => 'begrotingsregel', 'project_id' => 'PD-1', 'regel_id' => 'l1', 'omschrijving' => 'Wandtegels verwijderen', 'hoeveelheid' => 14, 'uren_per_eenheid' => 0.4],
            ['type' => 'begrotingsregel_toevoegen', 'project_id' => 'PD-1', 'hoofdstuk' => 'Sloop', 'omschrijving' => 'Container', 'hoeveelheid' => 1, 'eenheid' => 'st', 'vast_bedrag' => 350],
            ['type' => 'begrotingsregel_toevoegen', 'project_id' => 'PD-1', 'hoofdstuk' => '42', 'hoofdstuk_naam' => 'Stucwerk', 'omschrijving' => 'Sausklaar stuccen', 'hoeveelheid' => 30, 'eenheid' => 'm²', 'onderaanneming_per_eenheid' => 21.5],
        ]);
        $chapters = $this->row('projects/PD-1')['begroting']['chapters'];
        $this->assertSame(['Wandtegels verwijderen', 14, 0.4], [$chapters[0]['pars'][0]['lines'][0]['d'], $chapters[0]['pars'][0]['lines'][0]['q'], $chapters[0]['pars'][0]['lines'][0]['n']]);
        $this->assertSame('Container', $chapters[0]['pars'][0]['lines'][1]['d']);
        $this->assertSame(['42', 'Stucwerk', 'Sausklaar stuccen'], [$chapters[1]['code'], $chapters[1]['name'], $chapters[1]['pars'][0]['lines'][0]['d']]);

        $this->actions()->execute($this->admin, [['type' => 'begrotingsregel_verwijderen', 'project_id' => 'PD-1', 'regel_id' => 'l1']]);
        $this->assertSame('Container', $this->row('projects/PD-1')['begroting']['chapters'][0]['pars'][0]['lines'][0]['d']);

        // een hoofdstuk dat niet bestaat zonder naam gaat terug naar het model
        try {
            $this->actions()->check([['type' => 'begrotingsregel_toevoegen', 'project_id' => 'PD-1', 'hoofdstuk' => '77', 'omschrijving' => 'X']]);
            $this->fail('verwachtte een fout');
        } catch (ActionException $e) {
            $this->assertStringContainsString('hoofdstuk_naam', $e->getMessage());
        }

        $this->actions()->execute($this->admin, [['type' => 'begroting_opnieuw', 'project_id' => 'PD-1', 'tekst' => 'Klant wil een andere opzet']]);
        $project = $this->row('projects/PD-1');
        $this->assertNull($project['begroting']);
        $this->assertSame('Klant wil een andere opzet', $project['begrotingArchief'][0]['reden']);
        $this->assertSame('Container', $project['begrotingArchief'][0]['begroting']['chapters'][0]['pars'][0]['lines'][0]['d']);
        $this->assertSame(2, $project['phase']);

        // zonder begroting, of met een getekende offerte, kan het niet
        $this->expectException(ActionException::class);
        $this->actions()->check([['type' => 'begrotingsregel_verwijderen', 'project_id' => 'PD-1', 'regel_id' => 'l1']]);
    }

    public function test_nova_zet_een_hele_begroting_neer_uit_een_geplakt_document(): void
    {
        $hoofdstukken = [
            ['code' => '1', 'naam' => 'Sloop', 'regels' => [['omschrijving' => 'Slopen badkamer', 'toelichting' => ['• Tegels verwijderen', 'Afvoer naar container', ' '], 'hoeveelheid' => 1, 'eenheid' => 'post', 'uren_per_eenheid' => 16], ['omschrijving' => '']]],
            ['code' => '2', 'naam' => 'Tegelwerk', 'regels' => [['omschrijving' => 'Wandtegels', 'hoeveelheid' => 24, 'eenheid' => 'm²', 'uren_per_eenheid' => 1.1, 'materiaal_per_eenheid' => 38.5]]],
            ['naam' => 'Leeg', 'regels' => []],
        ];
        $lines = $this->actions()->check([['type' => 'begroting_vervangen', 'project_id' => 'PD-1', 'hoofdstukken' => $hoofdstukken]]);
        $this->assertStringContainsString('2 hoofdstukken en 2 regels', $lines[0]);

        $this->actions()->execute($this->admin, [['type' => 'begroting_vervangen', 'project_id' => 'PD-1', 'hoofdstukken' => $hoofdstukken, 'tekst' => 'Offerte Opulix']]);
        $p = $this->row('projects/PD-1');
        $this->assertSame(['Sloop', 'Tegelwerk'], array_column($p['begroting']['chapters'], 'name'));
        $this->assertSame(38.5, $p['begroting']['chapters'][1]['pars'][0]['lines'][0]['m']);
        $this->assertSame([['line', 'Slopen badkamer'], ['text', 'Tegels verwijderen'], ['text', 'Afvoer naar container']], array_map(fn ($l) => [$l['t'], $l['d']], $p['begroting']['chapters'][0]['pars'][0]['lines']));
        $this->assertSame('Tegels verwijderen', $p['begrotingArchief'][0]['begroting']['chapters'][0]['pars'][0]['lines'][0]['d']);

        // zonder begroting maakt Nova er een, met een lopend nummer
        $this->rows(['projects/PD-2' => ['id' => 'PD-2', 'naam' => 'Stucwerk Jansen', 'clientId' => 'c1', 'phase' => 0, 'activity' => [], 'begroting' => null], 'projects/#order' => ['PD-1', 'PD-2']]);
        $this->actions()->execute($this->admin, [['type' => 'begroting_vervangen', 'project_id' => 'PD-2', 'hoofdstukken' => $hoofdstukken]]);
        $p2 = $this->row('projects/PD-2');
        $this->assertMatchesRegularExpression('/^BEG-\d{4}-\d{4}$/', $p2['begroting']['nr']);
        $this->assertSame(2, $p2['phase']);
        $this->assertSame([8, 7], array_column($p2['begroting']['staart'], 'pct'));
    }

    public function test_nova_neemt_een_lang_geplakt_document_aan(): void
    {
        config(['services.anthropic.key' => null]);
        $lang = str_repeat('Wandtegels 30x60 leveren en plaatsen, 24 m². ', 300);
        $this->actingAs($this->admin)->postJson('/os/nova', ['vraag' => $lang, 'geschiedenis' => [['r' => 'u', 't' => $lang]]])->assertStatus(503);
    }

    public function test_een_getekende_offerte_zet_de_begroting_vast_voor_nova(): void
    {
        $this->rows(['projects/PD-1' => array_merge($this->row('projects/PD-1'), ['offerte' => ['nr' => 'REN-1', 'status' => 'geaccepteerd']])]);
        try {
            $this->actions()->check([['type' => 'begrotingsregel', 'project_id' => 'PD-1', 'regel_id' => 'l1', 'hoeveelheid' => 3]]);
            $this->fail('verwachtte een fout');
        } catch (ActionException $e) {
            $this->assertStringContainsString('meerwerk', $e->getMessage());
        }
    }

    public function test_een_nieuwe_aanvraag_maakt_klant_project_en_taak_met_lopend_nummer(): void
    {
        $this->actions()->execute($this->admin, [['type' => 'aanvraag', 'naam' => 'Familie Visser', 'plaats' => 'Ede', 'soort_werk' => 'Keukenrenovatie', 'mailadres' => 'visser@example.nl']]);

        $pid = 'PD-'.now()->year.'-0001';
        $this->assertSame('Keukenrenovatie', $this->row('projects/'.$pid)['type']);
        $this->assertSame($pid, $this->row('projects/#order')[0]);
        $this->assertSame(1, $this->row('seq')['pd']);
        $this->assertSame(21, $this->row('projects/'.$pid)['btwPct']);

        // een zakelijke opdrachtgever (aannemer): btw verlegd
        $this->actions()->execute($this->admin, [['type' => 'aanvraag', 'naam' => 'Bouwbedrijf Peters', 'soort' => 'Zakelijk', 'soort_werk' => 'Stucwerk']]);
        $this->assertSame(0, $this->row('projects/PD-'.now()->year.'-0002')['btwPct']);
    }

    public function test_een_aanvraag_met_meer_soorten_werk_houdt_ze_allemaal(): void
    {
        $this->actions()->execute($this->admin, [['type' => 'aanvraag', 'naam' => 'Familie Visser', 'soort_werk' => 'Badkamerrenovatie, Stucwerk']]);
        $this->actions()->execute($this->admin, [['type' => 'aanvraag', 'naam' => 'Familie Bos', 'soort_werk' => 'Stucwerk,Schilderwerk, Tegelwerk']]);

        $jaar = now()->year;
        $this->assertSame('Badkamerrenovatie, Stucwerk', $this->row('projects/PD-'.$jaar.'-0001')['type']);
        $this->assertSame('Badkamer en stucwerk Visser', $this->row('projects/PD-'.$jaar.'-0001')['naam']);
        $this->assertSame('Stucwerk, Schilderwerk, Tegelwerk', $this->row('projects/PD-'.$jaar.'-0002')['type']);
        $this->assertSame('Renovatie Bos', $this->row('projects/PD-'.$jaar.'-0002')['naam']);
    }

    public function test_een_lead_komt_in_het_crm_zonder_dossier_en_nova_ziet_hem_als_lead(): void
    {
        $result = $this->actions()->execute($this->admin, [['type' => 'lead', 'naam' => 'Bouwbedrijf Jansen', 'soort' => 'Zakelijk', 'contactpersoon' => 'Henk Jansen', 'plaats' => 'Arnhem', 'soort_werk' => 'Stucwerk', 'budget' => 12500, 'tekst' => 'Gesproken op een netwerkborrel', 'datum' => '2026-11-30', 'tijd' => '10:00']]);

        $this->assertSame([], $result['rejected']);
        $lead = collect(OsRow::query()->where('collection', 'clients')->where('path', 'not like', '%#order')->pluck('value'))->map(fn ($v) => json_decode($v, true))->firstWhere('naam', 'Bouwbedrijf Jansen');
        $this->assertSame('nieuw', $lead['lead']['status']);
        $this->assertSame('Stucwerk', $lead['lead']['interesse']);
        $this->assertSame(12500.0, (float) $lead['lead']['waarde']);
        $this->assertSame('2026-11-30', $this->row('leadNext/'.$lead['id'])['d']);
        $this->assertSame(['PD-1'], $this->row('projects/#order'), 'een lead krijgt geen dossier');
        $this->assertFalse(Actions::isSafe([['type' => 'lead', 'naam' => 'x']]));

        $found = (new ReadTools(new StateReader($this->admin), now()->toDateString()))->run('zoeken', ['zoekterm' => 'Jansen']);
        $this->assertStringContainsString('lead zonder dossier', $found);
        $this->assertStringNotContainsString('lead zonder dossier', (new ReadTools(new StateReader($this->admin), now()->toDateString()))->run('zoeken', ['zoekterm' => 'de Boer']));
    }

    public function test_alleen_veilige_interne_acties_mogen_zonder_bevestiging(): void
    {
        $this->assertTrue(Actions::isSafe([['type' => 'taak'], ['type' => 'notitie']]));
        $this->assertFalse(Actions::isSafe([['type' => 'taak'], ['type' => 'klantbericht']]));
        $this->assertFalse(Actions::isSafe([['type' => 'mail']]));
    }

    public function test_nova_voert_alleen_een_eigen_bewaard_voorstel_uit(): void
    {
        Cache::put('nova-voorstel:p1', ['user' => $this->admin->id, 'acties' => [['type' => 'notitie', 'project_id' => 'PD-1', 'tekst' => 'Klant belt terug']]], 60);
        $other = User::factory()->create(['role' => UserRole::Sales]);

        $this->actingAs($other)->postJson('/os/nova/p1/bevestigen')->assertStatus(422);
        $this->actingAs($this->admin)->postJson('/os/nova/p1/bevestigen')->assertOk()->assertJsonPath('rejected', []);
        $this->actingAs($this->admin)->postJson('/os/nova/p1/bevestigen')->assertStatus(422);
        $this->assertStringContainsString('Klant belt terug', $this->row('projects/PD-1')['activity'][0]['t']);
    }

    public function test_een_agentvoorstel_keurt_alleen_de_juiste_rol_of_directie_goed(): void
    {
        $this->rows([
            'ai.approvals/apr_1' => ['id' => 'apr_1', 'run_id' => 'run_1', 'pid' => 'PD-1', 'action' => 'nova_actions', 'role' => 'Projectleider', 'status' => 'open', 'expires' => '2099-01-01',
                'acties' => [['type' => 'taak', 'titel' => 'Planning bijwerken', 'project_id' => 'PD-1']], 'changes' => ['Taak']],
            'ai.runs/run_1' => ['run_id' => 'run_1', 'agent' => 'milo', 'status' => 'waiting_for_approval', 'steps' => []],
        ]);
        $sales = User::factory()->create(['role' => UserRole::Sales]);

        $this->actingAs($sales)->postJson('/os/agents/goedkeuringen/apr_1', ['besluit' => 'ok'])->assertStatus(422);
        $this->actingAs($this->admin)->postJson('/os/agents/goedkeuringen/apr_1', ['besluit' => 'ok'])->assertOk()->assertJsonPath('status', 'approved');

        $this->assertSame('approved', $this->row('ai.approvals/apr_1')['status']);
        $this->assertSame('completed', $this->row('ai.runs/run_1')['status']);
        $this->actingAs($this->admin)->postJson('/os/agents/goedkeuringen/apr_1', ['besluit' => 'ok'])->assertStatus(422);
    }

    public function test_signalen_voegen_een_dubbele_planning_per_persoon_samen(): void
    {
        $day = now()->addDays(3)->toDateString();
        $this->rows([
            'blocks/b1' => ['id' => 'b1', 'emp' => 'imad', 'pid' => 'PD-1', 'titel' => 'Sloop', 'start' => $day, 'end' => $day],
            'blocks/b2' => ['id' => 'b2', 'emp' => 'imad', 'pid' => 'PD-1', 'titel' => 'Tegelwerk', 'start' => $day, 'end' => $day],
            'blocks/b3' => ['id' => 'b3', 'emp' => 'imad', 'pid' => '', 'titel' => 'Intern', 'start' => $day, 'end' => $day],
            'blocks/#order' => ['b1', 'b2', 'b3'],
        ]);

        $milo = array_values(array_filter((new Signals(new StateReader($this->admin), now()->toDateString()))->all(), fn ($s) => $s['agent'] === 'milo'));

        $this->assertCount(1, $milo);
        $this->assertStringContainsString('b3', $milo[0]['tekst']);
    }

    public function test_het_btw_tarief_van_het_dossier_telt_voor_bedragen_incl_btw(): void
    {
        $this->assertSame(21.0, StateReader::btw(null));
        $this->assertSame(21.0, StateReader::btw(['id' => 'PD-1']));
        $this->assertSame(9.0, StateReader::btw(['btwPct' => 9]));
        $this->assertSame(0.0, StateReader::btw(['btwPct' => 0]), 'btw verlegd');
        $this->assertSame(21.0, StateReader::btw(['btwPct' => 9, 'begroting' => ['btw' => 21]]), 'met een begroting telt het percentage van de begroting');

        $project = $this->row('projects/PD-1');
        $this->rows([
            'projects/PD-1' => ['btwPct' => 9] + $project,
            'invoices/F-1' => ['nr' => 'F-1', 'pid' => 'PD-1', 'termijn' => 0, 'oms' => 'Bij opdracht', 'bedrag' => 1000, 'datum' => '2026-01-01', 'verval' => '2026-01-15', 'status' => 'verzonden'],
            'invoices/#order' => ['F-1'],
        ]);

        $finn = array_values(array_filter((new Signals(new StateReader($this->admin), now()->toDateString()))->all(), fn ($s) => $s['agent'] === 'finn' && str_contains($s['key'], 'F-1')));

        $this->assertCount(1, $finn);
        $this->assertStringContainsString('1.090,00', $finn[0]['tekst']);
    }

    public function test_een_websiteaanvraag_wordt_een_klant_met_dossier(): void
    {
        config(['services.renovion.lead_intake_token' => 'geheim']);
        $body = ['name' => 'Kevin Jansen', 'email' => 'kevin@example.nl', 'phone' => '0650583365', 'city' => 'Utrecht', 'service' => 'Schilderwerk', 'message' => 'Kozijnen schilderen, eerst advies.'];

        $this->postJson('/api/aanvragen', $body)->assertUnauthorized();
        $id = $this->postJson('/api/aanvragen', $body, ['X-Intake-Token' => 'geheim'])->assertCreated()->json('id');
        $this->postJson('/api/aanvragen', $body, ['X-Intake-Token' => 'geheim'])->assertCreated()->assertJsonPath('id', $id);

        $project = $this->row('projects/'.$id);
        $this->assertSame('Schilderwerk Kevin Jansen', $project['naam']);
        $this->assertSame(0, $project['phase']);
        $this->assertSame('Website', $project['bron']);
        $this->assertSame('Kozijnen schilderen, eerst advies.', $project['intake']['wensen']);
        $client = $this->row('clients/'.$project['clientId']);
        $this->assertSame('0650583365', $client['tel']);

        // Zelfde mailadres, andere vraag: dezelfde klant, een tweede dossier
        $second = $this->postJson('/api/aanvragen', [...$body, 'service' => 'Badkamerrenovatie', 'message' => 'Ook de badkamer.'], ['X-Intake-Token' => 'geheim'])->json('id');
        $this->assertNotSame($id, $second);
        $this->assertSame($project['clientId'], $this->row('projects/'.$second)['clientId']);
        $this->assertSame('Badkamer Kevin Jansen', $this->row('projects/'.$second)['naam']);
    }

    public function test_klant_en_partner_kunnen_nova_niet_gebruiken(): void
    {
        $klant = User::factory()->create(['role' => UserRole::Klant]);

        $this->actingAs($klant)->postJson('/os/nova', ['vraag' => 'Wat is de marge?'])->assertForbidden();
        $this->actingAs($klant)->postJson('/os/agents/ronde')->assertForbidden();
    }

    public function test_zonder_sleutel_zegt_nova_dat_eerlijk(): void
    {
        config(['services.anthropic.key' => null]);

        $this->actingAs($this->admin)->postJson('/os/nova', ['vraag' => 'Hoi'])->assertStatus(503)->assertJsonPath('message', fn ($m) => str_contains($m, 'ANTHROPIC_API_KEY'));
        $this->assertSame(UserRole::Admin, Agents::systemUser()->role);
    }
    public function test_nova_bij_intake_offerte_en_bon_alleen_voor_kantoor_en_eerlijk_zonder_sleutel(): void
    {
        config(['services.anthropic.key' => null]);
        $partner = User::factory()->create(['role' => UserRole::Onderaannemer]);
        $blokken = [['id' => 'b1', 'naam' => 'Inleiding', 'tekst' => 'Beste klant']];

        $this->actingAs($partner)->postJson('/os/nova/blok', ['project' => 'PD-1', 'modus' => 'spelling', 'tekst' => 'x'])->assertForbidden();
        $this->actingAs($partner)->postJson('/os/nova/bon', ['project' => 'PD-1', 'type' => 'image/png', 'data' => 'x'])->assertForbidden();
        $this->actingAs($this->admin)->postJson('/os/nova/blok', ['project' => 'PD-1', 'modus' => 'onzin', 'tekst' => 'x'])->assertUnprocessable();
        $this->actingAs($this->admin)->postJson('/os/nova/intake', ['project' => 'PD-1', 'bron' => 'Spraakmemo', 'tekst' => 'Ze willen een inloopdouche.'])->assertStatus(503);
        $this->actingAs($this->admin)->postJson('/os/nova/blok', ['project' => 'PD-1', 'modus' => 'netjes', 'tekst' => 'Beste klant'])->assertStatus(503);
        $this->actingAs($this->admin)->postJson('/os/nova/offerte', ['project' => 'PD-1', 'modus' => 'scan', 'blokken' => $blokken])->assertStatus(503);
        $this->actingAs($this->admin)->postJson('/os/nova/bon', ['project' => 'PD-1', 'type' => 'image/png', 'data' => 'eA=='])->assertStatus(503)->assertJsonPath('message', fn ($m) => str_contains($m, 'ANTHROPIC_API_KEY'));

        // begroting inlezen uit een pdf of tekst
        $this->actingAs($partner)->postJson('/os/nova/begroting', ['project' => 'PD-1', 'tekst' => 'Tegelwerk 24 m²'])->assertForbidden();
        $this->actingAs($this->admin)->postJson('/os/nova/begroting', ['project' => 'PD-1'])->assertUnprocessable();
        $this->actingAs($this->admin)->postJson('/os/nova/begroting', ['project' => 'PD-1', 'tekst' => 'Tegelwerk 24 m²'])->assertStatus(503)->assertJsonPath('message', fn ($m) => str_contains($m, 'ANTHROPIC_API_KEY'));
    }

    public function test_facturatiebon_inscannen_alleen_voor_kantoor_en_eerlijk_zonder_sleutel(): void
    {
        config(['services.anthropic.key' => null]);
        $url = '/os/nova/facturatiebon';
        $foto = ['type' => 'image/jpeg', 'data' => 'eA=='];

        foreach ([UserRole::Onderaannemer, UserRole::Klant] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role]))->postJson($url, ['project' => 'PD-1', 'bestanden' => [$foto]])->assertForbidden();
        }
        $this->actingAs($this->admin)->postJson($url, ['project' => 'PD-1', 'bestanden' => []])->assertUnprocessable();
        $this->actingAs($this->admin)->postJson($url, ['project' => 'PD-1', 'bestanden' => [['type' => 'text/html', 'data' => 'x']]])->assertUnprocessable();
        $this->actingAs($this->admin)->postJson($url, ['project' => 'PD-1', 'bestanden' => array_fill(0, 7, $foto)])->assertUnprocessable();
        $this->actingAs($this->admin)->postJson($url, ['project' => 'PD-1', 'bestanden' => [$foto]])->assertStatus(503)->assertJsonPath('message', fn ($m) => str_contains($m, 'ANTHROPIC_API_KEY'));
    }

    public function test_wat_nova_van_een_facturatiebon_leest_komt_in_vaste_vorm_terug(): void
    {
        $r = Assist::cleanSlip(['soort' => 'bon', 'betreft' => " Stucwerk\n week 17 ", 'totaal_excl' => 3099.8, 'totale_opdracht' => '5000', 'reeds_gefactureerd' => 'geen', 'bonnummer' => ' O26-0127 ', 'op_naam_van' => 'Stucstar', 'twijfel' => '',
            'regels' => [['omschrijving' => 'Stucwerk', 'aantal' => 80, 'eenheid' => 'uur', 'bedrag' => 2880.004], 'onzin', ['omschrijving' => 'Parkeren', 'aantal' => null, 'eenheid' => '', 'bedrag' => 219.8]],
            'kenmerken' => [['label' => 'Werknummer:', 'waarde' => '250670'], ['label' => 'Inkooporder', 'waarde' => ' '], ['label' => '', 'waarde' => 'X1']]]);

        $this->assertSame(['Stucwerk week 17', 'O26-0127', ''], [$r['betreft'], $r['bonnummer'], $r['werkadres']]);
        $this->assertCount(2, $r['regels']);
        $this->assertSame([80.0, 2880.0], [$r['regels'][0]['aantal'], $r['regels'][0]['bedrag']]);
        $this->assertNull($r['regels'][1]['aantal']);
        $this->assertSame([5000.0, null], [$r['totale_opdracht'], $r['reeds_gefactureerd']]);
        $this->assertSame([['label' => 'Werknummer', 'waarde' => '250670'], ['label' => 'Kenmerk', 'waarde' => 'X1']], $r['kenmerken']);
        $this->assertSame('anders', Assist::cleanSlip([])['soort']);
        $this->assertArrayNotHasKey('aan', $r, 'voor wie de bon is, vult een medewerker in');
    }

    /** Een nieuwe klant met een project dat al klaar is, zoals Nova het van een foto van een papieren factuur maakt. */
    private function scanned(array $extra = []): array
    {
        return $extra + ['type' => 'project', 'naam' => 'Bouwservice Test', 'soort' => 'Zakelijk', 'mailadres' => 'info@bouwservice.example', 'btw_nummer' => 'NL123456782B01', 'klant_adres' => 'Kerkstraat 1', 'klant_postcode' => '1811 AA', 'klant_plaats' => 'Alkmaar',
            'adres' => 'Dorpsweg 9', 'plaats' => 'Heiloo', 'soort_werk' => 'Stucwerk', 'stand' => 'klaar', 'bedrag' => 5021, 'btw_tarief' => 0,
            'facturen' => [['nummer' => 'R2026260', 'datum' => '2026-12-18', 'vervaldatum' => '2027-01-01', 'bedrag' => 5021, 'omschrijving' => 'Stucwerk volgens afspraak', 'betaald' => true]]];
    }

    private function client(string $name): ?array
    {
        return collect((new StateReader($this->admin))->list('clients'))->firstWhere('naam', $name);
    }

    public function test_foto_inscannen_maakt_een_nieuwe_klant_met_een_project_dat_klaar_is(): void
    {
        $actions = $this->actions();
        $actions->attachments = [['naam' => 'Scan.jpg', 'url' => '/os/bestanden/9582f7db-0edd-4ee8-b2e4-cc495ef27740']];
        $list = [$this->scanned()];
        $this->assertStringContainsString('klaar, opgeleverd 18-12-2026', $actions->check($list)[0]);
        $this->assertSame([], $actions->execute($this->admin, $list)['rejected']);

        $pid = 'PD-'.now()->year.'-0001';
        $project = $this->row('projects/'.$pid);
        $client = $this->client('Bouwservice Test');
        $this->assertSame(['Kerkstraat 1', '1811 AA', 'Alkmaar', 'NL123456782B01'], [$client['adres'], $client['postcode'], $client['plaats'], $client['btw']]);
        $this->assertSame([$client['id'], 'Dorpsweg 9', 'Heiloo', 8, 100, 0, true], [$project['clientId'], $project['adres'], $project['plaats'], $project['phase'], $project['progress'], $project['btwPct'], $project['achteraf']]);
        $this->assertSame('Ingescand', $project['docs'][0]['cat']);

        // de factuur houdt nummer en vervaldatum van het papier en schuift onze eigen nummering niet op
        $invoice = $this->row('invoices/R2026260');
        $this->assertSame(['betaald', '2027-01-01', 1, 'Scan.jpg'], [$invoice['status'], $invoice['verval'], $invoice['tFix'], $invoice['scan']['naam']]);
        $this->assertSame(0, (int) ($this->row('seq')['fact'] ?? 0));

        // het werk is al geweest: geen taken en geen mail
        $this->assertSame([], (new StateReader($this->admin))->list('tasks'));
        $this->assertSame([], (new StateReader($this->admin))->list('outbox'));
    }

    public function test_dezelfde_foto_nog_een_keer_geeft_geen_dubbele_klant_of_factuur(): void
    {
        $this->actions()->execute($this->admin, [$this->scanned()]);
        $id = $this->client('Bouwservice Test')['id'];

        foreach ([[$this->scanned(), 'Gebruik klant_id '.$id], [$this->scanned(['klant_id' => $id]), 'R2026260 staat al in het systeem'], [['type' => 'klant', 'naam' => 'Andere naam', 'mailadres' => 'INFO@bouwservice.example'], 'zelfde mailadres']] as [$action, $message]) {
            try {
                $this->actions()->check([$action]);
                $this->fail('had geweigerd moeten worden: '.$message);
            } catch (ActionException $e) {
                $this->assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    public function test_nova_vult_een_klant_aan_en_boekt_een_bon_op_het_project(): void
    {
        $actions = $this->actions();
        $actions->attachments = [['naam' => 'Bon.jpg', 'url' => '/os/bestanden/9582f7db-0edd-4ee8-b2e4-cc495ef27740']];
        $list = [
            ['type' => 'klant_bijwerken', 'klant_id' => 'c1', 'telefoon' => '06 12 34 56 78'],
            ['type' => 'kosten', 'project_id' => 'PD-1', 'leverancier' => 'Bouwmarkt Test', 'nummer' => '88120-4', 'datum' => '2026-12-14', 'bedrag' => 150, 'kostensoort' => 'materiaal'],
        ];
        $this->assertCount(2, $actions->check($list));
        $this->assertSame([], $actions->execute($this->admin, $list)['rejected']);

        $this->assertSame(['Familie de Boer', '06 12 34 56 78', 'anna@example.nl'], array_values(array_intersect_key($this->row('clients/c1'), ['naam' => 1, 'tel' => 1, 'mail' => 1])));
        $cost = $this->row('inkoop/88120-4');
        $this->assertSame(['PD-1', 'ontvangen', 'm', 150.0], [$cost['pid'], $cost['status'], $cost['soort'], (float) $cost['bedrag']]);
        $this->assertSame('Bon.jpg', $this->row('projects/PD-1')['docs'][0]['naam']);
    }

    public function test_alleen_wie_facturen_mag_maken_legt_een_ingescande_factuur_vast(): void
    {
        $uitvoerder = User::factory()->create(['role' => UserRole::Uitvoerder]);

        $this->expectException(ActionException::class);
        $this->expectExceptionMessage('mag geen facturen vastleggen');
        $this->actions($uitvoerder)->check([$this->scanned()]);
    }

    public function test_foto_inscannen_is_voor_kantoor_en_zegt_eerlijk_dat_de_sleutel_ontbreekt(): void
    {
        config(['services.anthropic.key' => null]);
        $scan = ['instructie' => 'Maak deze klant aan', 'bestanden' => [['type' => 'image/jpeg', 'data' => 'eA==']]];

        foreach ([UserRole::Klant, UserRole::Onderaannemer] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role]))->postJson('/os/nova/foto', $scan)->assertForbidden();
        }
        $this->actingAs($this->admin)->postJson('/os/nova/foto', ['instructie' => ''] + $scan)->assertUnprocessable();
        $this->actingAs($this->admin)->postJson('/os/nova/foto', ['bestanden' => [['type' => 'text/html', 'data' => 'eA==']]] + $scan)->assertUnprocessable();
        $this->actingAs($this->admin)->postJson('/os/nova/foto', $scan)->assertStatus(503)->assertJsonPath('message', fn ($m) => str_contains($m, 'ANTHROPIC_API_KEY'));
    }

    public function test_een_bevestigde_scan_neemt_alleen_eigen_bestanden_mee_en_geeft_het_dossier_terug(): void
    {
        Cache::put('nova-voorstel:p2', ['user' => $this->admin->id, 'acties' => [$this->scanned()]], 60);

        $this->actingAs($this->admin)->postJson('/os/nova/p2/bevestigen', ['bestanden' => [['naam' => 'x', 'url' => 'https://elders.example/x.jpg']]])->assertUnprocessable();
        $this->actingAs($this->admin)->postJson('/os/nova/p2/bevestigen', ['bestanden' => [['naam' => 'Scan.jpg', 'url' => '/os/bestanden/9582f7db-0edd-4ee8-b2e4-cc495ef27740']]])
            ->assertOk()->assertJsonPath('project', 'PD-'.now()->year.'-0001');
    }

    /** 28 december 2026: Nova stelde een andere klantnaam voor, maar de actie kende dat veld niet en sloeg het stil over. */
    public function test_een_andere_klantnaam_loopt_mee_in_dossier_begroting_en_open_taken(): void
    {
        $this->rows([
            'clients/c2' => ['id' => 'c2', 'naam' => 'HKidder Bouwservice', 'contact' => 'HKidder Bouwservice', 'soort' => 'Zakelijk', 'nr' => 'K-1016'],
            'projects/PD-2' => ['id' => 'PD-2', 'naam' => 'Stucwerk HKidder Bouwservice', 'clientId' => 'c2', 'phase' => 2, 'activity' => [], 'begroting' => ['meta' => ['project' => 'Stucwerk HKidder Bouwservice'], 'chapters' => []]],
            'projects/PD-3' => ['id' => 'PD-3', 'naam' => 'Eigen naam', 'clientId' => 'c2', 'phase' => 2, 'activity' => []],
            'tasks/t1' => ['id' => 't1', 'titel' => 'Offerte maken: Stucwerk HKidder Bouwservice', 'pid' => 'PD-2', 'status' => 'todo'],
            'autoQueue/a2:tel-c2' => ['key' => 'a2:tel-c2', 'rid' => 'a2', 't' => 'Aanvulverzoek telefoonnummer naar HKidder Bouwservice', 'pid' => 'PD-2'],
            'tasks/t2' => ['id' => 't2', 'titel' => 'Gebeld over Stucwerk HKidder Bouwservice', 'pid' => 'PD-2', 'status' => 'afgerond'],
        ]);
        $list = [['type' => 'klant_bijwerken', 'klant_id' => 'c2', 'naam' => 'HRidder Bouwservice']];

        $line = $this->actions()->check($list)[0];
        $this->assertStringContainsString('naam wordt "HRidder Bouwservice"', $line);
        $this->assertStringContainsString('dossier PD-2 heet daarna "Stucwerk HRidder Bouwservice"', $line);
        // de contactpersoon had dezelfde naam en staat in "Aanpassen" al goed
        $fields = array_column($this->actions()->editable($list)[0]['velden'], 'waarde', 'veld');
        $this->assertSame(['HRidder Bouwservice', 'HRidder Bouwservice', 'Zakelijk'], [$fields['naam'], $fields['contactpersoon'], $fields['soort']]);
        $this->assertSame([], $this->actions()->execute($this->admin, $list)['rejected']);

        $client = $this->row('clients/c2');
        $this->assertSame(['HRidder Bouwservice', 'HRidder Bouwservice', 'K-1016'], [$client['naam'], $client['contact'], $client['nr']]);
        $project = $this->row('projects/PD-2');
        $this->assertSame(['Stucwerk HRidder Bouwservice', 'Stucwerk HRidder Bouwservice'], [$project['naam'], $project['begroting']['meta']['project']]);
        $this->assertStringContainsString('Dossiernaam gewijzigd', $project['activity'][0]['t']);
        $this->assertSame('Aanvulverzoek telefoonnummer naar HRidder Bouwservice', $this->row('autoQueue/a2:tel-c2')['t']);
        $this->assertSame('Eigen naam', $this->row('projects/PD-3')['naam']);
        $this->assertSame('Offerte maken: Stucwerk HRidder Bouwservice', $this->row('tasks/t1')['titel']);
        $this->assertSame('Gebeld over Stucwerk HKidder Bouwservice', $this->row('tasks/t2')['titel']);
    }

    public function test_nova_wijzigt_de_gegevens_van_een_dossier(): void
    {
        $list = [['type' => 'project_bijwerken', 'project_id' => 'PD-1', 'projectnaam' => 'Badkamer boven', 'adres' => 'Dorpsweg 9', 'btw_tarief' => 9]];
        $this->assertSame('Dossier "Badkamer de Boer" bijwerken; naam wordt "Badkamer boven"; werkadres wordt "Dorpsweg 9"; btw-tarief wordt 9%', $this->actions()->check($list)[0]);
        $this->assertSame([], $this->actions()->execute($this->admin, $list)['rejected']);

        $project = $this->row('projects/PD-1');
        $this->assertSame(['Badkamer boven', 'Dorpsweg 9', 9, 9], [$project['naam'], $project['adres'], $project['btwPct'], $project['begroting']['btw']]);
        $this->assertSame('Familie de Boer', $this->row('clients/c1')['naam']);

        $this->rows(['projects/PD-1' => ['offerte' => ['status' => 'geaccepteerd']] + $project]);
        $this->expectExceptionMessage('btw-tarief ligt vast');
        $this->actions()->check([['type' => 'project_bijwerken', 'project_id' => 'PD-1', 'btw_tarief' => 21]]);
    }

    public function test_een_veld_dat_nova_niet_kan_wijzigen_wordt_niet_stil_overgeslagen(): void
    {
        $this->rows(['tasks/t1' => ['id' => 't1', 'titel' => 'Bellen', 'status' => 'todo'], 'clients/c2' => ['id' => 'c2', 'naam' => 'Familie Bakker']]);
        foreach ([
            [['type' => 'klant_bijwerken', 'klant_id' => 'c1', 'telefoon' => '06 1', 'plaats' => 'Arnhem'], 'het veld plaats kan niet met klant_bijwerken'],
            [['type' => 'klant_bijwerken', 'klant_id' => 'c1', 'naam' => 'Familie de Boer'], 'er verandert niets'],
            [['type' => 'klant_bijwerken', 'klant_id' => 'c1', 'naam' => 'familie bakker'], 'er is al een andere klant met deze naam: c2'],
            [['type' => 'project_bijwerken', 'project_id' => 'PD-1', 'naam' => 'Badkamer boven'], 'het veld naam kan niet met project_bijwerken'],
            [['type' => 'project_bijwerken', 'project_id' => 'PD-1', 'projectnaam' => 'Badkamer de Boer'], 'er verandert niets'],
            [['type' => 'taak_bijwerken', 'taak_id' => 't1', 'datum' => '2026-12-30'], 'het veld datum kan niet met taak_bijwerken'],
        ] as [$action, $message]) {
            try {
                $this->actions()->check([$action]);
                $this->fail('had geweigerd moeten worden: '.$message);
            } catch (ActionException $e) {
                $this->assertStringContainsString($message, $e->getMessage());
            }
        }

        $this->actions()->execute($this->admin, [['type' => 'taak_bijwerken', 'taak_id' => 't1', 'titel' => 'Terugbellen']]);
        $this->assertSame(['Terugbellen', 'todo'], [$this->row('tasks/t1')['titel'], $this->row('tasks/t1')['status']]);
    }

    public function test_een_typfout_in_een_voorstel_is_zelf_te_verbeteren_voor_het_uitvoeren(): void
    {
        $list = [
            $this->scanned(['naam' => 'HKidder Bouwservice', 'contactpersoon' => 'HKidder Bouwservice']),
            ['type' => 'aanvraag', 'naam' => 'HKidder Bouwservice', 'soort' => 'Zakelijk', 'soort_werk' => 'Schilderwerk'],
            ['type' => 'taak', 'titel' => 'HKidder Bouwservice nabellen'],
        ];
        Cache::put('nova-voorstel:p3', ['user' => $this->admin->id, 'acties' => $list], 60);
        $fields = collect($this->actions()->editable($list))->firstWhere('kop', 'Klant')['velden'];
        $this->assertSame(['naam', 'Naam van de klant', 'HKidder Bouwservice', true], [$fields[0]['veld'], $fields[0]['label'], $fields[0]['waarde'], $fields[0]['verplicht']]);

        $res = $this->actingAs($this->admin)->postJson('/os/nova/p3/aanpassen', ['velden' => [
            ['actie' => 0, 'factuur' => null, 'veld' => 'naam', 'waarde' => 'HRidder Bouwservice'],
            ['actie' => 0, 'factuur' => 0, 'veld' => 'bedrag', 'waarde' => '5.012,50'],
        ]])->assertOk();
        $this->assertStringContainsString('Nieuw project "Stucwerk HRidder Bouwservice"', $res->json('changes.0'));
        $this->assertStringNotContainsString('HKidder', implode(' ', $res->json('changes')));
        $this->assertNull($this->client('HRidder Bouwservice'), 'aanpassen voert nog niets uit');

        $this->actingAs($this->admin)->postJson('/os/nova/p3/bevestigen')->assertOk();
        $clients = collect((new StateReader($this->admin))->list('clients'))->where('naam', 'HRidder Bouwservice');
        $this->assertCount(1, $clients, 'project en aanvraag horen bij dezelfde klant');
        $this->assertSame('HRidder Bouwservice', $clients->first()['contact']);
        // de opdrachtsom gaat mee met de ene factuur, er blijft geen restant over
        $project = collect((new StateReader($this->admin))->list('projects'))->firstWhere('naam', 'Stucwerk HRidder Bouwservice');
        $this->assertSame([5012.5, 1], [(float) $project['waarde'], count($project['termijnen'])]);
        $this->assertSame(5012.5, (float) $this->row('invoices/R2026260')['bedrag']);
        $this->assertNotNull(collect((new StateReader($this->admin))->list('tasks'))->firstWhere('titel', 'HRidder Bouwservice nabellen'));
    }

    /** Van een te kleine foto las Nova NL188309587901 en @email.com; beide kwamen zonder waarschuwing op de klantkaart. */
    public function test_een_verkeerd_gelezen_nummer_of_mailadres_valt_op(): void
    {
        foreach (['NL123456782B01', 'NL 1234.56.782.B01', 'BE0123456789'] as $good) {
            $this->assertNull(Actions::vatProblem($good), $good);
        }
        // zonder B, één cijfer anders, te kort
        foreach (['NL188309587901', 'NL188309587B01', 'NL123456789B01', 'NL12345678B01'] as $bad) {
            $this->assertNotNull(Actions::vatProblem($bad), $bad);
        }
        foreach ([['btw_nummer' => 'NL188309587901'], ['kvk' => '5599728']] as $wrong) {
            foreach ([$this->scanned($wrong), ['type' => 'klant_bijwerken', 'klant_id' => 'c1'] + $wrong, ['type' => 'aanvraag', 'naam' => 'Nieuw'] + $wrong] as $action) {
                try {
                    $this->actions()->check([$action]);
                    $this->fail('had geweigerd moeten worden: '.json_encode($wrong));
                } catch (ActionException $e) {
                    $this->assertStringContainsString('verkeerd gelezen', $e->getMessage());
                }
            }
        }

        $list = [$this->scanned(['mailadres' => 'info@email.com'])];
        $this->assertSame(['Het mailadres eindigt op @email.com. Is het info@gmail.com?'], $this->actions()->doubts($list));
        Cache::put('nova-voorstel:p5', ['user' => $this->admin->id, 'acties' => $list], 60);
        $edit = fn (string $field, string $value) => $this->actingAs($this->admin)->postJson('/os/nova/p5/aanpassen', ['velden' => [['actie' => 0, 'veld' => $field, 'waarde' => $value]]]);
        $edit('btw_nummer', 'NL188309587901')->assertUnprocessable()->assertJsonPath('veld.veld', 'btw_nummer');
        $edit('mailadres', 'info@gmail.com')->assertOk()->assertJsonPath('twijfel', []);
    }

    public function test_een_klant_die_er_al_is_wordt_herkend_en_vergeleken(): void
    {
        app(StateStore::class)->apply($this->admin, [
            ['clients/c8', json_encode(['id' => 'c8', 'naam' => 'HKidder Bouwservice', 'soort' => 'Zakelijk', 'nr' => 'K-1016', 'mail' => 'hrbouw@email.com', 'adres' => 'Teststraat 11', 'postcode' => '1815 LA', 'plaats' => 'Alkmaar', 'btw' => 'NL188309587901'])],
        ]);

        // zoeken vindt hem ook met de goede naam, en laat zien wat er op de kaart staat en wat niet klopt
        $tools = new ReadTools(new StateReader($this->admin), now()->toDateString());
        foreach (['HRidder Bouwservice', 'HRidder'] as $term) {
            $found = $tools->run('zoeken', ['zoekterm' => $term]);
            $this->assertStringContainsString('klant c8: HKidder Bouwservice', $found);
            $this->assertStringContainsString('lijkt op "'.$term.'"', $found);
            $this->assertStringContainsString('Teststraat 11, 1815 LA Alkmaar', $found);
            $this->assertStringContainsString('btw NL188309587901 [klopt niet', $found);
        }
        $this->assertStringNotContainsString('klant c8', $tools->run('zoeken', ['zoekterm' => 'Hendriks']));

        $this->assertStringContainsString('mail hrbouw@email.com [klopt waarschijnlijk niet: @gmail.com', $found);

        // een tweede dossier op hetzelfde adres valt op
        app(StateStore::class)->apply($this->admin, [['projects/PD-2026-0088', json_encode(['id' => 'PD-2026-0088', 'naam' => 'Stucwerk HKidder', 'clientId' => 'c8', 'adres' => 'Proefweg 129', 'plaats' => 'Alkmaar', 'phase' => 2])]]);
        $this->assertStringContainsString('project PD-2026-0088: Stucwerk HKidder, HKidder Bouwservice, Proefweg 129, Alkmaar', (new ReadTools(new StateReader($this->admin), now()->toDateString()))->run('zoeken', ['zoekterm' => 'HRidder']));
        $second = ['type' => 'project', 'klant_id' => 'c8', 'soort_werk' => 'Stucwerk', 'stand' => 'klaar'];
        $this->assertStringContainsString('al een dossier op dit adres: PD-2026-0088', $this->actions()->doubts([$second + ['adres' => 'proefweg 129']])[0]);
        $this->assertSame([], $this->actions()->doubts([$second + ['adres' => 'Proefweg 12']]));

        // bij een wijziging staat erbij wat er nu staat
        $line = $this->actions()->check([['type' => 'klant_bijwerken', 'klant_id' => 'c8', 'naam' => 'HRidder Bouwservice', 'mailadres' => 'h@gmail.com', 'telefoon' => '0612345678']])[0];
        $this->assertStringContainsString('mailadres wordt "h@gmail.com" (nu "hrbouw@email.com")', $line);
        $this->assertStringContainsString('telefoon wordt "0612345678"', $line);
        $this->assertStringNotContainsString('(nu "")', $line);

        // van een foto: wat er goed kon staan en overschreven wordt valt op, wat al fout was niet
        $scan = [['type' => 'klant_bijwerken', 'klant_id' => 'c8', 'klant_postcode' => '1823 LA', 'mailadres' => 'h@gmail.com', 'btw_nummer' => 'NL123456782B01']];
        $this->assertSame(['Dit staat nu anders op de klantkaart: postcode 1815 LA. Kijk op het document wat klopt; met Aanpassen zet je het terug.'], $this->actions()->doubts($scan, true));
        $this->assertSame([], $this->actions()->doubts($scan));
        Cache::put('nova-voorstel:p6', ['user' => $this->admin->id, 'acties' => $scan, 'scan' => true], 60);
        $back = $this->actingAs($this->admin)->postJson('/os/nova/p6/aanpassen', ['velden' => [['actie' => 0, 'veld' => 'klant_postcode', 'waarde' => '1815 LA']]])->assertOk()->assertJsonPath('twijfel', []);
        $this->assertStringNotContainsString('postcode', $back->json('changes.0'));

        // toch als nieuwe klant voorgesteld: een waarschuwing, bij bijna dezelfde naam of hetzelfde adres
        $new = fn (array $x) => $this->actions()->doubts([['type' => 'klant', 'naam' => 'HRidder Bouwservice'] + $x]);
        $this->assertStringContainsString('lijkt op een klant die er al is: HKidder Bouwservice (K-1016', $new([])[0]);
        $this->assertCount(1, $this->actions()->doubts([['type' => 'klant', 'naam' => 'Heel anders', 'klant_adres' => 'Teststr. 11', 'klant_postcode' => '1815LA']]));
        $this->assertSame([], $this->actions()->doubts([['type' => 'klant', 'naam' => 'Heel anders', 'klant_adres' => 'Teststraat 12', 'klant_postcode' => '1815 LA']]));
    }

    public function test_een_verbeterd_voorstel_wordt_opnieuw_gecontroleerd(): void
    {
        $edit = fn (string $field, mixed $value, int $action = 0, ?int $invoice = null) => $this->actingAs($this->admin)->postJson('/os/nova/p4/aanpassen', ['velden' => [['actie' => $action, 'factuur' => $invoice, 'veld' => $field, 'waarde' => $value]]]);
        $store = fn (array $list) => Cache::put('nova-voorstel:p4', ['user' => $this->admin->id, 'acties' => $list], 60);

        $store([$this->scanned()]);
        $edit('naam', '')->assertUnprocessable()->assertJsonPath('veld.veld', 'naam')->assertJsonPath('message', 'Naam van de klant: dit moet ingevuld zijn.');
        $edit('mailadres', 'geen adres')->assertUnprocessable()->assertJsonPath('veld.veld', 'mailadres');
        $edit('datum', '2026-02-31', 0, 0)->assertUnprocessable()->assertJsonPath('veld.factuur', 0);
        // het soort actie en het dossier liggen vast
        foreach (['type', 'klant_id', 'project_id', 'activiteit'] as $field) {
            $edit($field, 'x')->assertUnprocessable();
        }
        $this->assertSame([$this->scanned()], Cache::get('nova-voorstel:p4')['acties'], 'een afgekeurde verbetering laat het voorstel zoals het was');

        // de juiste naam blijkt van een klant te zijn die er al is: geen dubbele klantkaart
        $edit('naam', 'Familie de Boer')->assertOk()->assertJsonPath('melding', fn ($m) => str_contains($m, 'staat al in het systeem'));
        $this->assertSame('c1', Cache::get('nova-voorstel:p4')['acties'][0]['klant_id']);

        $store([['type' => 'klant_bijwerken', 'klant_id' => 'c1', 'telefoon' => '06 1']]);
        $edit('mailadres', '')->assertUnprocessable()->assertJsonPath('message', fn ($m) => str_contains($m, 'leegmaken kan niet'));
        $edit('naam', 'Familie den Boer')->assertOk()->assertJsonPath('changes.0', fn ($t) => str_contains($t, 'dossier PD-1 heet daarna "Badkamer den Boer"'));

        // alleen wie het voorstel vroeg
        $this->actingAs(User::factory()->create(['role' => UserRole::Admin]))->postJson('/os/nova/p4/aanpassen', ['velden' => [['actie' => 0, 'veld' => 'naam', 'waarde' => 'X']]])->assertUnprocessable();
        $this->actingAs(User::factory()->create(['role' => UserRole::Klant]))->postJson('/os/nova/p4/aanpassen', ['velden' => [['actie' => 0, 'veld' => 'naam', 'waarde' => 'X']]])->assertForbidden();
    }

    public function test_de_klant_krijgt_de_scan_van_zijn_factuur_niet(): void
    {
        $strip = new \ReflectionMethod(ClientScope::class, 'invoice');
        $invoice = (object) ['nr' => 'R2026260', 'bedrag' => 5021, 'scan' => (object) ['naam' => 'Scan.jpg', 'url' => '/os/bestanden/x']];

        $seen = $strip->invoke((new \ReflectionClass(ClientScope::class))->newInstanceWithoutConstructor(), $invoice);
        $this->assertSame(['nr' => 'R2026260', 'bedrag' => 5021], (array) $seen);
        $this->assertObjectHasProperty('scan', $invoice);
    }
}
