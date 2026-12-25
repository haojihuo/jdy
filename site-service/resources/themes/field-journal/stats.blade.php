{{-- 田野志 · 数据：一行细线分开的宋体数字 --}}
@php $__list = array_slice($props['items'] ?? [], 0, 6); @endphp
<section class="fj-stats">
  <div class="wrap">
    @if(($props['title'] ?? '') !== '')<h2 data-rv>{{ $props['title'] }}</h2>@endif
    <ul>
      @foreach($__list as $__it)
        <li data-rv><b><span data-count>{{ $__it['value'] ?? '' }}</span>@if(($__it['unit'] ?? '') !== '')<sup>{{ $__it['unit'] }}</sup>@endif</b><span>{{ $__it['label'] ?? '' }}</span></li>
      @endforeach
    </ul>
  </div>
</section>
