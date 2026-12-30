<?php

namespace App\Os;

use App\Models\OsFile;
use App\Models\OsRow;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Een facturatiebon als pdf, voor de bijlage bij de mail aan de onderaannemer
 * (28 december 2026). De server heeft geen browser, dus dompdf maakt hem, op
 * hetzelfde briefpapier als het scherm: `docFbon` in app.js en `HS.doc` in
 * huisstijl.js. Verandert daar iets, pas dan ook pdf/facturatiebon.blade.php aan.
 */
final class SlipPdf
{
    /** De bedrijfsgegevens als er niets is ingevuld (gelijk aan STD in huisstijl.js). */
    private const HOUSE = [
        'naam' => 'Renovion Groep BV', 'slogan' => 'Uw bouwproject, onze zorg.',
        'adres' => 'Mercatorweg 28', 'pc' => '6827 DC Arnhem', 'tel' => '+31 6 395 353 00', 'mail' => 'info@renoviongroep.nl', 'inkoop' => 'inkoop@renoviongroep.nl', 'web' => '',
        'kvk' => '95384782', 'btw' => '', 'iban' => '', 'accent' => '#F26A1B', 'donker' => '#0D1A2E', 'logo' => '',
    ];

    private const MONTHS = ['januari', 'februari', 'maart', 'april', 'mei', 'juni', 'juli', 'augustus', 'september', 'oktober', 'november', 'december'];

    private const FONT = 'Plus Jakarta Sans';

    /** De verstuurde bon met dit nummer als pdf. Een concept gaat nooit de deur uit. */
    public static function forNumber(string $nr): string
    {
        $slip = preg_match('/^FB-\d{4}-\d{4,}$/', $nr)
            ? json_decode((string) OsRow::query()->where('path', 'fbons/'.$nr)->value('value'), true)
            : null;
        if (! is_array($slip) || ($slip['status'] ?? '') !== 'verzonden') {
            throw new RuntimeException("Facturatiebon {$nr} bestaat niet of is nog een concept.");
        }

        return self::render($slip);
    }

    /** @param  array<string, mixed>  $slip */
    public static function render(array $slip): string
    {
        $prefs = json_decode((string) OsRow::query()->where('path', 'prefs')->value('value'), true);
        $house = self::house(is_array($prefs['huis'] ?? null) ? $prefs['huis'] : []);

        $dir = storage_path('framework/cache/pdf');
        File::ensureDirectoryExists($dir);
        $options = new Options;
        $options->setFontDir($dir);
        $options->setFontCache($dir);
        $options->setTempDir($dir);
        $options->setChroot([resource_path()]);
        $options->setIsRemoteEnabled(false);
        $options->setIsPhpEnabled(false);
        $options->setIsFontSubsettingEnabled(true);
        $options->setDefaultFont('DejaVu Sans');

        $pdf = new Dompdf($options);
        $pdf->setPaper('A4');
        $fonts = $pdf->getFontMetrics();
        foreach (['normal' => '400', 'bold' => '700'] as $weight => $file) {
            $fonts->registerFont(['family' => self::FONT, 'weight' => $weight, 'style' => 'normal'], resource_path("fonts/PlusJakartaSans-{$file}.ttf"));
        }

        // De slogan loopt onder het logo even breed uit als het logo zelf (504 van de 578 eenheden, op 310 pixels).
        $slogan = mb_strtoupper($house['slogan']);
        $length = mb_strlen($slogan);
        $spacing = 1.6;
        if ($length > 16 && $length < 44) {
            $width = $fonts->getTextWidth($slogan, $fonts->getFont(self::FONT, 'bold'), 10.2);
            $spacing = max(0, (310 * 504 / 578 - $width) / ($length - 1));
        }

        $pdf->loadHtml(view('pdf.facturatiebon', self::data($slip, $house) + [
            'o' => $house, 'logo' => self::logo($house), 'hoek' => self::corner($house), 'slogan' => $slogan, 'spatie' => round($spacing, 3),
        ])->render(), 'UTF-8');
        $pdf->render();
        $pdf->addInfo('Title', 'Facturatiebon '.($slip['nr'] ?? ''));
        $pdf->addInfo('Author', $house['naam']);

        return (string) $pdf->output();
    }

