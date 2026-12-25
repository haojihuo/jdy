{{-- 客户 logo：a_it 条目，后台勾了「显示客户 logo」才有 --}}
@php $__gl = !empty($props['show_logo']) ? $h->img($a_it['logo'] ?? null) : null; @endphp
@if($__gl)<img class="lg" src="{{ $__gl['src'] }}" alt="{{ $a_it['client'] ?? '' }}" loading="lazy">@endif
