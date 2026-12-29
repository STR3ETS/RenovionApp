{{-- De facturatiebon als pdf (App\Os\SlipPdf), gelijk aan docFbon in app.js en huisstijl.css. dompdf kent geen flex of grid, daarom tabellen. --}}
<!DOCTYPE html>
<html lang="nl">
<head>
<meta charset="utf-8">
<title>Facturatiebon {{ $nr }}</title>
<style>
@page{margin:44px 62px 112px 62px}
*{box-sizing:border-box}
body{margin:0;font-family:"Plus Jakarta Sans","DejaVu Sans",sans-serif;font-size:12px;line-height:1.08;word-spacing:.7px;color:#1B2536}
table{border-collapse:collapse;width:100%}
td,th{padding:0;vertical-align:top;text-align:left;font-weight:normal}
p{margin:0}
.r{text-align:right}
.v{font-weight:bold;color:#111A2B}
.hoek{position:absolute;left:-62px;top:-44px;width:245px;height:245px}
.kop{padding-top:{{ $dicht ? 48 : 83 }}px;text-align:right}
.logo{width:310px;margin-left:auto}
.slogan{font-size:10.2px;font-weight:bold;letter-spacing:{{ $spatie }}px;color:{{ $o['donker'] }};text-align:left;white-space:nowrap;padding-left:31px;line-height:1;margin-top:7px;word-spacing:0}
.aan{margin-top:27px;font-size:12.5px;color:#2A3447}
.aan b{display:block;font-size:13.5px;color:#111A2B;margin-bottom:2px}
.aan .m{font-size:11px;margin-top:6px}
.titel{margin-top:{{ $dicht ? 27 : 41 }}px}
.titel h1{margin:0;font-size:19px;line-height:1;color:#111A2B;text-transform:uppercase}
.titel td{vertical-align:bottom}
.titel .r{font-size:13.5px}
.meta{margin-top:12px}
.meta .van{font-size:11.5px;color:#2A3447;width:200px;text-align:right}
.lijst td{padding-bottom:5px}
.lijst .l{width:142px;padding-right:10px}
.kv{border-top:1px solid #D9DEE6;margin-top:{{ $dicht ? 14 : 20 }}px;padding-top:{{ $dicht ? 11 : 15 }}px}
.kv .l{width:168px}
.kv .lijst td{padding-bottom:{{ $dicht ? 3 : 8 }}px}
.tekst{margin-top:{{ $dicht ? 14 : 20 }}px}
.tekst p{margin-bottom:6px}
.regels{margin-top:16px}
.regels th{background:#EEF0F3;font-size:12.5px;font-weight:bold;color:#111A2B;padding:{{ $dicht ? 8 : 10 }}px 14px}
.regels td{padding:{{ $dicht ? 9 : 14 }}px 14px;border-bottom:1px solid #D9DEE6}
.regels tr{page-break-inside:avoid}
.regels .r{white-space:nowrap}
.regels .n{color:#2A3447}
.regels .s{font-size:11px;color:#6B7586;margin-top:4px}
.tot{margin-top:20px;page-break-inside:avoid}
.tot table{width:290px;margin-left:auto}
.tot td{background:#EEF0F3;font-weight:bold;color:#111A2B;font-size:12.5px;padding:9px 14px;text-align:right;white-space:nowrap}
.stand{margin-top:18px;width:300px;page-break-inside:avoid}
.stand td{padding-bottom:4px;color:#6B7586}
.stand .r{color:#1B2536;white-space:nowrap}
.stand .nu td{font-weight:bold;color:#111A2B}
.opm{margin-top:20px}
.noot{margin-top:{{ $dicht ? 14 : 20 }}px;font-size:10.5px;color:#2A3447}
.voet{position:fixed;left:0;right:0;bottom:-72px;border-top:1px solid #D9DEE6;padding-top:10px;font-size:10px;line-height:1.2;color:#6B7586}
.voet td{vertical-align:bottom}
.voet b{font-size:11px;color:#111A2B}
.voet i{font-style:normal;color:#B4BBC7}
</style>
</head>
<body>
<div class="voet"><table><tr>
<td><b>{{ $o['naam'] }}</b>@foreach ($voet as $rij)<br>@foreach ($rij as $x)@if (! $loop->first)<i>&nbsp;&nbsp;|&nbsp;&nbsp;</i>@endif{{ $x }}@endforeach
@endforeach</td>
<td class="r">{!! implode('<br>', array_map('e', $voetRechts)) !!}</td>
</tr></table></div>
<img class="hoek" src="{{ $hoek }}" alt="">
<div class="kop">
@if ($logo['eigen'])
<img src="{{ $logo['src'] }}" alt="{{ $o['naam'] }}" style="max-width:310px;max-height:110px">
@else
<div class="logo"><img src="{{ $logo['src'] }}" alt="{{ $o['naam'] }}" style="width:310px;height:67.6px;display:block">@if ($slogan !== '')<div class="slogan">{{ $slogan }}</div>@endif</div>
@endif
</div>
<div class="aan"><b>{{ $aan['naam'] }}</b>
@foreach (array_filter([$aan['tav'] ? 'T.a.v. '.$aan['tav'] : '', $aan['adres'], $aan['pc']]) as $rij)
<div>{{ $rij }}</div>
@endforeach
@if ($aan['mail'])
<div class="m">{{ $aan['mail'] }}</div>
@endif
</div>
<table class="titel"><tr><td><h1>Facturatiebon</h1></td><td class="r v">{{ $o['naam'] }}</td></tr></table>
<table class="meta"><tr><td><table class="lijst">
@foreach (['Facturatiebonnummer' => $nr, 'Datum' => $datum, 'Betreft' => $oms] as $l => $v)
@if ($v !== '')
<tr><td class="l v">{{ $l }}:</td><td>{{ $v }}</td></tr>
@endif
@endforeach
</table></td><td class="van">{{ $o['adres'] }}<br>{{ $o['pc'] }}</td></tr></table>
<div class="kv"><table class="lijst">
@foreach ($kv as $k)
<tr><td class="l v">{{ $k['l'] }}</td><td>{{ $k['v'] }}</td></tr>
@endforeach
</table></div>
@if ($tekst)
<div class="tekst">
@foreach ($tekst as $p)
<p>{{ $p }}</p>
@endforeach
</div>
@endif
<table class="regels"><thead><tr><th>Omschrijving</th>@if ($metAantal)<th class="r">Aantal</th><th class="r">Prijs</th>@endif<th class="r">Bedrag</th></tr></thead><tbody>
@foreach ($regels as $r)
<tr><td><div class="v">{{ $r['oms'] }}</div>@if ($r['sub'] !== '')<div class="s">{!! nl2br(e($r['sub'])) !!}</div>@endif</td>@if ($metAantal)<td class="r n">{{ $r['aantal'] }}</td><td class="r n">{{ $r['prijs'] }}</td>@endif<td class="r v">{{ $r['bedrag'] }}</td></tr>
@endforeach
</tbody></table>
<div class="tot"><table><tr><td>Totaal excl. btw</td><td>{{ $totaal }}</td></tr></table></div>
<table class="stand">
@foreach ($cijfers as $l => $v)
<tr @class(['nu' => $l === 'Nu te factureren'])><td>{{ $l }}</td><td class="r">{{ $v }}</td></tr>
@endforeach
</table>
@if ($nootje !== '')
<div class="opm"><p class="v">Opmerkingen</p><p>{!! nl2br(e($nootje)) !!}</p></div>
@endif
<p class="noot">@if ($vervangt !== ''){{ $vervangt }}<br>@endif Op onze overeenkomsten zijn onze algemene voorwaarden van toepassing.</p>
</body>
</html>
