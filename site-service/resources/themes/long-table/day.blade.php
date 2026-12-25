{{-- 长桌 · 历程 / 一天：大时间，一行一件事 --}}
@php $__list = array_slice($props['items'] ?? [], 0, 30); @endphp
<section class="lt-day s-pad">
  <div class="wrap">
    @include('themes::_kit._title')
    <ol>
      @foreach($__list as $__it)
        <li data-rv="left"><b @class(['s' => mb_strlen((string) ($__it['year'] ?? '')) > 5])>{{ $__it['year'] ?? '' }}</b><h3>{{ $__it['title'] ?? '' }}</h3>@if(($__it['desc'] ?? '') !== '')<p>{{ $__it['desc'] }}</p>@endif</li>
      @endforeach
    </ol>
  </div>
</section>
