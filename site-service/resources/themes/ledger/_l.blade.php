{{-- 客户 logo：l_it 条目；客户开了「显示客户 logo」才出 --}}
@if(!empty($props['show_logo']) && $h->img($l_it['logo'] ?? null))<span class="lg">@include('themes::_kit._img', ['k_src' => $l_it['logo'], 'k_alt' => $l_it['client'] ?? '', 'k_sizes' => '120px'])</span>@endif
