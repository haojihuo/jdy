{{-- 卷宗 · 号召：墨绿整幅，左边一句话，右边电话 --}}
@php $__ph = $site['contact']['phone'] ?? ''; $__tel = $h->tel($__ph); @endphp
<section class="cf-cta">
  @if($h->img($props['background_image'] ?? null))<div class="bg">@include('themes::_kit._img', ['k_src' => $props['background_image'], 'k_kind' => 'wide', 'k_n' => 1])</div>@endif
  <div class="wrap" data-rv="fade">
    <h2>{{ $props['title'] ?? '' }}</h2>
    <div class="ct">@if(($props['subtitle'] ?? '') !== '')<p>{{ $props['subtitle'] }}</p>@endif @if($__tel)<a class="num" href="{{ $__tel }}">{{ $__ph }}</a>@endif @include('themes::_kit._btn', ['k_btn' => $props['button'] ?? [], 'k_cls' => 'btn'])</div>
  </div>
</section>
