<?php

namespace App\Os\Ai;

use App\Models\OsRow;
use App\Models\User;
use App\Os\Roles;
use App\Os\StateStore;

/**
 * Wat Nova en de agents mogen voorstellen, en hoe het wordt uitgevoerd.
 *
 * Een voorstel is een lijst acties ({type, ...velden}). Bij het voorstellen
 * controleert check() of alles klopt (bestaat het project, de persoon, de
 * regel?); pas na bevestiging voert execute() het uit, als de gebruiker die
 * bevestigde. Alles gaat via StateStore, dus met dezelfde rechten en
 * hetzelfde logboek als een handeling in het scherm.
 */
final class Actions
{
    public const TYPES = ['taak', 'taak_bijwerken', 'afspraak', 'notitie', 'contactmoment', 'chatbericht', 'klantbericht', 'mail', 'inplannen', 'planning_wijzigen', 'begrotingsregel', 'begrotingsregel_toevoegen', 'begrotingsregel_verwijderen', 'begroting_opnieuw', 'begroting_vervangen', 'aanvraag', 'lead', 'klant', 'klant_bijwerken', 'project', 'project_bijwerken', 'factuur', 'kosten'];

    /** Velden van een begrotingsregel: actieveld => veld in de regel (zie mkBegroting en calcB in app.js). */
    private const LINE_FIELDS = ['omschrijving' => 'd', 'hoeveelheid' => 'q', 'eenheid' => 'u', 'uren_per_eenheid' => 'n', 'materiaal_per_eenheid' => 'm', 'materieel_per_eenheid' => 'e', 'onderaanneming_per_eenheid' => 'o', 'vast_bedrag' => 'v'];

    /** Klantgegevens: actieveld => veld op de klantkaart (zie klAdr en klExtra in app.js). */
    private const CLIENT_FIELDS = ['contactpersoon' => 'contact', 'telefoon' => 'tel', 'telefoon_vast' => 'telVast', 'mailadres' => 'mail', 'klant_adres' => 'adres', 'klant_postcode' => 'postcode', 'klant_plaats' => 'plaats', 'kvk' => 'kvk', 'btw_nummer' => 'btw'];

    /** Gegevens van een bestaand dossier: actieveld => veld op het project. */
    private const PROJECT_FIELDS = ['projectnaam' => 'naam', 'adres' => 'adres', 'plaats' => 'plaats', 'soort_werk' => 'type', 'start' => 'start', 'eind' => 'eind', 'eigenaar' => 'leider', 'btw_tarief' => 'btwPct'];

    /** Een taak of planningsblok wijzigen: actieveld => veld in de regel. */
    private const TASK_FIELDS = ['titel' => 'titel', 'tekst' => 'oms', 'status' => 'status', 'eigenaar' => 'eig', 'deadline' => 'dl', 'prioriteit' => 'prio'];

    private const BLOCK_FIELDS = ['titel' => 'titel', 'medewerker' => 'emp', 'start' => 'start', 'eind' => 'end'];

    /** Velden die alleen zeggen waar een actie over gaat. */
    private const CONTEXT = ['type', 'project_id', 'klant_id', 'taak_id', 'blok_id', 'regel_id'];

    /**
     * Wat iemand in een voorstel zelf kan verbeteren (amend): veld => naam in het scherm, met een ster als het verplicht is.
     * Klantgegevens staan apart, want bij een bestaande klant horen ze niet in het voorstel.
     */
    private const EDIT_CLIENT = ['naam' => 'Naam van de klant*', 'soort' => 'Soort klant', 'contactpersoon' => 'Contactpersoon', 'telefoon' => 'Mobiel', 'telefoon_vast' => 'Vaste telefoon', 'mailadres' => 'E-mail', 'klant_adres' => 'Adres van de klant', 'klant_postcode' => 'Postcode', 'klant_plaats' => 'Plaats', 'kvk' => 'KvK-nummer', 'btw_nummer' => 'Btw-nummer'];

    private const EDIT_LINE = ['hoeveelheid' => 'Hoeveelheid', 'eenheid' => 'Eenheid', 'uren_per_eenheid' => 'Uren per eenheid', 'materiaal_per_eenheid' => 'Materiaal per eenheid', 'materieel_per_eenheid' => 'Materieel per eenheid', 'onderaanneming_per_eenheid' => 'Onderaanneming per eenheid', 'vast_bedrag' => 'Vast bedrag'];

    private const EDIT = [
        'taak' => ['titel' => 'Taak*', 'tekst' => 'Omschrijving', 'eigenaar' => 'Voor wie', 'deadline' => 'Deadline', 'prioriteit' => 'Prioriteit'],
        'taak_bijwerken' => ['titel' => 'Taak', 'tekst' => 'Omschrijving', 'eigenaar' => 'Voor wie', 'deadline' => 'Deadline', 'prioriteit' => 'Prioriteit'],
        'afspraak' => ['titel' => 'Afspraak*', 'datum' => 'Datum*', 'tijd' => 'Tijd*'],
        'notitie' => ['tekst' => 'Notitie*'],
        'contactmoment' => ['tekst' => 'Wat er is besproken'],
        'chatbericht' => ['tekst' => 'Bericht*'],
        'klantbericht' => ['tekst' => 'Bericht aan de klant*'],
        'mail' => ['aan' => 'Aan*', 'onderwerp' => 'Onderwerp*', 'tekst' => 'Tekst*'],
        'inplannen' => ['titel' => 'Werk*', 'medewerker' => 'Wie*', 'start' => 'Van*', 'eind' => 'Tot en met*'],
        'planning_wijzigen' => ['titel' => 'Werk', 'medewerker' => 'Wie', 'start' => 'Van', 'eind' => 'Tot en met'],
        'begrotingsregel' => ['omschrijving' => 'Omschrijving'] + self::EDIT_LINE,
        'begrotingsregel_toevoegen' => ['omschrijving' => 'Omschrijving*'] + self::EDIT_LINE,
        'begroting_opnieuw' => ['tekst' => 'Reden'],
        'aanvraag' => self::EDIT_CLIENT + ['projectnaam' => 'Naam van het dossier', 'soort_werk' => 'Soort werk', 'adres' => 'Adres van het werk', 'plaats' => 'Plaats van het werk', 'budget' => 'Budget', 'tekst' => 'Wensen'],
        'lead' => self::EDIT_CLIENT + ['soort_werk' => 'Interesse in', 'budget' => 'Verwachte waarde', 'datum' => 'Opvolgen op', 'tekst' => 'Notitie'],
        'klant' => self::EDIT_CLIENT,
        'klant_bijwerken' => self::EDIT_CLIENT,
        'project' => self::EDIT_CLIENT + ['projectnaam' => 'Naam van het dossier', 'soort_werk' => 'Soort werk', 'adres' => 'Adres van het werk', 'plaats' => 'Plaats van het werk', 'stand' => 'Stand*', 'start' => 'Start', 'eind' => 'Oplevering', 'bedrag' => 'Opdrachtsom excl. btw', 'btw_tarief' => 'Btw-tarief', 'referentie' => 'Referentie van de klant', 'tekst' => 'Omschrijving'],
        'project_bijwerken' => ['projectnaam' => 'Naam van het dossier*', 'soort_werk' => 'Soort werk', 'adres' => 'Adres van het werk', 'plaats' => 'Plaats van het werk', 'start' => 'Start', 'eind' => 'Oplevering', 'eigenaar' => 'Projectleider', 'btw_tarief' => 'Btw-tarief'],
        'kosten' => ['leverancier' => 'Leverancier*', 'nummer' => 'Bon- of factuurnummer', 'datum' => 'Datum', 'bedrag' => 'Bedrag excl. btw*', 'kostensoort' => 'Soort kosten'],
    ];

    /** De facturen in een voorstel (acties project en factuur). */
    private const EDIT_INVOICE = ['nummer' => 'Factuurnummer*', 'datum' => 'Factuurdatum*', 'vervaldatum' => 'Vervaldatum', 'bedrag' => 'Bedrag excl. btw*', 'omschrijving' => 'Omschrijving', 'betaald' => 'Betaald', 'betaald_op' => 'Betaald op'];

    /** Kopje boven de velden die niet over de klant gaan. */
    private const EDIT_HEADS = ['taak' => 'Taak', 'taak_bijwerken' => 'Taak', 'afspraak' => 'Afspraak', 'notitie' => 'Notitie', 'contactmoment' => 'Contactmoment', 'chatbericht' => 'Teamchat', 'klantbericht' => 'Klantportaal', 'mail' => 'Mail', 'inplannen' => 'Planning', 'planning_wijzigen' => 'Planning',
        'begrotingsregel' => 'Begrotingsregel', 'begrotingsregel_toevoegen' => 'Begrotingsregel', 'begroting_opnieuw' => 'Begroting', 'aanvraag' => 'Aanvraag', 'lead' => 'Lead', 'project' => 'Project', 'project_bijwerken' => 'Project', 'kosten' => 'Kosten'];

    /** Soort invoerveld; wat hier niet staat is een gewone regel tekst. */
    private const KINDS = ['tekst' => 'lang', 'eigenaar' => 'persoon', 'medewerker' => 'persoon', 'deadline' => 'datum', 'datum' => 'datum', 'start' => 'datum', 'eind' => 'datum', 'vervaldatum' => 'datum', 'betaald_op' => 'datum', 'tijd' => 'tijd', 'mailadres' => 'mail', 'aan' => 'mail',
        'bedrag' => 'getal', 'budget' => 'getal', 'hoeveelheid' => 'getal', 'uren_per_eenheid' => 'getal', 'materiaal_per_eenheid' => 'getal', 'materieel_per_eenheid' => 'getal', 'onderaanneming_per_eenheid' => 'getal', 'vast_bedrag' => 'getal', 'betaald' => 'ja',
        'soort' => 'keuze', 'stand' => 'keuze', 'prioriteit' => 'keuze', 'btw_tarief' => 'keuze', 'kostensoort' => 'keuze'];

    private const CHOICES = [
        'soort' => ['Particulier' => 'Particulier', 'Zakelijk' => 'Zakelijk'],
        'stand' => ['begroting' => 'Begroting: er komt nog een offerte', 'voorbereiding' => 'Opdracht gegeven, nog inplannen', 'uitvoering' => 'In uitvoering', 'klaar' => 'Klaar'],
        'prioriteit' => ['laag' => 'Laag', 'normaal' => 'Normaal', 'hoog' => 'Hoog'],
        'btw_tarief' => ['21' => '21%', '9' => '9%', '0' => '0% (btw verlegd)'],
        'kostensoort' => ['materiaal' => 'Materiaal', 'onderaanneming' => 'Onderaanneming', 'materieel' => 'Materieel', 'overig' => 'Overig'],
    ];

    /** Waar een nieuw project begint (actie project): fase in het dossier. */
    private const STAGES = ['begroting' => 2, 'voorbereiding' => 5, 'uitvoering' => 6, 'klaar' => 8];

    /** Rollen die facturen vastleggen, zoals invMag() in app.js (facturatie, financieel of offertes in het menu). */
    private const INVOICE_ROLES = ['Superadmin', 'Directie', 'Administratie', 'Sales', 'Calculator', 'Projectleider'];

    /** Interne acties die Nova of een agent zelf mag uitvoeren als de instelling dat toestaat. */
    public const SAFE = ['taak', 'taak_bijwerken', 'notitie', 'contactmoment', 'chatbericht', 'afspraak'];

    /** @var array<string, string> pad => json, wat er bij uitvoeren wordt opgeslagen */
    private array $changes = [];

    /** @var array<string, mixed> wat in deze ronde al gelezen of gewijzigd is */
    private array $cache = [];

    /** Eigenaar van een taak als het voorstel er geen noemt (bij agents: de eigenaar van de skill). */
    public ?string $defaultOwner = null;

    /** Het project dat de laatste aanvraag-actie maakte (voor de website-ingang). */
    public ?string $lastProjectId = null;

    /** De klant die de laatste actie maakte of bijwerkte. */
    public ?string $lastClientId = null;

    /** @var list<array{naam: string, url: string}> foto's of pdf's waar het voorstel op is gebaseerd ("Foto inscannen"); komen bij de documenten van het dossier */
    public array $attachments = [];

    /** @var array<string, string> klanten die in deze ronde zijn gemaakt: naam => id */
    private array $newClients = [];

    public function __construct(private readonly StateReader $s, private readonly string $today) {}

