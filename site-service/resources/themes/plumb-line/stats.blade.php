{{-- 准绳 · 数据：每个数字是一条标高线 --}}
@php $__list = array_slice($props['items'] ?? [], 0, 6); @endphp
<section class="pl-stats s-pad">
  <div class="wrap">
    @if(($props['title'] ?? '') !== '' || ($props['subtitle'] ?? '') !== '')
    <div class="hd" data-rv>@if(($props['title'] ?? '') !== '')<h2>{{ $props['title'] }}</h2>@endif @if(($props['subtitle'] ?? '') !== '')<p>{{ $props['subtitle'] }}</p>@endif</div>
    @endif
    <ul>
      @foreach($__list as $__it)
        <li data-rv="fade"><span class="lbl">{{ $__it['label'] ?? '' }}</span><i aria-hidden="true"></i><b><span data-count>{{ $__it['value'] ?? '' }}</span>@if(($__it['unit'] ?? '') !== '')<small>{{ $__it['unit'] }}</small>@endif</b></li>
      @endforeach
    </ul>
  </div>
</section>
