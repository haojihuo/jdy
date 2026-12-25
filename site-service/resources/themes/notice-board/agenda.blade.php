{{-- 公示 · 日程：左边时间、右边事情，一行一件 --}}
@php $__list = array_slice($props['items'] ?? [], 0, 30); @endphp
<section @class(['nb-day', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    @include('themes::_kit._title')
    <ol>@foreach($__list as $__it)<li>@if(($__it['year'] ?? '') !== '')<b>{{ $__it['year'] }}</b>@endif<h3>{{ $__it['title'] ?? '' }}</h3>@if(($__it['desc'] ?? '') !== '')<p>{{ $__it['desc'] }}</p>@endif</li>@endforeach</ol>
  </div>
</section>
