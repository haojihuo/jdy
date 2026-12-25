{{-- 账页 · 号召：淡金色一栏，分成说明、电话两格 --}}
@php $__ph = $site['contact']['phone'] ?? ''; $__tel = $h->tel($__ph); @endphp
<section class="lg-cta">
  <div @class(['wrap', 'pic' => $h->img($props['background_image'] ?? null)])>
    <div class="a"><h2>{{ $props['title'] ?? '' }}</h2>@if(($props['subtitle'] ?? '') !== '')<p>{{ $props['subtitle'] }}</p>@endif</div>
    <div class="b">@if($__tel)<a class="num" href="{{ $__tel }}">{{ $__ph }}</a>@endif @include('themes::_kit._btn', ['k_btn' => $props['button'] ?? [], 'k_cls' => 'btn'])</div>
    @if($h->img($props['background_image'] ?? null))<div class="k-pic">@include('themes::_kit._img', ['k_src' => $props['background_image'], 'k_n' => 1, 'k_sizes' => '(max-width:768px) 100vw, 380px'])</div>@endif
  </div>
</section>
