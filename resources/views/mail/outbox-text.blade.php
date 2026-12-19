@if ($c['kop'] !== ''){{ $c['kop'] }}

@endif
@if ($c['aanhef'] !== ''){{ $c['aanhef'] }}

@endif
@foreach ($c['tekst'] as $alinea){{ $alinea }}

@endforeach
@if ($c['knop']){{ $c['knop']['label'] }}: {{ $c['knop']['url'] }}

@endif
@if ($c['groet']){{ implode("\n", $c['groet']) }}

@endif
--
{{ $h['naam'] }}{{ $h['adres'] !== '' ? ', '.$h['adres'] : '' }}{{ $h['kvk'] !== '' ? ', KvK '.$h['kvk'] : '' }}
{{ $h['tel'] }} · {{ $h['mail'] }}
