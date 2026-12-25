{{-- 带链接的标题：a_it 条目、a_k 标题字段 --}}
@php $__au = $h->url($a_it['url'] ?? ($a_it['link'] ?? null)); @endphp
@if($__au)<a href="{{ $__au }}" @if($h->isExternal($__au)) target="_blank" rel="noopener" @endif>{{ $a_it[$a_k] ?? '' }}</a>@else{{ $a_it[$a_k] ?? '' }}@endif
