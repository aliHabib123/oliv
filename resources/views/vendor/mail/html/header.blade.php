@props(['url'])
{{-- Card 6.9: a PNG (2x for retina) by absolute URL, as Gmail shows neither SVG nor relative paths; the alt text stands in when images are off. --}}
<tr>
<td class="header">
<a href="{{ $url }}" style="display: inline-block;">
<img src="{{ rtrim((string) config('app.url'), '/') }}/img/yottocode-logo-2x.png" width="212" height="32" alt="YottoCode" style="display: block; width: 212px; height: 32px; border: 0;">
</a>
</td>
</tr>
