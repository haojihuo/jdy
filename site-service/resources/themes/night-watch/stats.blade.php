{{-- 守夜 · 数据：一整条玻璃面板 --}}
@php $__list = array_slice($props['items'] ?? [], 0, 6); @endphp
<section class="nw-stats">
  <div class="wrap">
    @if(($props['title'] ?? '') !== '')<h2 data-rv>{{ $props['title'] }}</h2>@endif
    <ul>
      @foreach($__list as $__it)
        <li data-rv>@if(($__it['icon'] ?? '') !== '')@include('sections::_shared.icon', ['ic_name' => $__it['icon']])@endif<b><span data-count>{{ $__it['value'] ?? '' }}</span>@if(($__it['unit'] ?? '') !== '')<sup>{{ $__it['unit'] }}</sup>@endif</b><span>{{ $__it['label'] ?? '' }}</span></li>
      @endforeach
    </ul>
  </div>
</section>