    /**
     * Wat er op de bon staat, dezelfde regels als `docFbon` en `fbCijfers`: een verstuurde bon houdt de cijfers van het moment van versturen (`vast`).
     *
     * @param  array<string, mixed>  $slip
     * @param  array<string, string>  $house
     * @return array<string, mixed>
     */
    private static function data(array $slip, array $house): array
    {
        $s = fn (mixed $v): string => is_scalar($v) ? trim((string) $v) : '';
        $aan = array_map($s, is_array($slip['aan'] ?? null) ? $slip['aan'] : []) + ['naam' => '', 'tav' => '', 'adres' => '', 'pc' => '', 'mail' => '', 'kvk' => '', 'btw' => ''];
        $vast = is_array($slip['vast'] ?? null) ? $slip['vast'] : [];
        $list = fn (string $key): array => array_values(array_filter(is_array($slip[$key] ?? null) ? $slip[$key] : [], 'is_array'));

        $nu = (float) ($slip['bedrag'] ?? 0);
        $reeds = (float) ($slip['reeds'] ?? $vast['reeds'] ?? 0);
        $totaal = (float) ($slip['totaal'] ?? $vast['totaal'] ?? $reeds + $nu);

        $regels = array_map(function (array $r) use ($s): array {
            $bedrag = (float) ($r['bedrag'] ?? 0);
            $aantal = (float) ($r['aantal'] ?? 0);

            return ['oms' => $s($r['oms'] ?? ''), 'sub' => $s($r['sub'] ?? ''), 'bedrag' => self::euro($bedrag),
                'aantal' => $aantal ? trim(self::count($aantal).' '.$s($r['eenheid'] ?? '')) : '', 'prijs' => $aantal ? self::euro($bedrag / $aantal) : ''];
        }, $list('regels'));
        $kv = array_values(array_filter(array_map(fn (array $k) => ['l' => $s($k['l'] ?? ''), 'v' => $s($k['v'] ?? '')], $list('kv')), fn (array $k) => $k['v'] !== ''));

        $versie = (int) ($slip['versie'] ?? 1);
        $corr = $list('corr');
        $vorige = $corr ? (string) (end($corr)['was']['d'] ?? '') : '';
        $tekst = $s($slip['tekst'] ?? '') ?: $s($vast['tekst'] ?? '');

        return [
            'aan' => $aan, 'regels' => $regels, 'kv' => $kv, 'dicht' => count($kv) + count($regels) > 4,
            'metAantal' => (bool) array_filter($regels, fn (array $r) => $r['aantal'] !== ''),
            'nr' => $s($slip['nr'] ?? ''), 'datum' => self::date($s($slip['d'] ?? '')), 'oms' => $s($slip['oms'] ?? ''),
            'tekst' => array_values(array_filter(array_map('trim', explode("\n", $tekst)), fn (string $x) => $x !== '')),
            // De regel over de voorwaarden staat er altijd al onder; van een gescande bon komt hij soms ook als opmerking mee.
            'nootje' => preg_match('/^op (al )?onze overeenkomsten zijn onze algemene voorwaarden van toepassing\.?$/i', $s($slip['noot'] ?? '')) ? '' : $s($slip['noot'] ?? ''),
            'cijfers' => ['Totale opdracht' => self::euro($totaal), 'Reeds gefactureerd' => self::euro($reeds), 'Nu te factureren' => self::euro($nu), 'Nog te factureren' => self::euro($totaal - $reeds - $nu)],
            'totaal' => self::euro($nu),
            'vervangt' => $versie > 1 && $vorige !== '' ? "Gecorrigeerde facturatiebon (versie {$versie}). Deze vervangt ".$s($slip['nr'] ?? '').' van '.self::date($vorige).'.' : '',
            'voet' => [
                array_values(array_filter([implode(', ', array_filter([$house['adres'], $house['pc']])), $house['kvk'] ? 'KvK '.$house['kvk'] : '', $house['btw'] ? 'Btw '.$house['btw'] : ''])),
                array_values(array_filter([$house['inkoop'] ?: $house['mail'], $house['web'], $house['tel']])),
            ],
            'voetRechts' => array_values(array_filter([
                $house['iban'] ? 'IBAN '.$house['iban'] : '',
                $aan['kvk'] || $aan['btw'] ? $aan['naam'].': '.implode(' | ', array_filter([$aan['kvk'] ? 'KvK '.$aan['kvk'] : '', $aan['btw'] ? 'Btw '.$aan['btw'] : ''])) : '',
            ])),
        ];
    }

