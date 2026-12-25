{{-- 总图 · 号召：铜色一整条，字从左到右排满一行 --}}
@php $__ph = $site['contact']['phone'] ?? ''; $__tel = $h->tel($__ph); @endphp
<section class="mp-cta">
  @if($h->img($props['background_image'] ?? null))<div class="k-pic">@include('themes::_kit._img', ['k_src' => $props['background_image'], 'k_kind' => 'wide', 'k_n' => 1])</div>@endif
  <div class="bar"><div class="wrap">
    <div><h2>{{ $props['title'] ?? '' }}</h2>@if(($props['subtitle'] ?? '') !== '')<p>{{ $props['subtitle'] }}</p>@endif</div>
    @if($__tel)<a class="num" href="{{ $__tel }}">{{ $__ph }}</a>@endif
    @include('themes::_kit._btn', ['k_btn' => $props['button'] ?? [], 'k_cls' => 'btn'])
  </div></div>
</section>
