{{-- 数据亮点 · 横排数字 --}}
@php($__list = array_slice($props['items'] ?? [], 0, 6))
<section @class(['s-stats', 'v-inline', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    @include('sections::_shared.title', ['t_title' => $props['title'] ?? '', 't_sub' => $props['subtitle'] ?? '', 't_intro' => ''])
    <ul class="s-stats-row" style="--n:{{ max(1, count($__list)) }}">
      @foreach($__list as $__it)
        <li><b>{{ $__it['value'] ?? '' }}@if(($__it['unit'] ?? '') !== '')<sup>{{ $__it['unit'] }}</sup>@endif</b><span>{{ $__it['label'] ?? '' }}</span></li>
      @endforeach
    </ul>
  </div>
</section>