    /** Het schema van het voorstel-gereedschap. */
    public static function toolDefinition(string $name = 'voorstel', string $extra = ''): array
    {
        $date = ['type' => 'string', 'description' => 'JJJJ-MM-DD'];

        return [
            'name' => $name,
            'description' => 'Leg een voorstel voor aan de gebruiker. Het wordt pas uitgevoerd als een mens op Bevestigen drukt. Gebruik alleen id\'s die je met zoeken, dossier of overzicht hebt gevonden.'.$extra,
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'begrepen' => ['type' => 'string', 'description' => 'In één zin wat je hebt begrepen dat er moet gebeuren.'],
                    'gebruikte_gegevens' => ['type' => 'string', 'description' => 'Kort welke gegevens je gebruikte (dossier, klant, datum).'],
                    'gevolgen' => ['type' => 'string', 'description' => 'Wat de gebruiker moet weten: ontbrekende gegevens, risico, wie het merkt. Leeg als er niets bijzonders is.'],
                    'acties' => [
                        'type' => 'array',
                        'minItems' => 1,
                        'maxItems' => 12,
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'type' => ['type' => 'string', 'enum' => self::TYPES, 'description' => 'taak: nieuwe taak. taak_bijwerken: titel, omschrijving (tekst), status, eigenaar, deadline of prioriteit van een taak. afspraak: in de agenda. notitie: aantekening in het dossier. contactmoment: gebeld, mail, WhatsApp of voicemail vastleggen. chatbericht: bericht in de teamchat. klantbericht: bericht aan de klant in het klantportaal. mail: e-mail aan iemand (komt in de outbox). inplannen: medewerker op een project inplannen. planning_wijzigen: planningsblok verplaatsen of een andere titel geven. begrotingsregel: een bestaande begrotingsregel wijzigen (omschrijving, hoeveelheid, eenheid en/of prijzen; alleen wat je meegeeft verandert). begrotingsregel_toevoegen: nieuwe regel in een hoofdstuk (hoofdstuk = code of naam; bestaat het niet, geef dan ook hoofdstuk_naam en het wordt gemaakt). begrotingsregel_verwijderen: regel_id weghalen. begroting_vervangen: een hele begroting in één keer neerzetten uit een geplakte of besproken begroting of offerte (hoofdstukken met regels); vervangt de regels van de huidige begroting (de oude blijft bewaard) of maakt een nieuwe begroting als er nog geen is. begroting_opnieuw: de hele begroting eruit halen zodat de calculator opnieuw begint (de oude blijft bewaard in het archief van het dossier; tekst = reden). aanvraag: nieuwe klant met een concrete klus; maakt meteen een projectdossier. lead: iemand die we als klant willen binnenhalen maar die nog geen concrete klus heeft; komt in het CRM zonder dossier (naam, en als ze bekend zijn contactpersoon, telefoon, mailadres, plaats, soort_werk als interesse, budget als verwachte waarde, tekst als notitie, datum en tijd voor de eerste opvolging). klant: alleen een nieuwe klant op de klantenlijst, zonder dossier. klant_bijwerken: gegevens van een bestaande klant (klant_id) aanvullen of wijzigen, ook de naam (naam = de nieuwe naam) en soort; geef alleen wat verandert. Bij een nieuwe klantnaam lopen de dossiernamen en open taken waar de oude naam in staat vanzelf mee, dus dan geen losse project_bijwerken. Het eigen adres van de klant is klant_adres, klant_postcode en klant_plaats. project: een projectdossier zonder aanvraagstraat, voor een bestaande klant (klant_id) of meteen met een nieuwe klant (naam en klantgegevens in dezelfde actie, dan geen losse actie klant); stand zegt waar het begint, en facturen die er al zijn gaan mee in facturen. project_bijwerken: gegevens van een bestaand dossier (project_id) wijzigen: projectnaam (de naam van het dossier), adres en plaats van het werk, soort_werk, start, eind, eigenaar (projectleider) of btw_tarief; geef alleen wat verandert. Is de naam van de klant fout gespeld, gebruik dan klant_bijwerken. factuur: een factuur van Renovion die buiten dit systeem al is gemaakt vastleggen bij een bestaand project (project_id en facturen); er gaat niets naar de klant. kosten: een bon of inkoopfactuur van een leverancier boeken op een project (project_id, leverancier, bedrag excl. btw, datum, nummer, kostensoort).'],
                                'titel' => ['type' => 'string'],
                                'tekst' => ['type' => 'string', 'description' => 'Inhoud van notitie, bericht of mail, of omschrijving van een taak.'],
                                'project_id' => ['type' => 'string'],
                                'taak_id' => ['type' => 'string'],
                                'blok_id' => ['type' => 'string'],
                                'regel_id' => ['type' => 'string'],
                                'eigenaar' => ['type' => 'string', 'description' => 'Id van een medewerker'],
                                'medewerker' => ['type' => 'string', 'description' => 'Id van een medewerker'],
                                'deelnemers' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Id\'s van medewerkers'],
                                'deadline' => $date,
                                'datum' => $date,
                                'start' => $date,
                                'eind' => $date,
                                'tijd' => ['type' => 'string', 'description' => 'UU:MM'],
                                'duur_minuten' => ['type' => 'integer'],
                                'soort' => ['type' => 'string', 'description' => 'afspraak: afspraak, terug, intake of overleg. contactmoment: gebeld, geen (geen gehoor), voicemail, mail of wa. aanvraag, lead, klant en project: Particulier of Zakelijk.'],
                                'status' => ['type' => 'string', 'enum' => ['open', 'todo', 'bezig', 'wacht', 'afgerond']],
                                'prioriteit' => ['type' => 'string', 'enum' => ['laag', 'normaal', 'hoog']],
                                'aan' => ['type' => 'string', 'description' => 'E-mailadres'],
                                'onderwerp' => ['type' => 'string'],
                                'uren_per_eenheid' => ['type' => 'number'],
                                'materiaal_per_eenheid' => ['type' => 'number'],
                                'materieel_per_eenheid' => ['type' => 'number'],
                                'onderaanneming_per_eenheid' => ['type' => 'number'],
                                'vast_bedrag' => ['type' => 'number'],
                                'omschrijving' => ['type' => 'string', 'description' => 'Begrotingsregel: omschrijving'],
                                'hoeveelheid' => ['type' => 'number'],
                                'eenheid' => ['type' => 'string', 'description' => 'm², m1, st, post, uur ...'],
                                'hoofdstuk' => ['type' => 'string', 'description' => 'Begrotingsregel toevoegen: code (bijv. 42) of naam van het hoofdstuk'],
                                'hoofdstuk_naam' => ['type' => 'string', 'description' => 'Naam voor een nieuw hoofdstuk'],
                                'hoofdstukken' => ['type' => 'array', 'description' => 'Alleen bij begroting_vervangen', 'items' => ['type' => 'object', 'properties' => [
                                    'code' => ['type' => 'string'], 'naam' => ['type' => 'string'],
                                    'regels' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                                        'omschrijving' => ['type' => 'string', 'description' => 'Titel van de post'], 'toelichting' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'De punten onder de post, elk apart'],
                                        'hoeveelheid' => ['type' => 'number'], 'eenheid' => ['type' => 'string'],
                                        'uren_per_eenheid' => ['type' => 'number'], 'materiaal_per_eenheid' => ['type' => 'number'], 'materieel_per_eenheid' => ['type' => 'number'],
                                        'onderaanneming_per_eenheid' => ['type' => 'number'], 'vast_bedrag' => ['type' => 'number'],
                                    ], 'required' => ['omschrijving']]],
                                ], 'required' => ['naam', 'regels']]],
                                'naam' => ['type' => 'string', 'description' => 'Aanvraag, lead, klant of project: naam van de klant (Familie ... of bedrijfsnaam). klant_bijwerken: de nieuwe naam van de klant'],
                                'projectnaam' => ['type' => 'string', 'description' => 'Naam van het dossier. Bij project_bijwerken de nieuwe naam. Bij project en aanvraag weglaten: dan wordt het soort werk plus klantnaam; alleen invullen als de gebruiker zelf een naam noemt.'],
                                'klant_id' => ['type' => 'string', 'description' => 'Id van een bestaande klant (klant_bijwerken, project, aanvraag)'],
                                'contactpersoon' => ['type' => 'string'],
                                'telefoon' => ['type' => 'string'],
                                'telefoon_vast' => ['type' => 'string'],
                                'mailadres' => ['type' => 'string'],
                                'klant_adres' => ['type' => 'string', 'description' => 'Straat en huisnummer van de klant zelf (het adres op de factuur), niet het werkadres'],
                                'klant_postcode' => ['type' => 'string'],
                                'klant_plaats' => ['type' => 'string'],
                                'kvk' => ['type' => 'string', 'description' => 'KvK-nummer van de klant'],
                                'btw_nummer' => ['type' => 'string', 'description' => 'Btw-nummer van de klant'],
                                'adres' => ['type' => 'string', 'description' => 'Werkadres: straat en huisnummer waar het werk is'],
                                'plaats' => ['type' => 'string', 'description' => 'Plaats van het werkadres'],
                                'soort_werk' => ['type' => 'string', 'description' => 'Badkamerrenovatie, Keukenrenovatie, Aanbouw, Dakkapel, Renovatie, Verbouwing, Nieuwbouw, Onderhoud, Stucwerk, Schilderwerk, Tegelwerk, Elektrawerk, Loodgieterswerk, Dakwerk of Gevelisolatie. Meer dan één soort werk: met een komma ertussen, bijvoorbeeld "Badkamerrenovatie, Stucwerk".'],
                                'budget' => ['type' => 'number'],
                                'stand' => ['type' => 'string', 'enum' => array_keys(self::STAGES), 'description' => 'Alleen bij project. begroting: er moet nog een offerte komen. voorbereiding: opdracht is gegeven, moet nog worden ingepland. uitvoering: het werk loopt. klaar: het werk is gedaan en opgeleverd.'],
                                'bedrag' => ['type' => 'number', 'description' => 'project: afgesproken prijs excl. btw. kosten: bedrag excl. btw.'],
                                'btw_tarief' => ['type' => 'number', 'enum' => [0, 9, 21], 'description' => 'Bij project en project_bijwerken: 0 = btw verlegd. Weglaten als het niet bekend is.'],
                                'referentie' => ['type' => 'string', 'description' => 'Referentie of werkbonnummer van de klant'],
                                'facturen' => ['type' => 'array', 'description' => 'Bij project en factuur: facturen van Renovion aan de klant die al bestaan', 'items' => ['type' => 'object', 'properties' => [
                                    'nummer' => ['type' => 'string', 'description' => 'Factuurnummer precies zoals het er staat'], 'datum' => $date, 'vervaldatum' => $date,
                                    'bedrag' => ['type' => 'number', 'description' => 'Bedrag excl. btw'], 'omschrijving' => ['type' => 'string'],
                                    'betaald' => ['type' => 'boolean', 'description' => 'true als op het document staat (ook met pen) of de gebruiker zegt dat hij betaald is'],
                                    'betaald_op' => ['description' => 'JJJJ-MM-DD, alleen als die datum bekend is'] + $date,
                                    'foto' => ['type' => 'integer', 'description' => 'Op de hoeveelste foto deze factuur staat, 1 is de eerste'],
                                ], 'required' => ['nummer', 'datum', 'bedrag', 'betaald']]],
                                'leverancier' => ['type' => 'string', 'description' => 'Alleen bij kosten'],
                                'nummer' => ['type' => 'string', 'description' => 'Alleen bij kosten: bon- of factuurnummer'],
                                'kostensoort' => ['type' => 'string', 'enum' => ['materiaal', 'onderaanneming', 'materieel', 'overig']],
                            ],
                            'required' => ['type'],
                        ],
                    ],
                ],
                'required' => ['begrepen', 'acties'],
            ],
        ];
    }

    /**
     * Controleer een voorstel. Geeft per actie een leesbare regel terug, of
     * gooit een uitleg die terug naar het model gaat zodat het kan verbeteren.
     *
     * @param  list<array<string, mixed>>  $actions
     * @return list<string>
     */
    public function check(array $actions): array
    {
        $lines = [];
        foreach (array_values($actions) as $i => $a) {
            $error = $this->problem($a);
            if ($error) {
                throw new ActionException('Actie '.($i + 1).' ('.($a['type'] ?? '?').'): '.$error);
            }
            $lines[] = $this->describe($a);
        }

        return $lines;
    }

    public static function isSafe(array $actions): bool
    {
        foreach ($actions as $a) {
            if (! in_array($a['type'] ?? '', self::SAFE, true)) {
                return false;
            }
        }

        return true;
    }

    private function problem(array $a): ?string
    {
        $type = $a['type'] ?? '';
        $need = fn (string ...$fields) => ($missing = array_values(array_filter($fields, fn ($f) => ! isset($a[$f]) || $a[$f] === '' || $a[$f] === []))) ? 'ontbreekt: '.implode(', ', $missing) : null;
        $date = fn (?string $d) => $d === null || preg_match('/^\d{4}-\d{2}-\d{2}$/', $d);
        $project = fn (bool $required) => isset($a['project_id']) && $a['project_id'] !== ''
            ? ($this->s->project((string) $a['project_id']) ? null : 'project '.$a['project_id'].' bestaat niet')
            : ($required ? 'ontbreekt: project_id' : null);
        $person = fn (?string $id) => $id === null || $id === '' || $this->s->person($id) ? null : "medewerker {$id} bestaat niet";

        return match ($type) {
            'taak' => $need('titel') ?? $project(false) ?? $person($a['eigenaar'] ?? null) ?? ($date($a['deadline'] ?? null) ? null : 'deadline moet JJJJ-MM-DD zijn'),
            'taak_bijwerken' => $need('taak_id') ?? ($this->s->find('tasks', 'id', $a['taak_id']) ? null : 'taak '.$a['taak_id'].' bestaat niet') ?? $this->unknownField($a, array_keys(self::TASK_FIELDS)) ?? $person($a['eigenaar'] ?? null) ?? ($date($a['deadline'] ?? null) ? null : 'deadline moet JJJJ-MM-DD zijn'),
            'afspraak' => $need('titel', 'datum', 'tijd') ?? $project(false) ?? ($date($a['datum']) ? null : 'datum moet JJJJ-MM-DD zijn') ?? (preg_match('/^\d{2}:\d{2}$/', (string) $a['tijd']) ? null : 'tijd moet UU:MM zijn') ?? $this->people($a['deelnemers'] ?? []),
            'notitie' => $need('tekst') ?? $project(true),
            'contactmoment' => $need('soort') ?? $project(true) ?? (in_array($a['soort'], ['gebeld', 'geen', 'voicemail', 'mail', 'wa', 'terug'], true) ? null : 'soort moet gebeld, geen, voicemail, mail of wa zijn'),
            'chatbericht' => $need('tekst') ?? $project(false),
            'klantbericht' => $need('tekst') ?? $project(true),
            'mail' => $need('aan', 'onderwerp', 'tekst') ?? (filter_var($a['aan'], FILTER_VALIDATE_EMAIL) ? null : 'aan is geen geldig e-mailadres') ?? $project(false),
            'inplannen' => $need('medewerker', 'titel', 'start', 'eind') ?? $person($a['medewerker']) ?? $project(false) ?? ($date($a['start']) && $date($a['eind']) && $a['start'] <= $a['eind'] ? null : 'start en eind moeten JJJJ-MM-DD zijn, start voor eind'),
            'planning_wijzigen' => $need('blok_id') ?? ($this->s->find('blocks', 'id', $a['blok_id']) ? null : 'planningsblok '.$a['blok_id'].' bestaat niet') ?? $this->unknownField($a, array_keys(self::BLOCK_FIELDS)) ?? $person($a['medewerker'] ?? null) ?? ($date($a['start'] ?? null) && $date($a['eind'] ?? null) ? null : 'start en eind moeten JJJJ-MM-DD zijn'),
            'begrotingsregel' => $need('regel_id') ?? $project(true) ?? $this->budgetOpen($a['project_id']) ?? ($this->findLine($a['project_id'], $a['regel_id']) ? null : 'regel '.$a['regel_id'].' staat niet in de begroting van '.$a['project_id']) ?? $this->unknownField($a, array_keys(self::LINE_FIELDS)) ?? ($this->hasChange($a) ? null : 'geef minstens een van omschrijving, hoeveelheid, eenheid, uren_per_eenheid, materiaal_per_eenheid, materieel_per_eenheid, onderaanneming_per_eenheid of vast_bedrag'),
            'begrotingsregel_toevoegen' => $need('omschrijving') ?? $project(true) ?? $this->budgetOpen($a['project_id']) ?? $this->chapterProblem($a),
            'begrotingsregel_verwijderen' => $need('regel_id') ?? $project(true) ?? $this->budgetOpen($a['project_id']) ?? ($this->findLine($a['project_id'], $a['regel_id']) ? null : 'regel '.$a['regel_id'].' staat niet in de begroting van '.$a['project_id']),
            'begroting_opnieuw' => $project(true) ?? $this->budgetOpen($a['project_id']) ?? $this->offerOpen($a['project_id']),
            'begroting_vervangen' => $project(true) ?? (($this->s->project($a['project_id'])['begroting'] ?? null) ? $this->budgetOpen($a['project_id']) : null) ?? $this->offerOpen($a['project_id'])
                ?? ($this->newChapters($a) ? null : 'ontbreekt: hoofdstukken met regels (omschrijving, hoeveelheid, eenheid en prijzen)'),
            'aanvraag' => $need('naam') ?? $this->contactProblem($a),
            'lead' => $need('naam') ?? $this->contactProblem($a) ?? $person($a['eigenaar'] ?? null) ?? ($date($a['datum'] ?? null) ? null : 'datum moet JJJJ-MM-DD zijn'),
            'klant' => $need('naam') ?? $this->clientProblem($a),
            'klant_bijwerken' => $need('klant_id') ?? ($this->s->client((string) $a['klant_id']) ? null : 'klant '.$a['klant_id'].' bestaat niet') ?? $this->unknownField($a, array_keys(self::EDIT_CLIENT)) ?? $this->contactProblem($a) ?? $this->renameProblem($a)
                ?? ($this->clientChanges($a) ? null : 'er verandert niets: geef minstens een gegeven dat anders is dan nu ('.implode(', ', array_keys(self::EDIT_CLIENT)).')'),
            'project' => $this->projectProblem($a),
            'project_bijwerken' => $project(true) ?? $this->unknownField($a, array_keys(self::PROJECT_FIELDS)) ?? $this->projectChangeProblem($a),
            'factuur' => $project(true) ?? (empty($a['facturen']) ? 'ontbreekt: facturen' : null) ?? $this->invoiceProblem($a),
            'kosten' => $need('leverancier', 'bedrag') ?? $project(true) ?? ($date($a['datum'] ?? null) ? null : 'datum moet JJJJ-MM-DD zijn') ?? ((float) $a['bedrag'] > 0 ? null : 'bedrag moet hoger zijn dan 0')
                ?? (($a['nummer'] ?? '') !== '' && $this->s->find('inkoop', 'nr', self::number($a['nummer'])) ? 'inkoopfactuur '.$a['nummer'].' is al geboekt' : null),
            default => 'onbekend type',
        };
    }

    /**
     * Een veld dat deze actie niet kan wijzigen gaat terug naar het model. Zonder deze controle leek het voorstel te kloppen en
     * veranderde er na het bevestigen niets (28 december 2026: een klantnaam die Nova niet kon wijzigen).
     *
     * @param  list<string>  $fields
     */
    private function unknownField(array $a, array $fields): ?string
    {
        foreach ($a as $key => $value) {
            if (! in_array($key, [...$fields, ...self::CONTEXT], true) && $value !== null && $value !== '' && $value !== []) {
                return 'het veld '.$key.' kan niet met '.$a['type'].' (wel: '.implode(', ', $fields).'). Gebruik het juiste veld of een andere actie, of zeg de gebruiker eerlijk dat dit niet via Nova kan';
            }
        }

        return null;
    }

    /** Wat er op de klantkaart verandert (veld op de kaart => nieuwe waarde); wat al zo stond telt niet. */
    private function clientChanges(array $a): array
    {
        $c = $this->s->client((string) $a['klant_id']) ?? [];
        $new = $this->clientFields($a) + array_filter(['naam' => trim((string) ($a['naam'] ?? '')), 'soort' => (string) ($a['soort'] ?? '')], fn ($v) => $v !== '');
        // Een contactpersoon die gelijk is aan de klantnaam (zo maakt Nova een bedrijf aan) gaat met de naam mee.
        if (isset($new['naam']) && ! isset($new['contact']) && trim((string) ($c['contact'] ?? '')) !== '' && ($c['contact'] ?? '') === ($c['naam'] ?? '')) {
            $new['contact'] = $new['naam'];
        }

        return array_filter($new, fn ($v, $k) => $v !== trim((string) ($c[$k] ?? '')), ARRAY_FILTER_USE_BOTH);
    }

    /** Een nieuwe naam die al van een andere klant is: dan zijn het twee kaarten van dezelfde klant, en dat lost een andere naam niet op. */
    private function renameProblem(array $a): ?string
    {
        $new = $this->clientChanges($a)['naam'] ?? null;
        foreach ($new === null ? [] : $this->s->list('clients') as $c) {
            if ($c['id'] !== $a['klant_id'] && self::same($c['naam'] ?? '', $new)) {
                return 'er is al een andere klant met deze naam: '.$c['id'].' '.($c['naam'] ?? '').' ('.($c['nr'] ?? 'zonder nummer').'). Klanten samenvoegen kan niet via Nova; zeg dat tegen de gebruiker';
            }
        }

        return null;
    }

    /** De dossiers van een klant waar zijn oude naam in staat: projectnummer => nieuwe dossiernaam. */
    private function followingProjects(string $clientId, string $old, string $new): array
    {
        $out = [];
        foreach ($this->s->list('projects') as $p) {
            $name = (string) ($p['naam'] ?? '');
            if (($p['clientId'] ?? '') === $clientId && ($changed = self::replaceName($name, $old, $new)) !== $name) {
                $out[$p['id']] = $changed;
            }
        }

        return $out;
    }

    /** Vervang een klantnaam in een tekst; "Familie" staat niet in een dossiernaam (zie projectName). */
    private static function replaceName(string $text, string $old, string $new): string
    {
        $short = fn (string $n) => trim((string) preg_replace('/^Familie\s+/iu', '', trim($n)));
        foreach ([[trim($old), trim($new)], [$short($old), $short($new)]] as [$from, $to]) {
            if (mb_strlen($from) < 2 || $to === '') {
                continue;
            }
            $changed = preg_replace_callback('/(?<![\p{L}\p{N}])'.preg_quote($from, '/').'(?![\p{L}\p{N}])/u', fn () => $to, $text);
            if ($changed !== null && $changed !== $text) {
                return $changed;
            }
        }

        return $text;
    }

    private static function same(mixed $x, mixed $y): bool
    {
        $n = fn ($v) => preg_replace('/[^\p{L}\p{N}@]/u', '', mb_strtolower((string) $v));

        return $n($x) !== '' && $n($x) === $n($y);
    }

    /** Wat er aan een dossier verandert (veld op het project => nieuwe waarde). */
    private function projectChanges(array $a): array
    {
        $p = $this->s->project((string) $a['project_id']) ?? [];
        $out = [];
        foreach (self::PROJECT_FIELDS as $from => $to) {
            $value = trim((string) ($a[$from] ?? ''));
            if ($value === '') {
                continue;
            }
            $value = match ($to) {
                'type' => implode(', ', self::types($value)),
                'btwPct' => (int) $value,
                default => $value,
            };
            $now = $to === 'btwPct' ? (int) StateReader::btw($p) : trim((string) ($p[$to] ?? ''));
            if ($value !== $now) {
                $out[$to] = $value;
            }
        }

        return $out;
    }

    private function projectChangeProblem(array $a): ?string
    {
        $p = $this->s->project((string) $a['project_id']);
        $new = $this->projectChanges($a);
        $start = $new['start'] ?? $p['start'] ?? null;
        $end = $new['eind'] ?? $p['eind'] ?? null;

        return match (true) {
            ! $new => 'er verandert niets: geef minstens een gegeven dat anders is dan nu ('.implode(', ', array_keys(self::PROJECT_FIELDS)).')',
            isset($new['start']) && ! self::isDate($new['start']), isset($new['eind']) && ! self::isDate($new['eind']) => 'start en eind moeten JJJJ-MM-DD zijn',
            (isset($new['start']) || isset($new['eind'])) && $start && $end && $start > $end => 'start ('.$start.') moet voor eind ('.$end.') liggen',
            isset($new['leider']) && ! $this->s->person($new['leider']) => 'medewerker '.$new['leider'].' bestaat niet',
            isset($new['btwPct']) && ! in_array($new['btwPct'], [0, 9, 21], true) => 'btw_tarief moet 0, 9 of 21 zijn',
            isset($new['btwPct']) && ($p['offerte']['status'] ?? '') === 'geaccepteerd' => 'de opdracht is al akkoord, het btw-tarief ligt vast',
            default => null,
        };
    }

    /** Klopt wat er over een klant is ingevuld? */
    private function contactProblem(array $a): ?string
    {
        return match (true) {
            ! empty($a['mailadres']) && ! filter_var($a['mailadres'], FILTER_VALIDATE_EMAIL) => 'mailadres is ongeldig',
            ! empty($a['soort']) && ! in_array($a['soort'], ['Particulier', 'Zakelijk'], true) => 'soort moet Particulier of Zakelijk zijn',
            ! empty($a['btw_nummer']) && ($error = self::vatProblem((string) $a['btw_nummer'])) !== null => 'btw_nummer '.$a['btw_nummer'].' is verkeerd gelezen: '.$error.'. Raad niet: lees je het niet duidelijk anders, laat btw_nummer dan weg en zeg in gevolgen dat de gebruiker het zelf moet overnemen',
            ! empty($a['kvk']) && ! preg_match('/^\d{8}$/', (string) preg_replace('/[\s.]/', '', (string) $a['kvk'])) => 'kvk '.$a['kvk'].' is verkeerd gelezen: een KvK-nummer heeft 8 cijfers. Raad niet: laat kvk weg en zeg in gevolgen dat de gebruiker het zelf moet overnemen',
            default => null,
        };
    }

    /**
     * Klopt een Nederlands btw-nummer? De vorm is NL, 9 cijfers, B en 2 cijfers, en de cijfers hebben een controlegetal: de
     * elfproef, of bij eenmanszaken (sinds 2020) mod 97. Zo valt een cijfer op dat van een foto verkeerd is gelezen.
     */
    public static function vatProblem(string $number): ?string
    {
        $n = strtoupper((string) preg_replace('/[^a-z0-9]/i', '', $number));
        if (! str_starts_with($n, 'NL')) {
            return null; // een buitenlands nummer kennen we niet
        }
        if (! preg_match('/^NL(\d{9})B(\d{2})$/', $n, $m)) {
            return 'een Nederlands btw-nummer is NL, 9 cijfers, een B en 2 cijfers';
        }
        $sum = -(int) $m[1][8];
        for ($i = 0; $i < 8; $i++) {
            $sum += (int) $m[1][$i] * (9 - $i);
        }
        $rest = 0;
        foreach (str_split('2321'.$m[1].'11'.$m[2]) as $digit) {
            $rest = ($rest * 10 + (int) $digit) % 97;
        }

        return $sum % 11 === 0 || $rest === 1 ? null : 'het controlegetal klopt niet, er is minstens één cijfer anders';
    }

    /** Domeinen die bijna altijd een leesfout of typfout zijn (email.com bestaat wel, dus het blijft een vraag). */
    private const MAIL_TYPOS = ['email.com' => 'gmail.com', 'gmial.com' => 'gmail.com', 'gmai.com' => 'gmail.com', 'gmal.com' => 'gmail.com', 'gnail.com' => 'gmail.com', 'qmail.com' => 'gmail.com', 'gmail.co' => 'gmail.com', 'gmail.nl' => 'gmail.com', 'hotmial.com' => 'hotmail.com', 'hotmai.com' => 'hotmail.com', 'outlok.com' => 'outlook.com'];

    /** Het adres zoals het waarschijnlijk hoort te zijn, als het op een bekende lees- of typfout eindigt. */
    public static function mailTypo(string $mail): ?string
    {
        [$name, $domain] = explode('@', mb_strtolower(trim($mail))) + ['', ''];

        return isset(self::MAIL_TYPOS[$domain]) ? $name.'@'.self::MAIL_TYPOS[$domain] : null;
    }

    /**
     * Wat er in een voorstel twijfelachtig uitziet, voor de kaart. Het houdt niets tegen: de gebruiker kijkt het na.
     *
     * @param  bool  $scanned  gelezen van een foto: dan ook wat er goed kon staan en nu overschreven wordt
     * @return list<string>
     */
    public function doubts(array $actions, bool $scanned = false): array
    {
        $out = [];
        foreach ($actions as $a) {
            if ($scanned && ($a['type'] ?? '') === 'klant_bijwerken' && ($kept = $this->overwritten($a))) {
                $out[] = 'Dit staat nu anders op de klantkaart: '.implode(', ', $kept).'. Kijk op het document wat klopt; met Aanpassen zet je het terug.';
            }
            if (in_array($a['type'] ?? '', ['klant', 'project', 'aanvraag', 'lead'], true) && empty($a['klant_id']) && ($c = $this->lookalikeClient($a))) {
                $out[] = 'Dit lijkt op een klant die er al is: '.($c['naam'] ?? '').' ('.implode(', ', array_filter([$c['nr'] ?? '', StateReader::address($c)])).'). Is het dezelfde, maak hem dan niet nog een keer aan.';
            }
            if (in_array($a['type'] ?? '', ['project', 'aanvraag'], true) && ($p = $this->sameSite($a))) {
                $out[] = 'Deze klant heeft al een dossier op dit adres: '.$p['id'].' '.($p['naam'] ?? '').'. Is dit hetzelfde werk, maak dan geen tweede dossier.';
            }
            foreach (['mailadres', 'aan'] as $field) {
                if ($better = self::mailTypo((string) ($a[$field] ?? ''))) {
                    $out[] = 'Het mailadres eindigt op @'.explode('@', mb_strtolower($a[$field]))[1].'. Is het '.$better.'?';
                }
            }
        }

        return array_values(array_unique($out));
    }

    /** Een nieuwe klant: niet als hij er al is (zelfde naam, mailadres, KvK- of btw-nummer). */
    private function clientProblem(array $a): ?string
    {
        if ($error = $this->contactProblem($a)) {
            return $error;
        }
        if ($match = $this->existingClient($a)) {
            [$c, $why] = $match;

            return 'deze klant bestaat al: '.$c['id'].' '.($c['naam'] ?? '').' (zelfde '.implode(' en ', $why).'). Gebruik klant_id '.$c['id'].' en zeg de gebruiker dat de klant er al was. Staat er iets anders op zijn kaart dan de gebruiker of het document zegt, stel dan klant_bijwerken voor met alleen die velden';
        }

        return null;
    }

    /** @return array{0: array<string, mixed>, 1: list<string>}|null de klant die er al is, en waaraan dat te zien is */
    private function existingClient(array $a): ?array
    {
        foreach ($this->s->list('clients') as $c) {
            $why = array_keys(array_filter([
                'naam' => self::same($a['naam'] ?? '', $c['naam'] ?? ''), 'mailadres' => self::same($a['mailadres'] ?? '', $c['mail'] ?? ''),
                'KvK-nummer' => self::same($a['kvk'] ?? '', $c['kvk'] ?? ''), 'btw-nummer' => self::same($a['btw_nummer'] ?? '', $c['btw'] ?? ''),
            ]));
            if ($why) {
                return [$c, $why];
            }
        }

        return null;
    }

    /** Gegevens op de klantkaart die een voorstel overschrijft terwijl er niets mis mee lijkt. */
    private function overwritten(array $a): array
    {
        $card = $this->s->client($a['klant_id'] ?? null) ?? [];
        $labels = ['adres' => 'adres', 'postcode' => 'postcode', 'plaats' => 'plaats', 'tel' => 'mobiel', 'telVast' => 'vaste telefoon', 'mail' => 'mailadres', 'kvk' => 'KvK-nummer', 'btw' => 'btw-nummer'];
        $out = [];
        foreach (array_intersect_key($labels, $this->clientChanges($a)) as $field => $label) {
            $now = trim((string) ($card[$field] ?? ''));
            $wrong = ($field === 'btw' && self::vatProblem($now)) || ($field === 'mail' && self::mailTypo($now));
            if ($now !== '' && ! $wrong) {
                $out[] = $label.' '.$now;
            }
        }

        return $out;
    }

    /** Een klant met bijna dezelfde naam of met hetzelfde adres: misschien dezelfde, met een leesfout. */
    private function lookalikeClient(array $a): ?array
    {
        $home = fn ($postcode, $address) => preg_match('/\d+/', (string) $address, $m) && trim((string) $postcode) !== '' ? strtoupper((string) preg_replace('/\s+/', '', (string) $postcode)).' '.$m[0] : null;
        $new = $home($a['klant_postcode'] ?? '', $a['klant_adres'] ?? '');

        return array_find($this->s->list('clients'), fn ($c) => StateReader::lookalike((string) ($a['naam'] ?? ''), (string) ($c['naam'] ?? '')) || ($new !== null && $new === $home($c['postcode'] ?? '', $c['adres'] ?? '')));
    }

    /** Een lopend dossier van dezelfde klant op hetzelfde werkadres. */
    private function sameSite(array $a): ?array
    {
        if (empty($a['klant_id']) || trim((string) ($a['adres'] ?? '')) === '') {
            return null;
        }

        return array_find($this->s->list('projects'), fn ($p) => ($p['clientId'] ?? '') === $a['klant_id'] && self::same($p['adres'] ?? '', $a['adres']));
    }

    private function projectProblem(array $a): ?string
    {
        $dates = array_filter([$a['start'] ?? null, $a['eind'] ?? null]);

        return match (true) {
            ! empty($a['klant_id']) => $this->s->client((string) $a['klant_id']) ? null : 'klant '.$a['klant_id'].' bestaat niet',
            trim((string) ($a['naam'] ?? '')) === '' => 'ontbreekt: klant_id van een bestaande klant, of naam van een nieuwe klant',
            default => $this->clientProblem($a),
        } ?? match (true) {
            ! isset(self::STAGES[$a['stand'] ?? '']) => 'ontbreekt: stand ('.implode(', ', array_keys(self::STAGES)).')',
            isset($a['btw_tarief']) && ! in_array((float) $a['btw_tarief'], [0.0, 9.0, 21.0], true) => 'btw_tarief moet 0, 9 of 21 zijn',
            count(array_filter($dates, fn ($d) => ! self::isDate($d))) > 0 => 'start en eind moeten JJJJ-MM-DD zijn',
            count($dates) === 2 && $a['start'] > $a['eind'] => 'start moet voor eind liggen',
            ($a['bedrag'] ?? 0) < 0 => 'bedrag mag niet negatief zijn',
            ! empty($a['eigenaar']) && ! $this->s->person($a['eigenaar']) => 'medewerker '.$a['eigenaar'].' bestaat niet',
            $a['stand'] === 'begroting' && ! empty($a['facturen']) => 'een project dat nog een offerte krijgt, heeft nog geen facturen; kies een andere stand',
            default => null,
        } ?? $this->invoiceProblem($a);
    }

    /** De facturen in een voorstel: volledig, nog niet in het systeem, en alleen door wie facturen mag maken. */
    private function invoiceProblem(array $a): ?string
    {
        $seen = [];
        foreach ((array) ($a['facturen'] ?? []) as $i) {
            $nr = self::number($i['nummer'] ?? '');
            $error = match (true) {
                ! $this->mayInvoice() => 'deze gebruiker mag geen facturen vastleggen (dat doen administratie, sales, calculatie, projectleiding of directie); laat de factuur weg en zeg dat',
                $nr === '' => 'ontbreekt: nummer van de factuur',
                ! self::isDate($i['datum'] ?? null) => 'factuur '.$nr.': datum moet JJJJ-MM-DD zijn',
                ! empty($i['vervaldatum']) && ! self::isDate($i['vervaldatum']) => 'factuur '.$nr.': vervaldatum moet JJJJ-MM-DD zijn',
                ! empty($i['betaald_op']) && ! self::isDate($i['betaald_op']) => 'factuur '.$nr.': betaald_op moet JJJJ-MM-DD zijn',
                ! is_numeric($i['bedrag'] ?? null) || (float) $i['bedrag'] <= 0 => 'factuur '.$nr.': bedrag excl. btw ontbreekt',
                isset($seen[$nr]) || $this->s->find('invoices', 'nr', $nr) !== null => 'factuur '.$nr.' staat al in het systeem; neem hem niet nog eens op en zeg dat',
                default => null,
            };
            if ($error) {
                return $error;
            }
            $seen[$nr] = true;
        }

        return null;
    }

    private function mayInvoice(): bool
    {
        $label = Roles::label($this->s->user);

        return array_any(self::INVOICE_ROLES, fn ($role) => Roles::is($label, $role));
    }

    private static function isDate(mixed $d): bool
    {
        return is_string($d) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    /** Een nummer van papier als sleutel: zonder schuine streep of rare tekens (die horen niet in een pad). */
    private static function number(mixed $nr): string
    {
        return mb_substr(trim((string) preg_replace('/[^\p{L}\p{N}._ -]+/u', '-', trim((string) $nr)), ' -'), 0, 60);
    }

    /** De klantgegevens uit een actie in de vorm van de klantkaart; alleen wat is ingevuld. */
    private function clientFields(array $a): array
    {
        $out = [];
        foreach (self::CLIENT_FIELDS as $from => $to) {
            if (isset($a[$from]) && trim((string) $a[$from]) !== '') {
                $out[$to] = trim((string) $a[$from]);
            }
        }
        if (isset($out['postcode']) && preg_match('/^(\d{4})\s*([a-z]{2})(?:[\s,].*)?$/i', $out['postcode'], $m)) {
            $out['postcode'] = $m[1].' '.strtoupper($m[2]);
        }

        return $out;
    }

    /* ---------- een voorstel zelf verbeteren ---------- */

    /**
     * De velden van een voorstel die iemand zelf kan verbeteren, per groep (klant, project, elke factuur ...), met wat er nu staat.
     *
     * @param  list<array<string, mixed>>  $actions
     * @return list<array{actie: int, factuur: ?int, kop: string, velden: list<array<string, mixed>>}>
     */
    public function editable(array $actions): array
    {
        $groups = [];
        foreach (array_values($actions) as $i => $a) {
            $now = $this->currentValues($a);
            $labels = $this->editFields($a);
            $client = array_intersect_key($labels, self::EDIT_CLIENT);
            foreach (['Klant' => $client, self::EDIT_HEADS[$a['type']] ?? '' => array_diff_key($labels, $client)] as $head => $fields) {
                if ($fields) {
                    $groups[] = ['actie' => $i, 'factuur' => null, 'kop' => $head, 'velden' => $this->inputs($fields, $now)];
                }
            }
            foreach (array_values((array) ($a['facturen'] ?? [])) as $n => $invoice) {
                $groups[] = ['actie' => $i, 'factuur' => $n, 'kop' => 'Factuur '.($invoice['nummer'] ?? ''), 'velden' => $this->inputs(self::EDIT_INVOICE, $invoice)];
            }
        }

        return $groups;
    }

    /** Bij een bestaande klant horen zijn gegevens niet in een nieuw project of een nieuwe aanvraag. */
    private function editFields(array $a): array
    {
        $labels = self::EDIT[$a['type'] ?? ''] ?? [];

        return ! empty($a['klant_id']) && in_array($a['type'], ['project', 'aanvraag'], true) ? array_diff_key($labels, self::EDIT_CLIENT) : $labels;
    }

    /** Wat er in de velden staat: het voorstel zelf, aangevuld met wat er nu in het systeem staat of wat de app zelf invult. */
    private function currentValues(array $a): array
    {
        $from = fn (?array $row, array $fields) => array_map(fn ($to) => $row[$to] ?? null, $fields);
        $base = match ($a['type'] ?? '') {
            'taak' => ['eigenaar' => $this->defaultOwner ?? $this->s->user->person_id, 'deadline' => date('Y-m-d', strtotime($this->today.' +1 day')), 'prioriteit' => 'normaal'],
            'taak_bijwerken' => $from($this->s->find('tasks', 'id', $a['taak_id']), self::TASK_FIELDS),
            'planning_wijzigen' => $from($this->s->find('blocks', 'id', $a['blok_id']), self::BLOCK_FIELDS),
            'begrotingsregel' => $from($this->findLine($a['project_id'], $a['regel_id']), self::LINE_FIELDS),
            'klant_bijwerken' => $from(array_merge($this->s->client($a['klant_id']) ?? [], $this->clientChanges($a)), self::CLIENT_FIELDS + ['naam' => 'naam', 'soort' => 'soort']),
            'project_bijwerken' => ['btw_tarief' => (int) StateReader::btw($this->s->project($a['project_id']))] + $from($this->s->project($a['project_id']), self::PROJECT_FIELDS),
            'project' => ['soort' => 'Particulier', 'projectnaam' => $this->newProjectName($a), 'bedrag' => $this->projectAmount($a) ?: null, 'btw_tarief' => $this->projectBtw($a)],
            'aanvraag' => ['soort' => 'Particulier', 'projectnaam' => $this->newProjectName($a)],
            'klant', 'lead' => ['soort' => 'Particulier'],
            'kosten' => ['datum' => $this->today, 'kostensoort' => 'materiaal'],
            default => [],
        };

        return array_filter($a, fn ($v) => $v !== null && $v !== '') + $base;
    }

    private function inputs(array $labels, array $now): array
    {
        $out = [];
        foreach ($labels as $key => $label) {
            $kind = self::KINDS[$key] ?? 'tekst';
            $value = $now[$key] ?? ($kind === 'ja' ? false : '');
            $field = ['veld' => $key, 'label' => rtrim($label, '*'), 'soort' => $kind, 'verplicht' => str_ends_with($label, '*'), 'waarde' => match ($kind) {
                'ja' => (bool) $value,
                'getal' => str_replace('.', ',', (string) $value),
                default => (string) $value,
            }];
            if ($kind === 'keuze') {
                $field['opties'] = array_map(fn ($v, $l) => [(string) $v, $l], array_keys(self::CHOICES[$key]), self::CHOICES[$key]);
            } elseif ($kind === 'persoon') {
                $people = array_filter($this->s->list('emps'), fn ($e) => ($e['status'] ?? 'actief') !== 'gedeactiveerd' || ($e['id'] ?? '') === $value);
                $field['opties'] = array_values(array_map(fn ($e) => [(string) $e['id'], (string) ($e['naam'] ?? $e['id'])], $people));
            }
            $out[] = $field;
        }

        return $out;
    }

    /**
     * Zet verbeteringen van de gebruiker in een voorstel. Alleen de velden uit editable(); wat voor actie het is en over welk
     * dossier hij gaat, ligt vast. Een verbeterde naam gaat mee naar de rest van het voorstel waar dezelfde fout staat.
     *
     * @param  list<array<string, mixed>>  $actions
     * @param  list<array{actie: int, factuur?: ?int, veld: string, waarde: mixed}>  $edits
     * @return array{acties: list<array<string, mixed>>, melding: string}
     */
    public function amend(array $actions, array $edits): array
    {
        $old = $new = array_values($actions);
        $touched = [];
        foreach ($edits as $e) {
            [$i, $n, $key] = [(int) $e['actie'], $e['factuur'] ?? null, (string) $e['veld']];
            $a = $old[$i] ?? null;
            $label = $a === null ? null : ($n === null ? $this->editFields($a)[$key] ?? null : (isset($a['facturen'][$n]) ? self::EDIT_INVOICE[$key] ?? null : null));
            if ($label === null) {
                throw new ActionException('Dit gegeven kan in dit voorstel niet worden aangepast.');
            }
            $value = $this->input($key, $label, $e['waarde'] ?? null, $e);
            // Een gegeven dat er al staat, wordt met een lege waarde niet gewist; zeg dat in plaats van het te negeren.
            if ($value === null && $n === null && preg_match('/_(bijwerken|wijzigen)$/', $a['type']) && trim((string) ($this->currentValues(array_diff_key($a, [$key => 1]))[$key] ?? '')) !== '') {
                throw new ActionException(rtrim($label, '*').': leegmaken kan niet via een voorstel, dat doe je bij de klant of in het dossier zelf.', ['actie' => $i, 'factuur' => null, 'veld' => $key]);
            }
            if ($n === null) {
                $new[$i][$key] = $value;
            } else {
                $new[$i]['facturen'][$n][$key] = $value;
            }
            $touched[$i][$n === null ? $key : $n.'.'.$key] = true;
        }

        foreach ($old as $i => $a) {
            foreach (array_intersect_key($touched[$i] ?? [], self::EDIT_CLIENT) as $key => $_) {
                $this->spread($old, $new, $touched, $a, $key, trim((string) ($a[$key] ?? '')), trim((string) ($new[$i][$key] ?? '')));
            }
            // Eén factuur voor het hele werk: opdrachtsom en factuurbedrag zijn hetzelfde bedrag.
            if (count((array) ($a['facturen'] ?? [])) === 1 && isset($a['bedrag']) && abs((float) $a['bedrag'] - (float) ($a['facturen'][0]['bedrag'] ?? 0)) < 0.005) {
                if (isset($touched[$i]['0.bedrag']) && ! isset($touched[$i]['bedrag'])) {
                    $new[$i]['bedrag'] = $new[$i]['facturen'][0]['bedrag'];
                } elseif (isset($touched[$i]['bedrag']) && ! isset($touched[$i]['0.bedrag']) && $new[$i]['bedrag'] !== null) {
                    $new[$i]['facturen'][0]['bedrag'] = $new[$i]['bedrag'];
                }
            }
        }

        $notes = [];
        foreach ($new as $i => $a) {
            $a['facturen'] = array_map(fn ($f) => array_filter($f, fn ($v) => $v !== null), (array) ($a['facturen'] ?? []));
            $a = array_filter($a, fn ($v) => $v !== null && $v !== []);
            // De verbeterde klant blijkt er al te zijn: het dossier komt bij die klant, zonder dubbele klantkaart.
            if (in_array($a['type'], ['klant', 'project', 'aanvraag'], true) && empty($a['klant_id']) && array_intersect_key($touched[$i] ?? [], self::EDIT_CLIENT) && ($match = $this->existingClient($a))) {
                $who = '"'.($match[0]['naam'] ?? '').'" ('.($match[0]['nr'] ?? 'zonder nummer').')';
                if ($a['type'] === 'klant') {
                    throw new ActionException('Deze klant staat al in het systeem: '.$who.'.', ['actie' => $i, 'factuur' => null, 'veld' => 'naam']);
                }
                $a['klant_id'] = $match[0]['id'];
                $notes[] = 'Klant '.$who.' staat al in het systeem (zelfde '.implode(' en ', $match[1]).'). Het dossier komt bij die klant.';
            }
            $new[$i] = $a;
            if ($a['type'] === 'klant_bijwerken' && $this->renameProblem($a)) {
                throw new ActionException('Er is al een andere klant met deze naam.', ['actie' => $i, 'factuur' => null, 'veld' => 'naam']);
            }
            if (($a['type'] === 'klant_bijwerken' && ! $this->clientChanges($a)) || ($a['type'] === 'project_bijwerken' && ! $this->projectChanges($a))) {
                throw new ActionException('Zo verandert er niets meer: alles staat al zo in het systeem.');
            }
            if ($problem = $this->problem($a)) {
                throw new ActionException('Dit klopt nog niet: '.$problem.'.');
            }
        }

        return ['acties' => $new, 'melding' => implode(' ', array_unique($notes))];
    }

    /** Dezelfde fout staat vaak vaker in een voorstel: zelfde klant in een tweede actie, contactpersoon, dossiernaam, taak of bericht. */
    private function spread(array $old, array &$new, array $touched, array $source, string $key, string $from, string $to): void
    {
        if ($from === '' || $to === '' || $from === $to) {
            return;
        }
        foreach ($old as $j => $a) {
            $free = fn (string $k) => ! isset($touched[$j][$k]) && trim((string) ($a[$k] ?? '')) !== '';
            if ($free($key) && empty($a['klant_id']) && self::same($a['naam'] ?? '', $source['naam'] ?? '') && trim((string) $a[$key]) === $from) {
                $new[$j][$key] = $to;
            }
            if ($key !== 'naam') {
                continue;
            }
            foreach (['contactpersoon', 'projectnaam', 'titel', 'tekst', 'onderwerp', 'omschrijving'] as $text) {
                if ($free($text)) {
                    $new[$j][$text] = self::replaceName((string) $a[$text], $from, $to);
                }
            }
        }
    }

    /** Wat iemand intikte als waarde voor een actie, of een uitleg bij het veld als het niet klopt. */
    private function input(string $key, string $label, mixed $value, array $where): mixed
    {
        $name = rtrim($label, '*');
        $fail = fn (string $text) => throw new ActionException($name.': '.$text, ['actie' => (int) $where['actie'], 'factuur' => $where['factuur'] ?? null, 'veld' => $key]);
        $kind = self::KINDS[$key] ?? 'tekst';
        if ($kind === 'ja') {
            return filter_var($value, FILTER_VALIDATE_BOOL);
        }
        $text = is_scalar($value) ? trim((string) $value) : '';
        if ($text === '') {
            return str_ends_with($label, '*') ? $fail('dit moet ingevuld zijn.') : null;
        }

        switch ($kind) {
            case 'datum':
                return self::isDate($text) ? $text : $fail('kies een geldige datum.');
            case 'tijd':
                return preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $text) ? $text : $fail('gebruik uren en minuten, zoals 10:30.');
            case 'mail':
                return filter_var($text, FILTER_VALIDATE_EMAIL) ? $text : $fail('dit e-mailadres klopt niet.');
            case 'persoon':
                return $this->s->person($text) ? $text : $fail('kies iemand uit de lijst.');
            case 'keuze':
                return isset(self::CHOICES[$key][$text]) ? ($key === 'btw_tarief' ? (int) $text : $text) : $fail('kies iets uit de lijst.');
            case 'getal':
                $number = str_replace(['€', ' ', "\u{a0}"], '', $text);
                // Nederlandse notatie: 5.021 is vijfduizend, 5021,50 heeft centen
                $number = str_contains($number, ',') || preg_match('/^\d{1,3}(\.\d{3})+$/', $number) ? str_replace(['.', ','], ['', '.'], $number) : $number;

                return is_numeric($number) && (float) $number >= 0 ? (float) $number : $fail('vul een bedrag of aantal in, zoals 1250,00.');
            default:
                if ($key === 'btw_nummer' && ($error = self::vatProblem($text)) !== null) {
                    $fail($error.'.');
                }
                if ($key === 'kvk' && ! preg_match('/^\d{8}$/', (string) preg_replace('/[\s.]/', '', $text))) {
                    $fail('een KvK-nummer heeft 8 cijfers.');
                }

                return mb_substr($text, 0, $kind === 'lang' ? 20000 : 300);
        }
    }

    private function people(array $ids): ?string
    {
        foreach ($ids as $id) {
            if (! $this->s->person((string) $id)) {
                return "medewerker {$id} bestaat niet";
            }
        }

        return null;
    }

    private function hasChange(array $a): bool
    {
        foreach (self::LINE_FIELDS as $f => $to) {
            if (isset($a[$f]) && (in_array($to, ['d', 'u'], true) ? trim((string) $a[$f]) !== '' : is_numeric($a[$f]))) {
                return true;
            }
        }

        return false;
    }

    /** Een begroting die er is en nog niet vastligt (na een getekende offerte loopt een wijziging via meerwerk). */
    private function budgetOpen(string $pid): ?string
    {
        $p = $this->s->project($pid);
        if (! ($p['begroting'] ?? null)) {
            return 'project '.$pid.' heeft nog geen begroting';
        }

        return ($p['begroting']['status'] ?? '') === 'Definitief' || ($p['offerte']['status'] ?? '') === 'geaccepteerd'
            ? 'de offerte is getekend, de begroting ligt vast; een wijziging gaat via meerwerk of minderwerk'
            : null;
    }

    /** Opnieuw beginnen kan alleen zolang de offerte niet bij de klant ligt. */
    private function offerOpen(string $pid): ?string
    {
        $o = $this->s->project($pid)['offerte'] ?? null;

        return $o && ($o['status'] ?? 'concept') !== 'concept' ? 'offerte '.($o['nr'] ?? '').' is al verzonden; maak in de offertebuilder een nieuwe versie in plaats van de begroting weg te halen' : null;
    }

    /** Het hoofdstuk voor een nieuwe regel: op code, naam of "code naam". */
    private function findChapter(array $b, string $key): ?int
    {
        $key = trim($key);
        foreach ($b['chapters'] ?? [] as $i => $ch) {
            $code = trim((string) ($ch['code'] ?? ''));
            $name = trim((string) ($ch['name'] ?? ''));
            if ($key !== '' && (strcasecmp($code, $key) === 0 || strcasecmp($name, $key) === 0 || strcasecmp(trim($code.' '.$name), $key) === 0)) {
                return $i;
            }
        }

        return null;
    }

    private function chapterProblem(array $a): ?string
    {
        $b = $this->s->project($a['project_id'])['begroting'];
        $key = trim((string) ($a['hoofdstuk'] ?? ''));
        if ($key === '') {
            return 'ontbreekt: hoofdstuk (code of naam van een hoofdstuk in de begroting, of een nieuwe code met hoofdstuk_naam)';
        }

        return $this->findChapter($b, $key) !== null || trim((string) ($a['hoofdstuk_naam'] ?? '')) !== '' ? null : 'hoofdstuk '.$key.' staat niet in de begroting; geef hoofdstuk_naam om het te maken';
    }

    private function findLine(string $pid, string $lineId): ?array
    {
        $b = $this->s->project($pid)['begroting'] ?? null;
        foreach ($b['chapters'] ?? [] as $ch) {
            foreach ($ch['pars'] ?? [] as $par) {
                foreach ($par['lines'] ?? [] as $line) {
                    if (($line['id'] ?? null) === $lineId) {
                        return $line;
                    }
                }
            }
        }

        return null;
    }

    /** Eén leesbare regel per actie, voor de voorstelkaart. */
    public function describe(array $a): string
    {
        $p = fn () => isset($a['project_id']) && $a['project_id'] ? ' ('.($this->s->project($a['project_id'])['naam'] ?? $a['project_id']).')' : '';
        $who = fn (?string $id) => $id ? $this->s->personName($id) : 'jou';
        $date = fn (?string $d) => $d ? date('j-n-Y', strtotime($d)) : '';

        return match ($a['type']) {
            'taak' => 'Taak "'.$a['titel'].'" voor '.$who($a['eigenaar'] ?? null).($a['deadline'] ?? null ? ', deadline '.$date($a['deadline']) : '').(($a['prioriteit'] ?? '') === 'hoog' ? ', prioriteit hoog' : '').$p(),
            'taak_bijwerken' => 'Taak "'.($this->s->find('tasks', 'id', $a['taak_id'])['titel'] ?? $a['taak_id']).'" bijwerken: '.implode(', ', array_filter([
                ! empty($a['titel']) ? 'heet daarna "'.$a['titel'].'"' : null, ! empty($a['tekst']) ? 'omschrijving "'.$a['tekst'].'"' : null,
                isset($a['status']) ? 'status '.$a['status'] : null, isset($a['eigenaar']) ? 'eigenaar '.$who($a['eigenaar']) : null,
                isset($a['deadline']) ? 'deadline '.$date($a['deadline']) : null, isset($a['prioriteit']) ? 'prioriteit '.$a['prioriteit'] : null,
            ])),
            'afspraak' => 'Afspraak "'.$a['titel'].'" op '.$date($a['datum']).' om '.$a['tijd'].(($a['deelnemers'] ?? []) ? ' met '.implode(', ', array_map(fn ($id) => $this->s->personName($id), $a['deelnemers'])) : '').$p(),
            'notitie' => 'Notitie in het dossier'.$p().': "'.$a['tekst'].'"',
            'contactmoment' => 'Contactmoment vastleggen'.$p().': '.$a['soort'].($a['tekst'] ?? '' ? ', "'.$a['tekst'].'"' : ''),
            'chatbericht' => 'Bericht in de teamchat'.$p().': "'.$a['tekst'].'"',
            'klantbericht' => 'Bericht aan de klant in het portaal'.$p().': "'.$a['tekst'].'"',
            'mail' => 'Mail aan '.$a['aan'].': "'.$a['onderwerp'].'" (komt in de outbox)',
            'inplannen' => $who($a['medewerker']).' inplannen op "'.$a['titel'].'" van '.$date($a['start']).' t/m '.$date($a['eind']).$p(),
            'planning_wijzigen' => 'Planningsblok "'.($this->s->find('blocks', 'id', $a['blok_id'])['titel'] ?? $a['blok_id']).'" '.implode(', ', array_filter([
                ! empty($a['titel']) ? 'heet daarna "'.$a['titel'].'"' : null,
                isset($a['medewerker']) ? 'naar '.$who($a['medewerker']) : null, isset($a['start']) ? 'vanaf '.$date($a['start']) : null, isset($a['eind']) ? 't/m '.$date($a['eind']) : null,
            ])),
            'begrotingsregel' => 'Begrotingsregel "'.($this->findLine($a['project_id'], $a['regel_id'])['d'] ?? $a['regel_id']).'" wijzigen'.$p().': '.$this->lineText($a),
            'begrotingsregel_toevoegen' => 'Begrotingsregel toevoegen in hoofdstuk '.trim($a['hoofdstuk'].' '.($a['hoofdstuk_naam'] ?? '')).$p().': "'.$a['omschrijving'].'"'.(($t = $this->lineText(array_diff_key($a, ['omschrijving' => 1]))) !== '' ? ', '.$t : ''),
            'begrotingsregel_verwijderen' => 'Begrotingsregel "'.($this->findLine($a['project_id'], $a['regel_id'])['d'] ?? $a['regel_id']).'" verwijderen'.$p(),
            'begroting_vervangen' => (function () use ($a, $p) {
                $chapters = $this->newChapters($a);
                $b = $this->s->project($a['project_id'])['begroting'] ?? null;
                $t = StateReader::budgetTotals(['rate' => $b['rate'] ?? 55, 'chapters' => $chapters, 'staart' => $b['staart'] ?? [['pct' => 8], ['pct' => 7]]]);

                return ($b ? 'Begroting '.($b['nr'] ?? '').' vervangen door ' : 'Nieuwe begroting met ').count($chapters).' hoofdstukken en '.$t['regels'].' regels'.$p()
                    .': directe kosten '.StateReader::euro($t['direct']).', totaal excl. btw '.StateReader::euro($t['excl']).' met opslagen ('.implode(', ', array_map(fn ($c) => trim($c['code'].' '.$c['name']), $chapters)).')'
                    .($b ? '; de oude regels blijven bewaard in het dossier' : '');
            })(),
            'begroting_opnieuw' => 'Begroting '.($this->s->project($a['project_id'])['begroting']['nr'] ?? '').' eruit halen zodat de calculator opnieuw begint'.$p()
                .(($this->s->project($a['project_id'])['offerte'] ?? null) ? ', de conceptofferte vervalt ook' : '').'; de oude blijft bewaard in het dossier'.(($a['tekst'] ?? '') ? '. Reden: '.$a['tekst'] : ''),
            'aanvraag' => (empty($a['klant_id']) ? 'Nieuwe aanvraag en klant "'.$a['naam'].'"' : 'Nieuwe aanvraag voor klant "'.$this->clientName($a).'"').(($a['projectnaam'] ?? '') ? ', dossier "'.$a['projectnaam'].'"' : '').(($a['soort_werk'] ?? '') ? ', '.$a['soort_werk'] : '').(($a['plaats'] ?? '') ? ' in '.$a['plaats'] : ''),
            'lead' => 'Nieuwe lead "'.$a['naam'].'" in het CRM, nog zonder dossier'.(($a['soort_werk'] ?? '') ? ', interesse in '.$a['soort_werk'] : '').(($a['plaats'] ?? '') ? ', '.$a['plaats'] : '').(($a['datum'] ?? '') ? ', opvolgen op '.$date($a['datum']) : ''),
            'klant' => 'Nieuwe klant '.$this->clientText($a),
            'klant_bijwerken' => (function () use ($a) {
                $card = $this->s->client($a['klant_id']) ?? [];
                $old = (string) ($card['naam'] ?? $a['klant_id']);
                $new = $this->clientChanges($a);
                $labels = ['naam' => 'naam', 'soort' => 'soort'] + array_combine(array_values(self::CLIENT_FIELDS), array_map(fn ($f) => ['kvk' => 'KvK-nummer', 'btw_nummer' => 'btw-nummer', 'mailadres' => 'mailadres'][$f] ?? str_replace(['klant_', '_'], ['', ' '], $f), array_keys(self::CLIENT_FIELDS)));
                $follow = isset($new['naam']) ? $this->followingProjects($a['klant_id'], $old, $new['naam']) : [];

                return 'Klant "'.$old.'" bijwerken; '.implode('; ', [
                    ...array_map(fn ($k) => $labels[$k].' wordt "'.$new[$k].'"'.($k !== 'naam' && trim((string) ($card[$k] ?? '')) !== '' ? ' (nu "'.$card[$k].'")' : ''), array_keys($new)),
                    ...array_map(fn ($pid, $name) => 'dossier '.$pid.' heet daarna "'.$name.'"', array_keys($follow), $follow),
                ]);
            })(),
            'project_bijwerken' => (function () use ($a, $who, $date) {
                $new = $this->projectChanges($a);
                $labels = ['naam' => 'naam', 'adres' => 'werkadres', 'plaats' => 'plaats van het werk', 'type' => 'soort werk', 'start' => 'start', 'eind' => 'oplevering', 'leider' => 'projectleider', 'btwPct' => 'btw-tarief'];
                $text = fn ($k, $v) => match ($k) {
                    'start', 'eind' => $date($v),
                    'leider' => $who($v),
                    'btwPct' => $v ? $v.'%' : '0% (btw verlegd)',
                    default => '"'.$v.'"',
                };

                return 'Dossier "'.($this->s->project($a['project_id'])['naam'] ?? $a['project_id']).'" bijwerken; '.implode('; ', array_map(fn ($k) => $labels[$k].' wordt '.$text($k, $new[$k]), array_keys($new)));
            })(),
            'project' => (function () use ($a, $date) {
                $f = array_values((array) ($a['facturen'] ?? []));
                $klant = empty($a['klant_id']) ? 'nieuwe klant '.$this->clientText($a) : 'klant "'.($this->s->client($a['klant_id'])['naam'] ?? $a['klant_id']).'"';
                $stand = ['begroting' => 'begint bij de begroting', 'voorbereiding' => 'opdracht gegeven, nog in te plannen', 'uitvoering' => 'in uitvoering', 'klaar' => 'klaar'][$a['stand']];
                $bedrag = $this->projectAmount($a);
                $werk = trim(($a['adres'] ?? '').', '.($a['plaats'] ?? ''), ', ');

                return 'Nieuw project "'.$this->newProjectName($a).'" ('.$stand.($a['stand'] === 'klaar' ? ', opgeleverd '.$date($this->doneOn($a)) : '').') voor '.$klant
                    .($werk !== '' ? '; werkadres '.$werk : '').($bedrag > 0 ? '; opdrachtsom '.StateReader::euro($bedrag).' excl. btw' : '; nog zonder bedrag').', btw '.($this->projectBtw($a) ? $this->projectBtw($a).'%' : 'verlegd (0%)')
                    .($f ? '; '.implode('; ', array_map(fn ($i) => $this->invoiceText($i), $f)) : '');
            })(),
            'factuur' => implode('; ', array_map(fn ($i) => ucfirst($this->invoiceText($i)), array_values((array) $a['facturen']))).$p(),
            'kosten' => 'Inkoopfactuur of bon van '.$a['leverancier'].(($a['nummer'] ?? '') ? ' ('.$a['nummer'].')' : '').' boeken'.$p().': '.StateReader::euro((float) $a['bedrag']).' excl. btw, '.($a['kostensoort'] ?? 'materiaal'),
            default => $a['type'],
        };
    }

    private function clientText(array $a): string
    {
        $f = $this->clientFields($a);
        $address = implode(', ', array_filter([$f['adres'] ?? '', trim(($f['postcode'] ?? '').' '.($f['plaats'] ?? ''))]));

        return '"'.trim((string) $a['naam']).'" ('.implode(', ', array_filter([
            $a['soort'] ?? 'Particulier', isset($f['contact']) ? 'contact '.$f['contact'] : '', $address, $f['mail'] ?? '', $f['tel'] ?? '', $f['telVast'] ?? '',
            isset($f['kvk']) ? 'KvK '.$f['kvk'] : '', isset($f['btw']) ? 'btw-nummer '.$f['btw'] : '',
        ])).')';
    }

    private function invoiceText(array $i): string
    {
        $d = fn (string $x) => date('j-n-Y', strtotime($x));

        return 'factuur '.self::number($i['nummer']).' van '.$d($i['datum']).', '.StateReader::euro((float) $i['bedrag']).' excl. btw, '
            .(! empty($i['betaald']) ? 'betaald'.(! empty($i['betaald_op']) ? ' op '.$d($i['betaald_op']) : '') : 'nog niet betaald'.(! empty($i['vervaldatum']) ? ', vervalt '.$d($i['vervaldatum']) : ''));
    }

    private function clientName(array $a): string
    {
        return empty($a['klant_id']) ? (string) ($a['naam'] ?? '') : (string) ($this->s->client($a['klant_id'])['naam'] ?? '');
    }

    /** De naam van een nieuw dossier: wat er is opgegeven, anders soort werk plus klantnaam. */
    private function newProjectName(array $a): string
    {
        return trim((string) ($a['projectnaam'] ?? '')) ?: $this->projectName((string) ($a['soort_werk'] ?? ''), $this->clientName($a));
    }

    /** De opdrachtsom: wat is afgesproken, anders wat er is gefactureerd. */
    private function projectAmount(array $a): float
    {
        return round((float) (($a['bedrag'] ?? 0) ?: array_sum(array_map(fn ($i) => (float) ($i['bedrag'] ?? 0), (array) ($a['facturen'] ?? [])))), 2);
    }

    /** Het btw-tarief: wat er staat, anders de standaardregel (zakelijk verlegd, verder 21%). */
    private function projectBtw(array $a): int
    {
        $zakelijk = (empty($a['klant_id']) ? ($a['soort'] ?? '') : ($this->s->client($a['klant_id'])['soort'] ?? '')) === 'Zakelijk';

        return isset($a['btw_tarief']) ? (int) $a['btw_tarief'] : ($zakelijk ? 0 : 21);
    }

    /** Wanneer een klaar project is opgeleverd: de einddatum, anders de datum van de laatste factuur, anders vandaag. */
    private function doneOn(array $a): string
    {
        $dates = array_filter(array_column((array) ($a['facturen'] ?? []), 'datum'));

        return ($a['eind'] ?? '') ?: ($dates ? max($dates) : $this->today);
    }

    /** De hoofdstukken van begroting_vervangen in de vorm van de begrotingstool (lege hoofdstukken en regels vallen weg). */
    private function newChapters(array $a): array
    {
        $out = [];
        foreach (array_values((array) ($a['hoofdstukken'] ?? [])) as $i => $h) {
            $lines = [];
            foreach ((array) ($h['regels'] ?? []) as $r) {
                if (is_array($r) && trim((string) ($r['omschrijving'] ?? '')) !== '') {
                    $lines[] = self::fillLine(['id' => $this->id('l'), 't' => 'line', 'd' => '', 'q' => 1, 'u' => 'post', 'n' => 0, 'm' => 0, 'e' => 0, 'o' => 0, 'v' => 0, 'r' => null], $r);
                    // De punten onder een post (zoals in de pdf) als tekstregels eronder
                    foreach ((array) ($r['toelichting'] ?? []) as $t) {
                        $t = trim((string) preg_replace('/^[•\-–]\s*/u', '', (string) $t));
                        if ($t !== '') {
                            $lines[] = ['id' => $this->id('l'), 't' => 'text', 'd' => $t];
                        }
                    }
                }
            }
            if ($lines) {
                $code = trim((string) ($h['code'] ?? ''));
                $out[] = ['id' => $this->id('c'), 'code' => $code !== '' ? $code : (string) (($i + 1) * 10), 'name' => trim((string) ($h['naam'] ?? '')) ?: 'Hoofdstuk', 'open' => true,
                    'pars' => [['id' => $this->id('p'), 'code' => '.01', 'name' => 'Algemeen', 'lines' => $lines]]];
            }
        }

        return $out;
    }

    /** Wat er aan een regel verandert, leesbaar. */
    private function lineText(array $a): string
    {
        $num = fn ($n) => rtrim(rtrim(number_format((float) $n, 2, ',', '.'), '0'), ',');

        return implode(', ', array_filter([
            isset($a['omschrijving']) ? 'omschrijving "'.$a['omschrijving'].'"' : null,
            isset($a['hoeveelheid']) ? 'hoeveelheid '.$num($a['hoeveelheid']).(isset($a['eenheid']) ? ' '.$a['eenheid'] : '') : (isset($a['eenheid']) ? 'eenheid '.$a['eenheid'] : null),
            isset($a['uren_per_eenheid']) ? $num($a['uren_per_eenheid']).' uur per eenheid' : null,
            isset($a['materiaal_per_eenheid']) ? StateReader::euro((float) $a['materiaal_per_eenheid']).' materiaal' : null,
            isset($a['materieel_per_eenheid']) ? StateReader::euro((float) $a['materieel_per_eenheid']).' materieel' : null,
            isset($a['onderaanneming_per_eenheid']) ? StateReader::euro((float) $a['onderaanneming_per_eenheid']).' onderaanneming' : null,
            isset($a['vast_bedrag']) ? StateReader::euro((float) $a['vast_bedrag']).' vast' : null,
        ]));
    }

    /** Zet de meegegeven velden op een regel. */
    private static function fillLine(array $line, array $a): array
    {
        foreach (self::LINE_FIELDS as $from => $to) {
            if (! isset($a[$from])) {
                continue;
            }
            if (in_array($to, ['d', 'u'], true)) {
                if (trim((string) $a[$from]) !== '') {
                    $line[$to] = trim((string) $a[$from]);
                }
            } elseif (is_numeric($a[$from])) {
                $line[$to] = (float) $a[$from];
            }
        }

        return $line;
    }

    /**
     * Voer de acties uit als $user. $agent is de agent die het voorstelde
     * (voor de chat en het logboek), of null voor Nova op verzoek.
     *
     * @param  list<array<string, mixed>>  $actions
     * @return array{rev: int, rejected: list<string>, samenvatting: list<string>}
     */
    public function execute(User $user, array $actions, ?string $agent = null): array
    {
        $this->check($actions);
        $this->changes = [];
        $this->cache = [];
        $this->newClients = [];
        $actor = $agent ? ucfirst($agent).' (agent)' : $this->s->myName();
        $done = [];

        foreach ($actions as $a) {
            $this->apply($a, $actor, $agent);
            $done[] = $this->describe($a);
        }
        $this->attach($actions);

        $result = app(StateStore::class)->apply($user, array_map(fn ($path, $json) => [$path, $json], array_keys($this->changes), $this->changes));

        return ['rev' => $result['rev'], 'rejected' => $result['rejected'], 'samenvatting' => $done];
    }

    private function apply(array $a, string $actor, ?string $agent): void
    {
        $pid = isset($a['project_id']) && $a['project_id'] ? strtoupper((string) $a['project_id']) : '';
        $now = now()->format('H:i');
        $note = fn (string $text, string $kind = 'blue') => $pid ? $this->update('projects/'.$pid, function (array $p) use ($text, $kind) {
            array_unshift($p['activity'], ['d' => $this->today, 't' => $text, 'k' => $kind]);

            return $p;
        }) : null;

        switch ($a['type']) {
            case 'taak':
                $this->add('tasks', ['id' => $this->id('t'), 'titel' => $a['titel'], 'pid' => $pid, 'eig' => $a['eigenaar'] ?? $this->defaultOwner ?? $this->s->user->person_id, 'dl' => $a['deadline'] ?? date('Y-m-d', strtotime($this->today.' +1 day')), 'status' => 'todo', 'prio' => $a['prioriteit'] ?? 'normaal', 'oms' => trim(($a['tekst'] ?? '').($agent ? "\nVoorgesteld door ".ucfirst($agent).'.' : '')), 'checklist' => []]);
                $note('Taak aangemaakt: '.$a['titel']);
                break;
            case 'taak_bijwerken':
                $this->update('tasks/'.$a['taak_id'], fn (array $t) => array_merge($t, self::mapped($a, self::TASK_FIELDS)));
                break;
            case 'afspraak':
                $soort = in_array($a['soort'] ?? '', ['afspraak', 'terug', 'intake', 'overleg'], true) ? $a['soort'] : 'afspraak';
                $this->add('agenda', ['id' => $this->id('a'), 'd' => $a['datum'], 'tijd' => $a['tijd'], 'titel' => $a['titel'], 'sub' => $pid ? ($this->s->project($pid)['naam'] ?? '') : '', 'pid' => $pid, 'wie' => array_values($a['deelnemers'] ?? array_filter([$this->s->user->person_id])), 'type' => $soort, 'dur' => (int) ($a['duur_minuten'] ?? ($soort === 'terug' ? 15 : 60))]);
                $note('Afspraak gepland: '.$a['titel'].' op '.date('j-n', strtotime($a['datum'])).' '.$a['tijd']);
                break;
            case 'notitie':
                $note($a['tekst'].' ('.$actor.')');
                break;
            case 'contactmoment':
                $this->updateMap('contacts', $pid, function (array $list) use ($a, $now) {
                    $list[] = ['id' => $this->id('c'), 'd' => $this->today, 't' => $now, 'type' => $a['soort'], 'by' => $this->s->user->person_id, 'note' => (string) ($a['tekst'] ?? '')];

                    return $list;
                });
                $note('Contactmoment: '.$a['soort'].(($a['tekst'] ?? '') ? ', '.$a['tekst'] : ''));
                break;
            case 'chatbericht':
                $channel = 'algemeen';
                foreach ($this->s->lists['chat.channels'] ?? [] as $ch) {
                    if ($pid && ($ch['pid'] ?? '') === $pid) {
                        $channel = $ch['id'];
                    }
                }
                $this->add('chat.msgs', ['id' => $this->id('m'), 'ch' => $channel, 'van' => $agent ? 'nova' : ($this->s->user->person_id ?: 'nova'), 'agent' => $agent, 'txt' => $a['tekst'], 'd' => $this->today, 'tijd' => $now, 'pinned' => false, 'replies' => [], 'att' => null], false);
                break;
            case 'klantbericht':
                $this->add('klantBerichten', ['id' => $this->id('kb'), 'pid' => $pid, 'van' => 'renovion', 'naam' => $this->s->myName(), 'txt' => $a['tekst'], 'd' => $this->today, 'tijd' => $now], false);
                $note('Bericht aan klant via het portaal'.($agent ? ' (voorgesteld door '.ucfirst($agent).')' : ''));
                break;
            case 'mail':
                $this->add('outbox', ['d' => $this->today, 'aan' => $a['aan'], 'onderwerp' => $a['onderwerp'], 'tekst' => $a['tekst'], 'pid' => $pid, 'door' => $actor], false);
                $note('Mail klaargezet aan '.$a['aan'].': '.$a['onderwerp']);
                break;
            case 'inplannen':
                $this->add('blocks', ['id' => $this->id('b'), 'emp' => $a['medewerker'], 'pid' => $pid, 'titel' => $a['titel'], 'start' => $a['start'], 'end' => $a['eind']], false);
                $note($this->s->personName($a['medewerker']).' ingepland: '.$a['titel']);
                break;
            case 'planning_wijzigen':
                $this->update('blocks/'.$a['blok_id'], fn (array $b) => array_merge($b, self::mapped($a, self::BLOCK_FIELDS)));
                break;
            case 'begrotingsregel':
                $this->update('projects/'.$pid, function (array $p) use ($a) {
                    foreach ($p['begroting']['chapters'] as &$ch) {
                        foreach ($ch['pars'] as &$par) {
                            foreach ($par['lines'] as &$line) {
                                if (($line['id'] ?? null) === $a['regel_id']) {
                                    $line = self::fillLine($line, $a);
                                }
                            }
                        }
                    }
                    $p['begroting']['gewijzigd'] = $this->today;

                    return $p;
                });
                $note('Begrotingsregel gewijzigd: '.($this->findLine($pid, $a['regel_id'])['d'] ?? '').' ('.$actor.')', 'vio');
                break;
            case 'begrotingsregel_toevoegen':
                $this->update('projects/'.$pid, function (array $p) use ($a) {
                    $b = $p['begroting'];
                    $b['chapters'] ??= [];
                    $i = $this->findChapter($b, (string) $a['hoofdstuk']);
                    if ($i === null) {
                        $key = trim((string) $a['hoofdstuk']);
                        $code = preg_match('/^\d+$/', $key) ? $key : (string) (max([0, ...array_map(fn ($c) => (int) ($c['code'] ?? 0), $b['chapters'])]) + 10);
                        $b['chapters'][] = ['id' => $this->id('c'), 'code' => $code, 'name' => trim((string) $a['hoofdstuk_naam']), 'open' => true, 'pars' => []];
                        usort($b['chapters'], fn ($x, $y) => strnatcmp((string) ($x['code'] ?? ''), (string) ($y['code'] ?? '')));
                        $i = $this->findChapter($b, $code);
                    }
                    if (! ($b['chapters'][$i]['pars'] ?? [])) {
                        $b['chapters'][$i]['pars'] = [['id' => $this->id('p'), 'code' => '.01', 'name' => 'Algemeen', 'lines' => []]];
                    }
                    $last = count($b['chapters'][$i]['pars']) - 1;
                    $b['chapters'][$i]['pars'][$last]['lines'][] = self::fillLine(['id' => $this->id('l'), 't' => 'line', 'd' => '', 'q' => 1, 'u' => 'post', 'n' => 0, 'm' => 0, 'e' => 0, 'o' => 0, 'v' => 0, 'r' => null], $a);
                    $b['gewijzigd'] = $this->today;
                    $p['begroting'] = $b;

                    return $p;
                });
                $note('Begrotingsregel toegevoegd: '.$a['omschrijving'].' ('.$actor.')', 'vio');
                break;
            case 'begrotingsregel_verwijderen':
                $name = $this->findLine($pid, $a['regel_id'])['d'] ?? $a['regel_id'];
                $this->update('projects/'.$pid, function (array $p) use ($a) {
                    foreach ($p['begroting']['chapters'] as &$ch) {
                        foreach ($ch['pars'] as &$par) {
                            $par['lines'] = array_values(array_filter($par['lines'] ?? [], fn ($l) => ($l['id'] ?? null) !== $a['regel_id']));
                        }
                    }
                    $p['begroting']['gewijzigd'] = $this->today;

                    return $p;
                });
                $note('Begrotingsregel verwijderd: '.$name.' ('.$actor.')', 'vio');
                break;
            case 'begroting_vervangen':
                $chapters = $this->newChapters($a);
                $this->update('projects/'.$pid, function (array $p) use ($a, $actor, $chapters) {
                    $client = $this->s->client($p['clientId'] ?? null) ?? [];
                    if ($p['begroting'] ?? null) {
                        $p['begrotingArchief'] ??= [];
                        $p['begrotingArchief'][] = ['d' => $this->today, 'door' => $actor, 'reden' => 'Vervangen door Nova'.(($a['tekst'] ?? '') ? ': '.$a['tekst'] : ''), 'begroting' => $p['begroting'], 'offerte' => null];
                        $p['begroting']['chapters'] = $chapters;
                        $p['begroting']['gewijzigd'] = $this->today;
                        $text = 'Begroting '.($p['begroting']['nr'] ?? '').' vervangen door Nova ('.$actor.')';
                    } else {
                        // Zelfde vorm als mkBegroting in app.js; de begrotingstool vult de rest aan (normalize).
                        $seq = $this->whole('seq');
                        $seq['beg'] = (int) ($seq['beg'] ?? 0) + 1;
                        $this->setWhole('seq', $seq);
                        $nr = 'BEG-'.substr($this->today, 0, 4).'-'.str_pad((string) $seq['beg'], 4, '0', STR_PAD_LEFT);
                        $p['begroting'] = ['v' => 2, 'nr' => $nr, 'versie' => 1, 'status' => 'Concept', 'gewijzigd' => $this->today, 'rate' => 55, 'btw' => StateReader::btw($p), 'attachments' => [],
                            'meta' => ['project' => $p['naam'] ?? '', 'locatie' => trim(($p['adres'] ?? '').', '.($p['plaats'] ?? ''), ', '), 'nummer' => $p['id'], 'begroting' => 'Begroting 01 · '.($p['type'] ?? ''), 'opdrachtgever' => $client['naam'] ?? '', 'datum' => date('d-m-Y', strtotime($this->today)), 'auteur' => $this->s->myName(), 'bvo' => ''],
                            'scope' => ['docs' => [], 'incl' => [], 'excl' => []], 'chapters' => $chapters,
                            'staart' => [['id' => $this->id('s'), 'name' => 'Algemene kosten', 'pct' => 8], ['id' => $this->id('s'), 'name' => 'Winst en risico', 'pct' => 7]],
                            'options' => [], 'pay' => ['terms' => [], 'clause' => '', 'baseMode' => 'auto', 'base' => 0], 'notities' => ['prive' => '', 'vragen' => []]];
                        $p['phase'] = max((int) ($p['phase'] ?? 0), 2);
                        $text = 'Begroting '.$nr.' gemaakt door Nova ('.$actor.')';
                    }
                    array_unshift($p['activity'], ['d' => $this->today, 't' => $text.(($a['tekst'] ?? '') ? ': '.$a['tekst'] : ''), 'k' => 'vio']);

                    return $p;
                });
                break;
            case 'begroting_opnieuw':
                $this->update('projects/'.$pid, function (array $p) use ($a, $actor) {
                    // De oude begroting (en een conceptofferte) blijven bewaard; "Begroting maken" start daarna een nieuwe.
                    $nr = $p['begroting']['nr'] ?? '';
                    $p['begrotingArchief'] ??= [];
                    $p['begrotingArchief'][] = ['d' => $this->today, 'door' => $actor, 'reden' => (string) ($a['tekst'] ?? ''), 'begroting' => $p['begroting'], 'offerte' => $p['offerte'] ?? null];
                    $p['begroting'] = null;
                    $p['offerte'] = null;
                    $p['phase'] = 2;
                    $p['stapSinds'] = $this->today;
                    array_unshift($p['activity'], ['d' => $this->today, 't' => 'Begroting '.$nr.' eruit gehaald om opnieuw te maken'.(($a['tekst'] ?? '') ? ': '.$a['tekst'] : '').' ('.$actor.')', 'k' => 'or']);

                    return $p;
                });
                break;
            case 'aanvraag':
                $this->createLead($a, $actor);
                break;
            case 'lead':
                $this->createCrmLead($a);
                break;
            case 'klant':
                $this->createClient($a);
                break;
            case 'klant_bijwerken':
                $this->updateClient($a, $actor);
                break;
            case 'project_bijwerken':
                $this->updateProject($pid, $this->projectChanges($a), $actor);
                break;
            case 'project':
                $this->createProject($a, $actor);
                break;
            case 'factuur':
                foreach (array_values((array) $a['facturen']) as $i) {
                    $this->addInvoice($pid, $i, -1);
                    $note('Factuur '.self::number($i['nummer']).' van '.date('j-n-Y', strtotime($i['datum'])).' vastgelegd ('.$actor.')');
                }
                break;
            case 'kosten':
                $nr = self::number($a['nummer'] ?? '') ?: 'INK-'.strtoupper(substr(bin2hex(random_bytes(4)), 0, 6));
                $day = $a['datum'] ?? $this->today;
                // Zelfde vorm als "Kosten boeken" in het dossier (bgSave in app.js)
                $this->add('inkoop', ['nr' => $nr, 'lev' => $a['leverancier'], 'pid' => $pid, 'po' => '', 'datum' => $day, 'verval' => date('Y-m-d', strtotime($day.' +30 days')), 'bedrag' => round((float) $a['bedrag'], 2), 'status' => 'ontvangen',
                    'soort' => ['materiaal' => 'm', 'onderaanneming' => 'o', 'materieel' => 'e', 'overig' => 'v'][$a['kostensoort'] ?? 'materiaal'] ?? 'm', 'ch' => '', 'file' => $this->attachments[0]['naam'] ?? '', 'byBg' => true] + (isset($this->attachments[0]) ? ['url' => $this->attachments[0]['url']] : []), false);
                $note('Inkoopfactuur '.$nr.' van '.$a['leverancier'].' ('.StateReader::euro((float) $a['bedrag']).') toegevoegd ('.$actor.')', 'vio');
                break;
        }
    }

    /** De ingescande foto's bij de documenten van elk dossier waar het voorstel over ging (intern: de klant ziet deze categorie niet). */
    private function attach(array $actions): void
    {
        if (! $this->attachments) {
            return;
        }
        $pids = array_unique(array_filter([$this->lastProjectId, ...array_map(fn ($a) => strtoupper((string) ($a['project_id'] ?? '')), $actions)]));
        foreach ($pids as $pid) {
            $this->update('projects/'.$pid, function (array $p) {
                $p['docs'] = [...array_map(fn ($f) => ['naam' => $f['naam'], 'cat' => 'Ingescand', 'datum' => $this->today, 'url' => $f['url']], $this->attachments), ...array_values((array) ($p['docs'] ?? []))];

                return $p;
            });
        }
    }

    /** De ingevulde velden van een actie in de vorm van de regel. */
    private static function mapped(array $a, array $fields): array
    {
        $out = [];
        foreach ($fields as $from => $to) {
            if (isset($a[$from]) && $a[$from] !== '') {
                $out[$to] = $a[$from];
            }
        }

        return $out;
    }

    /** Gegevens op de klantkaart; bij een andere naam gaan zijn dossiers en open taken mee (klNaam in app.js doet hetzelfde). */
    private function updateClient(array $a, string $actor): void
    {
        $id = $this->lastClientId = (string) $a['klant_id'];
        $old = (string) ($this->s->client($id)['naam'] ?? '');
        $new = $this->clientChanges($a);
        $this->update('clients/'.$id, fn (array $c) => array_merge($c, $new));
        foreach (isset($new['naam']) ? $this->followingProjects($id, $old, $new['naam']) : [] as $pid => $name) {
            $this->updateProject($pid, ['naam' => $name], $actor);
        }
        // Wat een automation voor deze klant klaarzette en nog op akkoord wacht, noemt hem ook bij naam.
        foreach (isset($new['naam']) ? $this->s->list('autoQueue') : [] as $q) {
            if (isset($q['key']) && ($this->s->project($q['pid'] ?? null)['clientId'] ?? null) === $id && ($text = self::replaceName((string) ($q['t'] ?? ''), $old, $new['naam'])) !== ($q['t'] ?? '')) {
                $this->update('autoQueue/'.$q['key'], fn (array $row) => array_merge($row, ['t' => $text]));
            }
        }
    }

    /** Gegevens van een dossier; een andere naam gaat mee naar de begroting en de open taken (pdNaam in app.js doet hetzelfde). */
    private function updateProject(string $pid, array $new, string $actor): void
    {
        $old = (string) ($this->current('projects/'.$pid)['naam'] ?? '');
        $labels = ['naam' => 'naam', 'adres' => 'werkadres', 'plaats' => 'plaats', 'type' => 'soort werk', 'start' => 'start', 'eind' => 'oplevering', 'leider' => 'projectleider', 'btwPct' => 'btw-tarief'];
        $this->update('projects/'.$pid, function (array $p) use ($new, $old, $actor, $labels) {
            $p = array_merge($p, $new);
            if (isset($new['naam']) && isset($p['begroting']['meta'])) {
                $p['begroting']['meta']['project'] = $new['naam'];
            }
            if (isset($new['btwPct']) && ($p['begroting'] ?? null)) {
                $p['begroting']['btw'] = $new['btwPct'];
            }
            array_unshift($p['activity'], ['d' => $this->today, 't' => (isset($new['naam']) ? 'Dossiernaam gewijzigd van "'.$old.'" naar "'.$new['naam'].'"' : 'Dossiergegevens gewijzigd: '.implode(', ', array_map(fn ($k) => $labels[$k] ?? $k, array_keys($new)))).' ('.$actor.')', 'k' => 'blue']);

            return $p;
        });
        if (! isset($new['naam']) || $old === '') {
            return;
        }
        foreach ($this->s->list('tasks') as $t) {
            if (($t['pid'] ?? '') === $pid && ($t['status'] ?? '') !== 'afgerond' && str_contains((string) ($t['titel'] ?? ''), $old)) {
                $this->update('tasks/'.$t['id'], fn (array $task) => array_merge($task, ['titel' => str_replace($old, $new['naam'], (string) $task['titel'])]));
            }
        }
    }

    /** Een nieuwe klant op de klantenlijst; dezelfde naam in één voorstel is dezelfde klant. */
    private function createClient(array $a, array $extra = []): string
    {
        $key = mb_strtolower(trim((string) $a['naam']));
        if (isset($this->newClients[$key])) {
            return $this->lastClientId = $this->newClients[$key];
        }
        $zakelijk = ($a['soort'] ?? '') === 'Zakelijk';
        $numbers = array_map(fn ($c) => (int) preg_replace('/\D/', '', (string) ($c['nr'] ?? '')), $this->s->list('clients'));
        $id = $this->id('c');
        $this->add('clients', [...['id' => $id, 'naam' => trim((string) $a['naam']), 'soort' => $zakelijk ? 'Zakelijk' : 'Particulier', 'contact' => trim((string) $a['naam']), 'tel' => '', 'mail' => '', 'plaats' => (string) ($a['plaats'] ?? ''), 'bron' => (string) ($a['bron'] ?? ''),
            'nr' => 'K-'.(max([1000, ...$numbers]) + 1 + count($this->newClients)), 'betaal' => $zakelijk ? 30 : 14, 'herinnering' => true, 'token' => bin2hex(random_bytes(4))], ...$this->clientFields($a), ...$extra], false);

        return $this->lastClientId = $this->newClients[$key] = $id;
    }

    /**
     * Een project zonder aanvraagstraat (zie "Nieuw project" en "Klus aanmelden" in app.js). Is het werk al gedaan, dan staat het
     * meteen bij Klaar met `achteraf`: de automations maken er dan geen klantupdates, taken of facturen meer voor.
     */
    private function createProject(array $a, string $actor): void
    {
        $stage = $a['stand'];
        $done = $stage === 'klaar';
        $year = substr($this->today, 0, 4);
        $btw = $this->projectBtw($a);
        $sum = $this->projectAmount($a);
        $clientId = empty($a['klant_id']) ? $this->createClient($a) : (string) $a['klant_id'];
        $this->lastClientId = $clientId;
        $client = (array) $this->current('clients/'.$clientId);
        $by = (string) (($client['contact'] ?? '') ?: ($client['naam'] ?? ''));

        $seq = $this->whole('seq');
        $seq['pd'] = (int) ($seq['pd'] ?? 0) + 1;
        $pid = $this->lastProjectId = 'PD-'.$year.'-'.str_pad((string) $seq['pd'], 4, '0', STR_PAD_LEFT);

        $invoices = array_values((array) ($a['facturen'] ?? []));
        $total = array_sum(array_map(fn ($i) => (float) $i['bedrag'], $invoices));
        $klus = $stage !== 'begroting';
        $terms = match (true) {
            ! $klus => [['oms' => 'Bij opdracht', 'pct' => 40], ['oms' => 'Bij start uitvoering', 'pct' => 40], ['oms' => 'Bij oplevering', 'pct' => 20]],
            // Elke factuur is een termijn; wat er van de opdrachtsom overblijft, moet nog gefactureerd worden.
            $invoices && $sum > 0 => [...array_map(fn ($i) => ['oms' => ($i['omschrijving'] ?? '') ?: 'Factuur '.self::number($i['nummer']), 'pct' => round((float) $i['bedrag'] / $sum * 100, 4)], $invoices),
                ...($sum - $total > 0.01 ? [['oms' => 'Restant', 'pct' => round(($sum - $total) / $sum * 100, 4)]] : [])],
            default => [['oms' => 'Na uitvoering', 'pct' => 100]],
        };
        $end = $done ? $this->doneOn($a) : ($a['eind'] ?? $a['start'] ?? null);
        $start = $a['start'] ?? ($done ? $end : null);

        $offer = null;
        if ($klus) {
            $seq['ren'] = (int) ($seq['ren'] ?? 0) + 1;
            $agreed = min(array_filter([$a['start'] ?? null, ...array_column($invoices, 'datum'), $this->today]));
            $offer = ['nr' => 'REN-'.$year.'-'.str_pad((string) $seq['ren'], 4, '0', STR_PAD_LEFT), 'versie' => 1, 'status' => 'geaccepteerd', 'basis' => $sum, 'zonder' => true, 'klus' => true, 'accepted' => $agreed, 'signedBy' => $by]
                + (empty($a['referentie']) ? [] : ['ref' => (string) $a['referentie']]);
        }
        $this->setWhole('seq', $seq);

        $leader = ($a['eigenaar'] ?? '') ?: $this->firstWithRole('Projectleider', 'Directie', 'Superadmin');
        $types = self::types((string) ($a['soort_werk'] ?? ''));
        $name = $this->newProjectName($a);
        $this->add('projects', [
            'id' => $pid, 'naam' => $name, 'clientId' => $clientId, 'adres' => (string) ($a['adres'] ?? ''), 'plaats' => (string) (($a['plaats'] ?? '') ?: ($client['plaats'] ?? '')), 'type' => $types ? implode(', ', $types) : 'Renovatie',
            'phase' => self::STAGES[$stage], 'route' => $klus ? 'klus' : 'direct', 'leider' => $leader, 'progress' => $done ? 100 : 0, 'planned' => $done ? 100 : 0, 'kleur' => count($this->s->list('projects')) % 6, 'waarde' => $sum,
            'termijnen' => $terms, 'begroting' => null, 'offerte' => $offer, 'docs' => [], 'activity' => [['d' => $this->today, 't' => $done ? 'Afgerond project achteraf ingevoerd met Nova ('.$actor.')' : 'Project aangemaakt met Nova ('.$actor.')', 'k' => 'blue']],
            'bron' => (string) ($client['bron'] ?? ''), 'btwPct' => $btw, 'intake' => ['wensen' => (string) ($a['tekst'] ?? '')], 'kosten' => 0,
            'uren' => [], 'regieMat' => [], 'mw' => [], 'contract' => 'aangenomen', 'regieTarief' => 55, 'bouw' => ['gpi' => false, 'kantoor' => false, 'klus' => false, 'contact' => '', 'pakket' => null],
        ] + array_filter(['start' => $start, 'eind' => $end, 'achteraf' => $done ?: null]));

        foreach ($invoices as $i => $invoice) {
            $this->addInvoice($pid, $invoice, $i);
        }
        if ($stage === 'begroting' || $stage === 'voorbereiding') {
            $calc = $stage === 'begroting';
            $this->add('tasks', ['id' => $this->id('t'), 'titel' => ($calc ? 'Offerte maken: ' : 'Klus inplannen: ').$name, 'pid' => $pid, 'eig' => $calc ? $this->firstWithRole('Calculator', 'Directie', 'Superadmin') : $this->firstWithRole('Werkvoorbereider', 'Projectleider', 'Directie', 'Superadmin'),
                'dl' => date('Y-m-d', strtotime($this->today.($calc ? ' +2 days' : ' +1 day'))), 'status' => 'todo', 'prio' => 'hoog', 'oms' => trim('Project aangemaakt met Nova, zonder aanvraag. '.($a['tekst'] ?? '')), 'checklist' => []]);
        }
    }

    /** Een factuur die buiten het systeem al is gemaakt: het nummer blijft, de eigen reeks telt niet door en er gaat geen mail uit. */
    private function addInvoice(string $pid, array $i, int $term): void
    {
        $paid = ! empty($i['betaald']);
        $scan = $this->attachments[max(1, (int) ($i['foto'] ?? 1)) - 1] ?? null;
        $due = ($i['vervaldatum'] ?? '') ?: date('Y-m-d', strtotime($i['datum'].' +14 days'));
        $this->add('invoices', ['nr' => self::number($i['nummer']), 'pid' => $pid, 'termijn' => $term, 'oms' => ($i['omschrijving'] ?? '') ?: 'Factuur '.self::number($i['nummer']), 'bedrag' => round((float) $i['bedrag'], 2),
            'datum' => $i['datum'], 'verval' => $due, 'status' => $paid ? 'betaald' : 'verzonden', 'extern' => true]
            + ($paid && ! empty($i['betaald_op']) ? ['betaald' => $i['betaald_op']] : [])
            // tFix: de vervaldatum van het papier blijft staan; zonder datum zet de app er de betaaltermijn van de klant op
            + (empty($i['vervaldatum']) ? [] : ['tFix' => 1])
            + ($scan ? ['scan' => $scan] : []), false);
    }

    /** De eerste actieve medewerker met een van deze rollen (op volgorde), anders de gebruiker zelf; zoals whoRole() in app.js. */
    private function firstWithRole(string ...$roles): ?string
    {
        foreach ($roles as $role) {
            foreach ($this->s->list('emps') as $e) {
                if (($e['status'] ?? 'actief') !== 'gedeactiveerd' && Roles::is($e['sysrol'] ?? '', $role)) {
                    return $e['id'];
                }
            }
        }

        return $this->s->user->person_id;
    }

    /** @return list<string> "Badkamerrenovatie, Stucwerk" als lijst (zelfde vorm als wkList in app.js) */
    private static function types(string $value): array
    {
        return array_values(array_unique(array_filter(array_map('trim', explode(',', $value)), fn ($t) => $t !== '')));
    }

    /** De naam van een dossier: "Badkamerrenovatie" + "Familie de Boer" wordt "Badkamer de Boer" (wkKort in app.js). */
    private function projectName(string $types, string $client): string
    {
        $short = array_map(function (string $t): string {
            $l = trim((string) preg_replace('/\s*renovatie$/i', '', $t));

            return $l === '' || strcasecmp($l, 'Complete') === 0 ? 'Renovatie' : $l;
        }, self::types($types));
        $label = match (count($short)) {
            1 => $short[0],
            2 => $short[0].' en '.mb_strtolower($short[1]),
            default => 'Renovatie',
        };

        return trim($label.' '.preg_replace('/^Familie\s+/i', '', $client));
    }

    private function createLead(array $a, string $actor): void
    {
        $seq = $this->whole('seq');
        $seq['pd'] = (int) ($seq['pd'] ?? 0) + 1;
        $this->setWhole('seq', $seq);
        $year = substr($this->today, 0, 4);
        $pid = 'PD-'.$year.'-'.str_pad((string) $seq['pd'], 4, '0', STR_PAD_LEFT);
        $this->lastProjectId = $pid;

        $zakelijk = ($a['soort'] ?? '') === 'Zakelijk';
        // Een bestaande klant (klant_id) krijgt er een aanvraag bij; anders een nieuwe klant.
        $clientId = isset($a['klant_id']) && $this->s->client($a['klant_id']) ? $a['klant_id'] : null;
        // Standaardregel btw (zie btwRegel in app.js): een zakelijke opdrachtgever krijgt 0% (btw verlegd). Of een woning
        // ouder is dan 2 jaar (9% op stuc- en schilderwerk) is hier niet bekend; dat kiest iemand bij de intake.
        $btw = ($clientId ? ($this->s->client($clientId)['soort'] ?? '') === 'Zakelijk' : $zakelijk) ? 0 : 21;
        $clientId ??= $this->createClient($a);
        $this->lastClientId = $clientId;

        $sales = $this->firstWithRole('Sales', 'Directie', 'Superadmin');
        // Meer dan één soort werk kan: "Badkamerrenovatie, Stucwerk"
        $types = self::types((string) ($a['soort_werk'] ?? ''));
        $type = $types ? implode(', ', $types) : 'Renovatie';
        $this->add('projects', [
            'id' => $pid, 'naam' => $this->newProjectName(['soort_werk' => $type] + $a), 'clientId' => $clientId, 'adres' => $a['adres'] ?? '', 'plaats' => $a['plaats'] ?? '', 'type' => $type,
            'phase' => 0, 'leider' => $sales, 'progress' => 0, 'planned' => 0, 'kleur' => count($this->s->list('projects')) % 6, 'waarde' => (float) ($a['budget'] ?? 0),
            'termijnen' => [['oms' => 'Bij opdracht', 'pct' => 40], ['oms' => 'Bij start uitvoering', 'pct' => 40], ['oms' => 'Bij oplevering', 'pct' => 20]],
            'begroting' => null, 'offerte' => null, 'docs' => [], 'activity' => [['d' => $this->today, 't' => ($a['activiteit'] ?? 'Aanvraag aangemaakt door '.$actor), 'k' => 'blue']], 'bron' => $a['bron'] ?? 'Nova',
            'btwPct' => $btw,
            'intake' => array_filter(['wensen' => $a['tekst'] ?? '', 'budget' => isset($a['budget']) ? StateReader::euro((float) $a['budget']) : '', 'startWens' => $a['gewenste_start'] ?? null], fn ($v) => $v !== null) ?: ['wensen' => ''], 'kosten' => 0,
            'uren' => [], 'regieMat' => [], 'mw' => [], 'contract' => 'aangenomen', 'regieTarief' => 55, 'bouw' => ['gpi' => false, 'kantoor' => false, 'klus' => false, 'contact' => '', 'pakket' => null],
        ], true);
        $this->add('tasks', ['id' => $this->id('t'), 'titel' => 'Eerste contact opnemen', 'pid' => $pid, 'eig' => $sales, 'dl' => date('Y-m-d', strtotime($this->today.' +1 day')), 'status' => 'open', 'prio' => 'hoog', 'oms' => 'Aangemaakt bij de aanvraag.', 'checklist' => []]);
    }

    /** Een lead: een relatie in het CRM zonder dossier (zie "Leads (CRM)" in app.js). */
    private function createCrmLead(array $a): void
    {
        $me = $this->s->user->person_id;
        $id = $this->createClient($a, [
            'lead' => ['status' => 'nieuw', 'bron' => $a['bron'] ?? 'Nova', 'eig' => $a['eigenaar'] ?? $this->defaultOwner ?? $me, 'interesse' => $a['soort_werk'] ?? 'Nog onbekend', 'waarde' => (float) ($a['budget'] ?? 0), 'note' => (string) ($a['tekst'] ?? ''), 'd' => $this->today, 'door' => $me],
        ]);
        if (! empty($a['datum'])) {
            $this->put('leadNext/'.$id, ['type' => 'bellen', 'd' => $a['datum'], 't' => (string) ($a['tijd'] ?? ''), 'note' => '']);
        }
    }

    /* ---------- regels lezen en schrijven ---------- */

    private function id(string $prefix): string
    {
        return $prefix.substr(bin2hex(random_bytes(4)), 0, 7);
    }

    /** @var array<string, mixed> de oorspronkelijke vorm (objecten), zodat {} geen [] wordt */
    private array $shapes = [];

    private function current(string $path): mixed
    {
        if (array_key_exists($path, $this->cache)) {
            return $this->cache[$path];
        }
        $json = OsRow::query()->where('path', $path)->value('value');
        $this->shapes[$path] = $json === null ? null : json_decode($json, false);

        return $this->cache[$path] = $json === null ? null : json_decode($json, true);
    }

    private function put(string $path, mixed $value): void
    {
        $this->cache[$path] = $value;
        $shaped = isset($this->shapes[$path]) ? self::shape($value, $this->shapes[$path]) : $value;
        $this->changes[$path] = json_encode($shaped, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** Zet een gewijzigde waarde terug in de vorm van het origineel: wat een object was, blijft een object. */
    private static function shape(mixed $new, mixed $old): mixed
    {
        if ($old instanceof \stdClass && is_array($new)) {
            $out = new \stdClass;
            foreach ($new as $key => $value) {
                $out->{$key} = property_exists($old, (string) $key) ? self::shape($value, $old->{$key}) : $value;
            }

            return $out;
        }
        if (is_array($old) && is_array($new) && array_is_list($new)) {
            return array_map(fn ($value, $i) => array_key_exists($i, $old) ? self::shape($value, $old[$i]) : $value, $new, array_keys($new));
        }

        return $new;
    }

    private function add(string $collection, array $item, bool $front = true): void
    {
        $key = (string) ($item['id'] ?? $item['nr'] ?? $item['_k'] ?? '');
        if ($key === '') {
            $item['_k'] = $key = 'k'.bin2hex(random_bytes(4));
        }
        $this->put($collection.'/'.$key, $item);
        $order = (array) ($this->current($collection.'/#order') ?? []);
        $front ? array_unshift($order, $key) : $order[] = $key;
        $this->put($collection.'/#order', array_values(array_unique($order)));
    }

    private function update(string $path, callable $change): void
    {
        $value = $this->current($path);
        if (is_array($value)) {
            $value += ['activity' => []];
            if (! str_starts_with($path, 'projects/')) {
                unset($value['activity']);
            }
            $this->put($path, $change($value));
        }
    }

    private function updateMap(string $collection, string $key, callable $change): void
    {
        $this->put($collection.'/'.$key, $change((array) ($this->current($collection.'/'.$key) ?? [])));
    }

    private function whole(string $key): array
    {
        return (array) ($this->current($key) ?? []);
    }

    private function setWhole(string $key, array $value): void
    {
        $this->put($key, $value);
    }
}
