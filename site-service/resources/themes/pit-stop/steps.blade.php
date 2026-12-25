{{-- 进站 · 流程：一排往前推的箭头；多于六步改成竖排 --}}
@php $__list = array_values(array_slice($props['items'] ?? [], 0, 30)); $__n = count($__list); @endphp
<section @class(['ps-steps', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    @include('themes::_kit._title')
    <ol @class(['many' => $__n > 6]) style="--n:{{ max(1, $__n) }}">
      @foreach($__list as $__it)
        <li data-rv="left"><b>{{ $__it['year'] ?? '' }}</b><h3>{{ $__it['title'] ?? '' }}</h3>@if(($__it['desc'] ?? '') !== '')<p>{{ $__it['desc'] }}</p>@endif</li>
      @endforeach
    </ol>
  </div>
</section>
