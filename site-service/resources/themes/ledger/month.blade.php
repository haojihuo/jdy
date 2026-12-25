{{-- 账页 · 流程：一级一级往下走的台阶 --}}
@php $__list = array_slice($props['items'] ?? [], 0, 30); $__n = count($__list); @endphp
<section @class(['lg-mon', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt', 'long' => $__n > 6])>
  <div class="wrap">
    @include('themes::_kit._title')
    <ol style="--n:{{ max(1, $__n) }}">@foreach($__list as $__i => $__it)<li data-rv="fade" style="--i:{{ $__i }}">@if(($__it['year'] ?? '') !== '')<b>{{ $__it['year'] }}</b>@endif<h3>{{ $__it['title'] ?? '' }}</h3>@if(($__it['desc'] ?? '') !== '')<p>{{ $__it['desc'] }}</p>@endif</li>@endforeach</ol>
  </div>
</section>
