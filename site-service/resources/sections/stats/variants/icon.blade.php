{{-- 数据亮点 · 带图标 --}}
@php($__list = array_slice($props['items'] ?? [], 0, 6))
<section @class(['s-stats', 'v-icon', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    @include('sections::_shared.title', ['t_title' => $props['title'] ?? '', 't_sub' => $props['subtitle'] ?? '', 't_intro' => ''])
    <ul class="s-stats-row" style="--n:{{ max(1, count($__list)) }}">
      @foreach($__list as $__it)
        <li>
          <i class="s-stats-ic">@include('sections::_shared.icon', ['ic_name' => $__it['icon'] ?? 'chart'])</i>
          <div><b>{{ $__it['value'] ?? '' }}@if(($__it['unit'] ?? '') !== '')<sup>{{ $__it['unit'] }}</sup>@endif</b><span>{{ $__it['label'] ?? '' }}</span></div>
        </li>
      @endforeach
    </ul>
  </div>
</section>
