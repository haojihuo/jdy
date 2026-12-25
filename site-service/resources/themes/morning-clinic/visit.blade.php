{{-- 晨诊 · 就诊流程：大数字加箭头，来了先去哪、后去哪 --}}
@php $__list = array_slice($props['items'] ?? [], 0, 30); @endphp
<section @class(['mc-visit', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    @include('themes::_kit._title')
    <ol @class(['many' => count($__list) > 5]) style="--n:{{ max(1, min(5, count($__list))) }}">
      @foreach($__list as $__i => $__it)
        <li data-rv><i aria-hidden="true">{{ $__i + 1 }}</i><div>@if(($__it['year'] ?? '') !== '')<b>{{ $__it['year'] }}</b>@endif<h3>{{ $__it['title'] ?? '' }}</h3>@if(($__it['desc'] ?? '') !== '')<p>{{ $__it['desc'] }}</p>@endif</div></li>
      @endforeach
    </ol>
  </div>
</section>
