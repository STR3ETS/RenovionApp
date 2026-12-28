<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Mail\AccountInvitation;
use App\Mail\OutboxMail;
use App\Models\OsFile;
use App\Models\OsRow;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * De outbox gaat echt de deur uit (App\Os\Outbox): wat er verstuurd wordt,
 * door wie, met welke knop, en wat er nooit verstuurd wordt.
 */
class OsOutboxTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->admin = User::factory()->create(['name' => 'Imad Test', 'email' => 'imad@renovion.nl', 'role' => UserRole::Admin]);
        $this->sync($this->admin, [
            ['prefs', json_encode(['huis' => ['naam' => 'Renovion Groep BV', 'adres' => 'Rak 145', 'pc' => '1551 NA', 'tel' => '+31 6 395 353 00', 'mail' => 'info@renoviongroep.nl', 'kvk' => '61682543']])],
            ['clients/c1', json_encode(['id' => 'c1', 'naam' => 'Alex de Cuba', 'contact' => 'Alex', 'mail' => 'alex@example.nl'])],
            ['projects/PD-1', json_encode(['id' => 'PD-1', 'naam' => 'Renovatie Alex', 'clientId' => 'c1', 'activity' => []])],
        ]);
    }

    private function sync(User $user, array $changes)
    {
        return $this->actingAs($user)->postJson('/os/opslaan', ['since' => 0, 'changes' => $changes]);
    }

    private function row(string $path): mixed
    {
        return json_decode((string) OsRow::query()->where('path', $path)->value('value'), true);
    }

    private function offerte(array $extra = []): array
    {
        return array_merge(['d' => '2026-12-19', 'aan' => 'alex@example.nl', 'onderwerp' => 'Uw offerte REN-2026-0006', 'pid' => 'PD-1', 'soort' => 'offerte', 'ref' => 'REN-2026-0006',
            'mail' => ['vorm' => 'u', 'aanhef' => '', 'kop' => 'Uw offerte voor Renovatie Alex', 'tekst' => ['Beste Alex,', 'In uw persoonlijke omgeving staat offerte REN-2026-0006 voor u klaar.'],
                'knop' => ['label' => 'Offerte bekijken en ondertekenen', 'doel' => 'portaal'], 'groet' => ['Met vriendelijke groet,', 'Raphael', 'Renovion Groep BV']]], $extra);
    }

    public function test_een_offerte_gaat_echt_weg_met_een_inloglink_en_de_verzender_krijgt_een_bevestiging(): void
    {
        $this->sync($this->admin, [
            ['extraUsers/k1', json_encode(['id' => 'k1', 'naam' => 'Alex', 'sysrol' => 'Klant', 'mail' => 'alex@example.nl', 'status' => 'uitgenodigd', 'scope' => 'PD-1', 'stil' => true])],
            ['outbox/kab', json_encode($this->offerte())],
        ])->assertOk()->assertJsonPath('accounts', []);

        // stil: geen losse uitnodiging, de link zit in de offertemail
        Mail::assertNotSent(AccountInvitation::class);
        Mail::assertSent(OutboxMail::class, function (OutboxMail $m) {
            return $m->hasTo('alex@example.nl') && $m->onderwerp === 'Uw offerte REN-2026-0006'
                && str_contains((string) $m->content['knop']['url'], '/uitnodiging/') && $m->content['knop']['label'] === 'Offerte bekijken en ondertekenen';
        });
        Mail::assertSent(OutboxMail::class, fn (OutboxMail $m) => $m->hasTo('imad@renovion.nl') && str_starts_with($m->onderwerp, 'Bevestiging: offerte REN-2026-0006'));

        $entry = $this->row('outbox/kab');
        $this->assertSame('verzonden', $entry['st']);
        $this->assertSame('imad@renovion.nl', $entry['bevestiging']);

        // De mail zelf: huisstijl, knop, voet uit de Huisstijl, antwoorden naar het bedrijf
        $mail = Mail::sent(OutboxMail::class, fn (OutboxMail $m) => $m->hasTo('alex@example.nl'))->first();
        $mail->assertSeeInHtml('Offerte bekijken en ondertekenen');
        $mail->assertSeeInHtml('Rak 145, 1551 NA');
        $mail->assertSeeInText('In uw persoonlijke omgeving staat offerte REN-2026-0006');
        $this->assertSame('Renovion Groep BV', $mail->envelope()->from->name);
        $this->assertSame('info@renoviongroep.nl', $mail->envelope()->replyTo[0]->address);
    }

    public function test_de_ingescande_bon_gaat_als_bijlage_met_de_factuur_mee(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('os/bon.jpg', 'foto');
        $file = OsFile::query()->create(['id' => (string) Str::uuid(), 'name' => 'scan.jpg', 'mime' => 'image/jpeg', 'size' => 4, 'disk_path' => 'os/bon.jpg']);

        $this->sync($this->admin, [['outbox/kf', json_encode($this->offerte(['onderwerp' => 'Factuur F-2026-0001', 'soort' => 'factuur', 'ref' => 'F-2026-0001',
            'bijlagen' => [['naam' => 'Bon O26-0127.jpg', 'url' => $file->url()], ['naam' => 'elders.jpg', 'url' => 'https://example.nl/x.jpg']]]))]])->assertOk();

        $this->assertSame('verzonden', $this->row('outbox/kf')['st']);
        Mail::assertSent(OutboxMail::class, fn (OutboxMail $m) => $m->hasTo('alex@example.nl') && $m->files === [['path' => 'os/bon.jpg', 'name' => 'Bon O26-0127.jpg', 'mime' => 'image/jpeg']]);
    }

    public function test_een_klant_met_eigen_wachtwoord_krijgt_een_gewone_link_naar_het_portaal(): void
    {
        $this->sync($this->admin, [['extraUsers/k1', json_encode(['id' => 'k1', 'naam' => 'Alex', 'sysrol' => 'Klant', 'mail' => 'alex@example.nl', 'status' => 'actief', 'scope' => 'PD-1'])]]);
        User::query()->where('email', 'alex@example.nl')->update(['must_change_password' => false]);

        $this->sync($this->admin, [['outbox/kab', json_encode($this->offerte())]]);
        Mail::assertSent(OutboxMail::class, fn (OutboxMail $m) => $m->hasTo('alex@example.nl') && str_ends_with((string) $m->content['knop']['url'], '/servicehub'));
    }

    public function test_zonder_e_mailadres_blijft_de_mail_staan_met_de_reden(): void
    {
        $this->sync($this->admin, [['outbox/kx', json_encode($this->offerte(['aan' => 'Berend', 'soort' => 'aanvraag']))]]);

        Mail::assertNothingSent();
        $this->assertSame('geen-adres', $this->row('outbox/kx')['st']);
        $this->assertStringContainsString('Berend', $this->row('outbox/kx')['fout']);
    }

    public function test_wat_er_al_stond_of_door_een_klant_of_in_de_demo_wordt_gemaakt_gaat_niet_weg(): void
    {
        // een oude regel die alleen verandert
        OsRow::query()->create(['path' => 'outbox/koud', 'collection' => 'outbox', 'value' => json_encode(['aan' => 'alex@example.nl', 'onderwerp' => 'Oud']), 'rev' => 1]);
        $this->sync($this->admin, [['outbox/koud', json_encode(['aan' => 'alex@example.nl', 'onderwerp' => 'Oud, gewijzigd', 'mail' => ['tekst' => ['x']]])]]);

        // een klant die zelf een outbox-regel maakt
        $this->sync($this->admin, [['extraUsers/k2', json_encode(['id' => 'k2', 'naam' => 'Alex', 'sysrol' => 'Klant', 'mail' => 'alex2@example.nl', 'status' => 'actief', 'scope' => 'PD-1'])]]);
        $klant = User::query()->where('email', 'alex2@example.nl')->firstOrFail();
        $klant->forceFill(['must_change_password' => false])->save();
        $this->sync($klant, [['outbox/kk', json_encode(['aan' => 'iemand@example.nl', 'onderwerp' => 'Phishing', 'mail' => ['tekst' => ['Klik hier']]])]]);

        Mail::assertNotSent(OutboxMail::class);
    }

    public function test_een_partner_krijgt_een_link_naar_het_partnerportaal_en_een_collega_naar_de_app(): void
    {
        $this->sync($this->admin, [
            ['subs/s1', json_encode(['id' => 's1', 'naam' => 'Jansen Tegelwerken', 'contact' => 'Rob Jansen', 'mail' => 'rob@example.nl'])],
            ['outbox/kp', json_encode(['aan' => 'rob@example.nl', 'onderwerp' => 'Prijsaanvraag PA-1: Tegelwerk', 'sid' => 's1', 'soort' => 'prijsaanvraag',
                'mail' => ['vorm' => 'je', 'aanhef' => 'Hoi Rob,', 'kop' => 'Prijsaanvraag', 'tekst' => ['We nodigen je uit.'], 'knop' => ['label' => 'Bekijk de prijsaanvraag', 'doel' => 'partner'], 'groet' => []]])],
            ['outbox/kw', json_encode(['aan' => 'mehmet@example.nl', 'onderwerp' => 'Werkbon WB-1: Stucwerk', 'soort' => 'werkbon',
                'mail' => ['vorm' => 'je', 'aanhef' => 'Hoi Mehmet,', 'kop' => 'Werkbon', 'tekst' => ['Er staat een werkbon klaar.'], 'knop' => ['label' => 'Open de werkbon', 'doel' => 'app', 'pad' => 'werkbon-wb-1'], 'groet' => []]])],
        ]);

        // Rob kreeg ook een uitnodiging (nieuw account); in de prijsaanvraag zit de link naar het portaal
        Mail::assertSent(OutboxMail::class, fn (OutboxMail $m) => $m->hasTo('rob@example.nl') && (str_contains($m->content['knop']['url'], '/uitnodiging/') || str_ends_with($m->content['knop']['url'], '/partner')));
        Mail::assertSent(OutboxMail::class, fn (OutboxMail $m) => $m->hasTo('mehmet@example.nl') && str_ends_with($m->content['knop']['url'], '/werkbon-wb-1'));
        // geen bevestiging bij andere soorten dan offerte en factuur
        Mail::assertNotSent(OutboxMail::class, fn (OutboxMail $m) => $m->hasTo('imad@renovion.nl'));
    }

    public function test_een_mail_van_nova_met_alleen_tekst_gaat_ook_weg(): void
    {
        $this->sync($this->admin, [['outbox/kn', json_encode(['aan' => 'alex@example.nl', 'onderwerp' => 'Planning', 'tekst' => "Beste Alex,\n\nWe starten maandag.\n\nGroet, Imad", 'pid' => 'PD-1'])]]);
        Mail::assertSent(OutboxMail::class, fn (OutboxMail $m) => $m->hasTo('alex@example.nl') && $m->content['tekst'] === ['Beste Alex,', 'We starten maandag.', 'Groet, Imad'] && $m->content['knop'] === null);
    }
}
