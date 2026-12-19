@php
    $u = $c['vorm'] !== 'je';
    $tel = preg_replace('/[^0-9+]/', '', $h['tel']);
@endphp
<!DOCTYPE html>
<html lang="nl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="color-scheme" content="light">
<title>{{ $onderwerp }}</title>
</head>
<body style="margin:0;padding:0;background:#F3F5F8;font-family:'Segoe UI',Helvetica,Arial,sans-serif;color:#17233A;-webkit-text-size-adjust:100%">
<div style="display:none;max-height:0;overflow:hidden;opacity:0">{{ \Illuminate\Support\Str::limit($c['tekst'][0] ?? $c['kop'], 120) }}</div>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#F3F5F8">
<tr><td align="center" style="padding:24px 12px">
  <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:560px;background:#FFFFFF;border-radius:14px;overflow:hidden;border:1px solid #E3E8EF">
    <tr><td style="background:#0D1A2E;padding:22px 28px">
      <span style="font-size:24px;font-weight:600;color:#FFFFFF;letter-spacing:.01em">Renovion</span><span style="font-size:24px;font-weight:700;color:#F26A1B"> Groep</span>
    </td></tr>
    <tr><td style="padding:30px 28px 8px">
@if ($c['kop'] !== '')
      <h1 style="margin:0 0 16px;font-size:21px;line-height:1.3;font-weight:600;color:#0D1A2E">{{ $c['kop'] }}</h1>
@endif
@if ($c['aanhef'] !== '')
      <p style="margin:0 0 14px;font-size:15px;line-height:1.6">{{ $c['aanhef'] }}</p>
@endif
@foreach ($c['tekst'] as $alinea)
      <p style="margin:0 0 14px;font-size:15px;line-height:1.6">{!! nl2br(e($alinea)) !!}</p>
@endforeach
@if ($c['knop'])
      <table role="presentation" cellpadding="0" cellspacing="0" style="margin:8px 0 22px"><tr><td style="border-radius:10px;background:#F26A1B">
        <a href="{{ $c['knop']['url'] }}" style="display:inline-block;padding:14px 26px;font-size:15px;font-weight:600;color:#FFFFFF;text-decoration:none;border-radius:10px">{{ $c['knop']['label'] }}</a>
      </td></tr></table>
      <p style="margin:0 0 6px;font-size:12.5px;line-height:1.6;color:#6B7890">{{ $u ? 'Werkt de knop niet? Kopieer dan deze link naar uw browser:' : 'Werkt de knop niet? Kopieer dan deze link naar je browser:' }}</p>
      <p style="margin:0 0 18px;font-size:12px;line-height:1.5;color:#6B7890;word-break:break-all">{{ $c['knop']['url'] }}</p>
@endif
@if ($c['groet'])
      <p style="margin:4px 0 22px;font-size:15px;line-height:1.6">{!! implode('<br>', array_map('e', $c['groet'])) !!}</p>
@else
      <div style="height:8px"></div>
@endif
    </td></tr>
    <tr><td style="padding:18px 28px 24px;border-top:1px solid #E3E8EF">
      <p style="margin:0 0 6px;font-size:13px;line-height:1.6;color:#4A5873">{{ $u ? 'Heeft u vragen? Bel' : 'Vragen? Bel' }} <a href="tel:{{ $tel }}" style="color:#C2500C">{{ $h['tel'] }}</a> of mail <a href="mailto:{{ $h['mail'] }}" style="color:#C2500C">{{ $h['mail'] }}</a>.</p>
      <p style="margin:0;font-size:12px;line-height:1.6;color:#6B7890">{{ $h['naam'] }}{{ $h['adres'] !== '' ? ', '.$h['adres'] : '' }}.{{ $h['kvk'] !== '' ? ' KvK '.$h['kvk'].'.' : '' }}</p>
    </td></tr>
  </table>
</td></tr>
</table>
</body>
</html>
