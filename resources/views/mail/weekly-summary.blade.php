@php($md = fn (string $text) => \YSiteKit\WeeklySummary\WeeklySummary::markdown($text))
<x-mail::message>
# {{ $md($title) }}

{{ $md($intro) }}

@foreach ($sections as $section)
## {{ $md($section->title) }}

@foreach ($section->lines as $line)
- {{ $md($line) }}
@endforeach
@if ($section->link)

[{{ $md($section->linkLabel ?? $section->link) }}]({{ $section->link }})
@endif

@endforeach
<x-mail::subcopy>
{{ $md($footer) }}
</x-mail::subcopy>
</x-mail::message>
