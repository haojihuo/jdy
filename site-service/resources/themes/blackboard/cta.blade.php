{{-- 板书 · 号召：又一面黑板，电话号码被粉笔圈起来 --}}
@php $__ph = $site['contact']['phone'] ?? ''; $__tel = $h->tel($__ph); @endphp
<section class="bb-cta bb-board">
  <div class="wrap" data-rv="fade">
    <h2>{{ $props['title'] ?? '' }}</h2>
    @if(($props['subtitle'] ?? '') !== '')<p>{{ $props['subtitle'] }}</p>@endif
    <div class="ct">@if($__tel)<a class="num" href="{{ $__tel }}">{{ $__ph }}@include('themes::blackboard._ink', ['ik' => 'ring'])</a>@endif @include('themes::_kit._btn', ['k_btn' => $props['button'] ?? [], 'k_cls' => 'btn'])</div>
  </div>
  @if($h->img($props['background_image'] ?? null))<div class="ph"><div class="k-pic">@include('themes::_kit._img', ['k_src' => $props['background_image'], 'k_n' => 1, 'k_sizes' => '(max-width:768px) 86vw, 420px'])</div></div>@endif
</section>
