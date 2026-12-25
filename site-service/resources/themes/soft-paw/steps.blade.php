{{-- 圆乎乎 · 历程 / 步骤：一上一下的脚印，虚线连着 --}}
@php $__list = array_slice($props['items'] ?? [], 0, 30); $__n = count($__list); @endphp
<section class="sp-steps s-pad">
  <div class="wrap">
    @include('themes::_kit._title')
    <ol style="--n:{{ max(1, min(5, $__n % 5 === 0 ? 5 : ($__n % 4 === 0 ? 4 : ($__n > 5 ? 4 : $__n)))) }}">
      @foreach($__list as $__i => $__it)
        <li class="t{{ $__i % 4 }}" data-rv><b @class(['s' => mb_strlen((string) ($__it['year'] ?? '')) > 5])>{{ $__it['year'] ?? '' }}</b><h3>{{ $__it['title'] ?? '' }}</h3>@if(($__it['desc'] ?? '') !== '')<p>{{ $__it['desc'] }}</p>@endif</li>
      @endforeach
    </ol>
  </div>
</section>
