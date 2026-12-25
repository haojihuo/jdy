{{-- 卷宗 · 联系人：名录，姓名、职务、做什么 --}}
@php $__list = array_slice($props['items'] ?? [], 0, 24); $__pic = count(array_filter($__list, fn ($x) => $h->img($x['photo'] ?? null) !== null)) > 0; @endphp
<section @class(['cf-people', 's-alt' => ($props['background'] ?? '') === 'alt', 'pic' => $__pic])>
  <div class="wrap cf-g">
    <div class="cf-l">@include('themes::_kit._title')</div>
    @if($section['variant'] === 'chart')
      <div class="chart">@include('themes::_kit._img', ['k_src' => $props['chart_image'] ?? null, 'k_alt' => ($props['chart_alt'] ?? '') !== '' ? $props['chart_alt'] : '组织架构图', 'k_sizes' => '100vw'])</div>
    @else
    <ul>
      @foreach($__list as $__i => $__it)
        <li data-rv="fade">
          @if($__pic)<div class="ph">@include('themes::_kit._img', ['k_src' => $__it['photo'] ?? null, 'k_alt' => $__it['name'] ?? '', 'k_sizes' => '96px', 'k_n' => $__i])</div>@endif
          <h3>{{ $__it['name'] ?? '' }}</h3>
          <p class="ro">{{ $__it['role'] ?? '' }}</p>
          @if(($__it['bio'] ?? '') !== '')<p class="bi">{{ $__it['bio'] }}</p>@endif
        </li>
      @endforeach
    </ul>
    @endif
  </div>
</section>
