{{-- 钢脊 · 数据：左边一句话，右边大数字 --}}
@php $__list = array_slice($props['items'] ?? [], 0, 6); @endphp
<section class="sr-stats">
  <div class="wrap">
    @if(($props['title'] ?? '') !== '' || ($props['subtitle'] ?? '') !== '')
    <div class="hd" data-rv>@if(($props['title'] ?? '') !== '')<h2>{{ $props['title'] }}</h2>@endif @if(($props['subtitle'] ?? '') !== '')<p>{{ $props['subtitle'] }}</p>@endif</div>
    @endif
    <ul>
      @foreach($__list as $__it)
        <li data-rv><b><span data-count>{{ $__it['value'] ?? '' }}</span>@if(($__it['unit'] ?? '') !== '')<sup>{{ $__it['unit'] }}</sup>@endif</b><span>{{ $__it['label'] ?? '' }}</span></li>
      @endforeach
    </ul>
  </div>
</section>
