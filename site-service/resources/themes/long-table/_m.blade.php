{{-- 条目下的「查看详情」：a_it 条目 --}}
@php $__mu = $h->url($a_it['url'] ?? ($a_it['link'] ?? null)); $__mt = (string) ($props['link_text'] ?? ''); @endphp
@if($__mu && $__mt !== '')<a class="mr" href="{{ $__mu }}" @if($h->isExternal($__mu)) target="_blank" rel="noopener" @endif>{{ $__mt }}</a>@endif
