{{-- 板书 · 数据：写在黑板上的几个数，每个下面划一道 --}}
@php $__list = array_slice($props['items'] ?? [], 0, 6); @endphp
<section class="bb-stats bb-board">
  <div class="wrap">
    @if(($props['title'] ?? '') !== '' || ($props['subtitle'] ?? '') !== '')<div class="hd">@if(($props['title'] ?? '') !== '')<h2>{{ $props['title'] }}</h2>@endif @if(($props['subtitle'] ?? '') !== '')<p>{{ $props['subtitle'] }}</p>@endif</div>@endif
    <ul>@foreach($__list as $__it)<li data-rv="fade"><b><span data-count>{{ $__it['value'] ?? '' }}</span>@if(($__it['unit'] ?? '') !== '')<sup>{{ $__it['unit'] }}</sup>@endif</b>@include('themes::blackboard._ink', ['ik' => 'wave'])<span>{{ $__it['label'] ?? '' }}</span></li>@endforeach</ul>
  </div>
</section>