    /**
     * @param  array<string, mixed>  $set  de velden uit Documenten > Huisstijl
     * @return array<string, string>
     */
    private static function house(array $set): array
    {
        $house = self::HOUSE;
        foreach (array_keys($house) as $key) {
            if (is_string($set[$key] ?? null)) {
                $house[$key] = trim($set[$key]);
            }
        }
        $house['naam'] = $house['naam'] ?: self::HOUSE['naam'];
        foreach (['accent', 'donker'] as $key) {
            if (! preg_match('/^#[0-9a-f]{6}$/i', $house[$key])) {
                $house[$key] = self::HOUSE[$key];
            }
        }

        return $house;
    }

    /**
     * Het logo als afbeelding: dat uit de Huisstijl, anders het logo van Renovion Groep in de gekozen kleuren.
     *
     * @param  array<string, string>  $house
     * @return array{src: string, eigen: bool}
     */
    private static function logo(array $house): array
    {
        $own = self::image($house['logo']);
        if ($own) {
            return ['src' => $own, 'eigen' => true];
        }
        $svg = str_replace(['#ACCENT', '#DONKER'], [$house['accent'], $house['donker']], (string) file_get_contents(resource_path('pdf/logo.svg')));

        return ['src' => 'data:image/svg+xml;base64,'.base64_encode($svg), 'eigen' => false];
    }

    /** Een afbeelding uit de staat (data-URL of een bestand uit de privé-opslag) die in de pdf kan. */
    private static function image(string $url): ?string
    {
        $types = 'image/(?:png|jpeg|gif|webp|svg\+xml)';
        if (preg_match('#^data:'.$types.';base64,#i', $url)) {
            return $url;
        }
        $file = preg_match('#^/os/bestanden/([0-9a-f-]{36})$#i', $url, $m) ? OsFile::query()->find($m[1]) : null;

        return $file && preg_match('#^'.$types.'$#i', (string) $file->mime) && Storage::disk('local')->exists($file->disk_path)
            ? 'data:'.$file->mime.';base64,'.base64_encode((string) Storage::disk('local')->get($file->disk_path))
            : null;
    }

    /**
     * De hoek linksboven (gelijk aan `hoek()` in huisstijl.js).
     *
     * @param  array<string, string>  $house
     */
    private static function corner(array $house): string
    {
        $dots = '';
        for ($r = 0; $r < 10; $r++) {
            for ($c = 0; $c < 5; $c++) {
                $dots .= '<circle cx="'.(178 + $c * 11).'" cy="'.(52 + $r * 13).'" r="1.15" fill="#8E97A6"/>';
            }
        }

        return 'data:image/svg+xml;base64,'.base64_encode('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 245 245" width="245" height="245">'
            .'<polygon points="0,0 186,0 0,212" fill="'.$house['donker'].'"/><polygon points="186,0 214,0 0,244 0,212" fill="'.$house['accent'].'"/>'.$dots.'</svg>');
    }

    private static function euro(float $n): string
    {
        return '€ '.number_format(round($n, 2) + 0.0, 2, ',', '.');
    }

    private static function count(float $n): string
    {
        return str_replace('.', ',', (string) round($n, 4));
    }

    private static function date(string $iso): string
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $iso, $m) ? (int) $m[3].' '.self::MONTHS[max(1, min(12, (int) $m[2])) - 1].' '.$m[1] : $iso;
    }
}
