<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Mail\AccountInvitation;
use App\Mail\OutboxMail;
use App\Models\OsFile;
use App\Models\OsRow;
use App\Models\User;
use App\Os\SlipPdf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\MailManager;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;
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

    public function test_van_elke_offerte_gaat_een_kopie_naar_kantoor_zonder_de_inloglink_van_de_klant(): void
    {
        $don = User::factory()->create(['name' => 'don', 'email' => 'don@example.nl', 'role' => UserRole::Admin]);
        $this->sync($don, [
            ['extraUsers/k1', json_encode(['id' => 'k1', 'naam' => 'Alex', 'sysrol' => 'Klant', 'mail' => 'alex@example.nl', 'status' => 'uitgenodigd', 'scope' => 'PD-1', 'stil' => true])],
            ['outbox/kab', json_encode($this->offerte())],
        ])->assertOk();

        $entry = $this->row('outbox/kab');
        $this->assertSame(['don@example.nl', 'info@renoviongroep.nl'], [$entry['bevestiging'], $entry['kopie']]);
        Mail::assertSentCount(3);

        foreach (['don@example.nl' => 'Bevestiging', 'info@renoviongroep.nl' => 'Kopie'] as $to => $soort) {
            $mail = Mail::sent(OutboxMail::class, fn (OutboxMail $m) => $m->hasTo($to))->sole();
            $this->assertSame("{$soort}: offerte REN-2026-0006 is verstuurd", $mail->onderwerp);
            $mail->assertSeeInText('per mail verstuurd naar alex@example.nl');
            $mail->assertSeeInText('In uw persoonlijke omgeving staat offerte REN-2026-0006 voor u klaar.');
            $this->assertStringEndsWith('/project-pd-1', $mail->content['knop']['url']);
            $mail->assertDontSeeInHtml('/uitnodiging/');
            $mail->assertDontSeeInText('/uitnodiging/');
        }
        $kopie = Mail::sent(OutboxMail::class, fn (OutboxMail $m) => $m->hasTo('info@renoviongroep.nl'))->sole();
        $kopie->assertSeeInText('door Don per mail');
        $this->assertTrue($kopie->hasReplyTo('don@example.nl'));
        // de klant ziet niet dat er een kopie is
        Mail::assertSent(OutboxMail::class, fn (OutboxMail $m) => $m->hasTo('alex@example.nl') && ! $m->hasTo('info@renoviongroep.nl') && $m->cc === [] && $m->bcc === []);
    }

    public function test_ook_een_offerte_uit_de_mailbuilder_geeft_een_kopie_maar_andere_mails_niet(): void
    {
        $this->sync($this->admin, [['projects/PD-1', json_encode(['id' => 'PD-1', 'naam' => 'Renovatie Alex', 'clientId' => 'c1', 'activity' => [], 'offerte' => ['nr' => 'REN-2026-0006']])]]);
        $mb = $this->offerte(['soort' => 'mailbuilder', 'tpl' => 'm6']);
        unset($mb['ref']);
        $this->sync($this->admin, [
            ['outbox/k1', json_encode($mb)],
            ['outbox/k2', json_encode($this->offerte(['soort' => 'factuur', 'ref' => 'F-2026-0001']))],
            ['outbox/k3', json_encode($this->offerte(['soort' => 'offerte-opvolging']))],
        ])->assertOk();

        $this->assertSame('info@renoviongroep.nl', $this->row('outbox/k1')['kopie']);
        $this->assertArrayNotHasKey('kopie', $this->row('outbox/k2'));
        $this->assertArrayNotHasKey('bevestiging', $this->row('outbox/k3'));
        $kopie = Mail::sent(OutboxMail::class, fn (OutboxMail $m) => $m->hasTo('info@renoviongroep.nl'))->sole();
        $this->assertSame('Kopie: offerte REN-2026-0006 is verstuurd', $kopie->onderwerp);
    }

    public function test_het_adres_voor_de_kopie_staat_in_de_huisstijl_en_leeg_is_geen_kopie(): void
    {
        $stuur = function (string $adres, string $key): array {
            $this->sync($this->admin, [['prefs', json_encode(['huis' => ['mail' => 'info@renoviongroep.nl', 'offkopie' => $adres]])]]);
            $this->sync($this->admin, [['outbox/'.$key, json_encode($this->offerte())]])->assertOk();

            return $this->row('outbox/'.$key);
        };

        $this->assertSame('offertes@example.nl', $stuur('offertes@example.nl', 'k1')['kopie']);
        $this->assertArrayNotHasKey('kopie', $stuur('', 'k2'));
        // wie hem zelf verstuurt vanaf dat adres krijgt één mail
        $zelf = $stuur('Imad@renovion.nl', 'k3');
        $this->assertSame('imad@renovion.nl', $zelf['bevestiging']);
        $this->assertArrayNotHasKey('kopie', $zelf);
        Mail::assertSent(OutboxMail::class, fn (OutboxMail $m) => $m->hasTo('offertes@example.nl'));
        Mail::assertNotSent(OutboxMail::class, fn (OutboxMail $m) => $m->hasTo('info@renoviongroep.nl'));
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
        $this->assertSame(['Bon O26-0127.jpg' => 'foto'], $this->bijlagen('alex@example.nl'));
    }

    /**
     * De bijlagen zoals ze echt de deur uit gaan: Mail::fake bouwt de mail niet op, deze mailer wel.
     *
     * @return array<string, string> naam => inhoud
     */
    private function bijlagen(string $to): array
    {
        $mail = Mail::sent(OutboxMail::class, fn (OutboxMail $m) => $m->hasTo($to))->last();
        $mailer = (new MailManager(app()))->mailer('array');
        $mailer->to($to)->send($mail);
        $out = [];
        foreach ($mailer->getSymfonyTransport()->messages()->last()->getOriginalMessage()->getAttachments() as $part) {
            $out[(string) $part->getFilename()] = $part->getBody();
        }

        return $out;
    }

    private function bon(array $extra = []): array
    {
        return array_merge(['nr' => 'FB-2026-0001', 'uid' => 'fb1', 'pid' => 'PD-1', 'sid' => '', 'status' => 'verzonden', 'd' => '2026-12-28', 'sent' => '2026-12-28', 'aan' => ['sid' => '', 'naam' => 'Bouwbedrijf Dura', 'mail' => 'rob@example.nl'],
            'oms' => 'Stucwerk week 52', 'bedrag' => 1250.5, 'regels' => [['oms' => 'Stucwerk', 'aantal' => 25, 'eenheid' => 'uur', 'bedrag' => 1250.5]], 'kv' => [['l' => 'Werknummer', 'v' => 'PD-1']], 'vast' => ['reeds' => 0, 'totaal' => 1250.5, 'tekst' => 'Mail je factuur.']], $extra);
    }

    private function bonmail(array $extra = []): array
    {
        return array_merge(['d' => '2026-12-28', 'aan' => 'rob@example.nl', 'onderwerp' => 'Facturatiebon FB-2026-0001', 'pid' => 'PD-1', 'soort' => 'facturatiebon', 'ref' => 'FB-2026-0001', 'versie' => 1,
            'mail' => ['vorm' => 'je', 'aanhef' => 'Hoi Bouwbedrijf Dura,', 'kop' => 'Je facturatiebon', 'tekst' => ['In de bijlage vind je facturatiebon FB-2026-0001.'], 'knop' => null, 'groet' => []]], $extra);
    }

    public function test_een_facturatiebon_gaat_met_de_pdf_naar_het_adres_dat_is_ingevuld(): void
    {
        // Rob staat niet bij Onderaannemers: het adres is met de hand ingevuld (28 december 2026: die mail kwam nooit).
        $this->sync($this->admin, [['fbons/FB-2026-0001', json_encode($this->bon())], ['outbox/kb', json_encode($this->bonmail())]])->assertOk();

        $this->assertSame('verzonden', $this->row('outbox/kb')['st']);
        $files = $this->bijlagen('rob@example.nl');
        $this->assertSame(['Facturatiebon FB-2026-0001.pdf'], array_keys($files));
        $this->assertStringStartsWith('%PDF-', $files['Facturatiebon FB-2026-0001.pdf']);
        Mail::assertSent(OutboxMail::class, fn (OutboxMail $m) => $m->hasTo('rob@example.nl') && $m->content['knop'] === null && $m->hasReplyTo('inkoop@renoviongroep.nl'));
        // ook onderaan de mail en op de bon zelf staat het inkoopadres, niet info@
        $mail = Mail::sent(OutboxMail::class, fn (OutboxMail $m) => $m->hasTo('rob@example.nl'))->sole();
        $mail->assertSeeInHtml('mailto:inkoop@renoviongroep.nl');
        $mail->assertDontSeeInHtml('info@renoviongroep.nl');
        $voet = null;
        View::composer('pdf.facturatiebon', function ($view) use (&$voet) {
            $voet = $view->getData()['voet'];
        });
        SlipPdf::render($this->bon());
        $this->assertSame('inkoop@renoviongroep.nl', $voet[1][0]);
        $this->assertNotContains('info@renoviongroep.nl', $voet[1]);

        // nog een keer mailen kan: een nieuwe regel, dezelfde bon
        $this->sync($this->admin, [['outbox/kc', json_encode($this->bonmail())]])->assertOk();
        $this->assertSame('verzonden', $this->row('outbox/kc')['st']);
        Mail::assertSentCount(2);
    }

    public function test_antwoorden_op_een_facturatiebon_gaan_naar_het_inkoopadres_uit_de_huisstijl(): void
    {
        $this->sync($this->admin, [['prefs', json_encode(['huis' => ['mail' => 'kantoor@example.nl', 'inkoop' => 'facturen@example.nl']])]]);
        $this->sync($this->admin, [['fbons/FB-2026-0001', json_encode($this->bon())], ['outbox/kb', json_encode($this->bonmail())],
            ['outbox/kc', json_encode($this->bonmail(['soort' => 'team', 'aan' => 'ander@example.nl']))]])->assertOk();

        Mail::assertSent(OutboxMail::class, fn (OutboxMail $m) => $m->hasTo('rob@example.nl') && $m->hasReplyTo('facturen@example.nl'));
        Mail::assertSent(OutboxMail::class, fn (OutboxMail $m) => $m->hasTo('ander@example.nl') && $m->hasReplyTo('kantoor@example.nl'));
    }

    public function test_een_concept_van_een_facturatiebon_gaat_nooit_de_deur_uit(): void
    {
        $this->sync($this->admin, [['fbons/FB-2026-0001', json_encode($this->bon(['status' => 'concept']))], ['outbox/kb', json_encode($this->bonmail())], ['outbox/kc', json_encode($this->bonmail(['ref' => 'FB-2026-0009']))]])->assertOk();

        $this->assertSame('mislukt', $this->row('outbox/kb')['st']);
        $this->assertSame('mislukt', $this->row('outbox/kc')['st']);
        Mail::assertNothingSent();
    }

    public function test_de_pdf_van_de_facturatiebon_werkt_ook_met_een_eigen_logo_en_veel_regels(): void
    {
        $logo = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';
        $this->sync($this->admin, [['prefs', json_encode(['huis' => ['naam' => 'Renovion Groep BV', 'logo' => $logo, 'accent' => 'oranje', 'slogan' => '']])]]);
        $regels = array_map(fn ($i) => ['oms' => "Regel {$i} <b>&", 'sub' => 'Eerste → ✓', 'bedrag' => 10], range(1, 60));

        $klein = SlipPdf::render($this->bon());
        $groot = SlipPdf::render($this->bon(['regels' => $regels, 'versie' => 2, 'corr' => [['was' => ['d' => '2026-12-01']]], 'noot' => "Regel een\nRegel twee"]));
        $this->assertSame(1, preg_match_all('#/Type /Page\b(?!s)#', $klein));
        $this->assertGreaterThan(2, preg_match_all('#/Type /Page\b(?!s)#', $groot));
        // ook een bon waar bijna niets op staat breekt niet
        $this->assertStringStartsWith('%PDF-', SlipPdf::render(['nr' => 'FB-2026-0002']));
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
