{{-- 窗景 · 数据：细长的数字连成一行话 --}}
@php $__list = array_slice($props['items'] ?? [], 0, 6); @endphp
<section class="aw-line">
  <div class="wrap">
    @if(($props['title'] ?? '') !== '')<h2 data-rv>{{ $props['title'] }}</h2>@endif
    @if(($props['subtitle'] ?? '') !== '')<p class="sb">{{ $props['subtitle'] }}</p>@endif
    <ul>
      @foreach($__list as $__it)
        <li data-rv><b><span data-count>{{ $__it['value'] ?? '' }}</span></b><span>@if(($__it['unit'] ?? '') !== '')<em>{{ $__it['unit'] }}</em>@endif{{ $__it['label'] ?? '' }}</span></li>
      @endforeach
    </ul>
  </div>
</section>
