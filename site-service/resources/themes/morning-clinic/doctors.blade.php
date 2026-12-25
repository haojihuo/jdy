{{-- 晨诊 · 医生：圆角头像加姓名；没照片就写姓 --}}
@php $__list = array_slice($props['items'] ?? [], 0, 24); @endphp
<section @class(['mc-team', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    @include('themes::_kit._title')
    @if($section['variant'] === 'chart')
      <div class="chart">@include('themes::_kit._img', ['k_src' => $props['chart_image'] ?? null, 'k_alt' => ($props['chart_alt'] ?? '') !== '' ? $props['chart_alt'] : '组织架构图', 'k_sizes' => '100vw'])</div>
    @else
    <ul>
      @foreach($__list as $__i => $__it)
        <li data-rv>
          <div @class(['ph', 'n' . ($__i % 3)])>@if($h->img($__it['photo'] ?? null))@include('themes::_kit._img', ['k_src' => $__it['photo'], 'k_alt' => $__it['name'] ?? '', 'k_sizes' => '120px'])@else<span aria-hidden="true">{{ mb_substr((string) ($__it['name'] ?? ''), 0, 1) }}</span>@endif</div>
          <div><h3>{{ $__it['name'] ?? '' }}</h3>@if(($__it['role'] ?? '') !== '')<b>{{ $__it['role'] }}</b>@endif @if(($__it['bio'] ?? '') !== '')<p>{{ $__it['bio'] }}</p>@endif</div>
        </li>
      @endforeach
    </ul>
    @endif
  </div>
</section>
