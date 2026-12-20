{{-- 联系方式 + 地图 · 通栏（左侧信息、右侧地图） --}}
@php
  $__sc = $site['contact'] ?? [];
  $__pick = fn ($k) => (is_string($props[$k] ?? null) && $props[$k] !== '') ? $props[$k] : (is_scalar($__sc[$k] ?? null) ? (string) $__sc[$k] : '');
  $__addr = $__pick('address'); $__phone = $__pick('phone'); $__email = $__pick('email'); $__hours = $__pick('hours');
  $__email = filter_var($__email, FILTER_VALIDATE_EMAIL) ? $__email : '';
  $__tel = $h->tel($__phone);
  $__lng = is_numeric($props['lng'] ?? null) ? (float) $props['lng'] : (is_numeric($__sc['lng'] ?? null) ? (float) $__sc['lng'] : null);
  $__lat = is_numeric($props['lat'] ?? null) ? (float) $props['lat'] : (is_numeric($__sc['lat'] ?? null) ? (float) $__sc['lat'] : null);
  $__map = ($__lng !== null && $__lat !== null && abs($__lng) <= 180 && abs($__lat) <= 90)
      ? 'https://uri.amap.com/marker?position=' . round($__lng, 6) . ',' . round($__lat, 6) . '&name=' . rawurlencode((string) ($site['name'] ?? '')) : null;
  $__qr = $props['qr_image'] ?? null; if (!$h->img($__qr)) { $__qr = $__sc['wechat_qr'] ?? null; }
@endphp
<section @class(['s-contact', 'v-full', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="s-ct-full">
    <div class="info">
      <div class="in">
        @if(($props['title'] ?? '') !== '')<h2>{{ $props['title'] }}</h2>@endif
        @if(($props['subtitle'] ?? '') !== '')<small>{{ $props['subtitle'] }}</small>@endif
        <ul>
          @if($__addr !== '')<li>@include('sections::_shared.icon', ['ic_name' => 'map'])<span>{{ $__addr }}</span></li>@endif
          @if($__tel)<li>@include('sections::_shared.icon', ['ic_name' => 'phone'])<a href="{{ $__tel }}">{{ $__phone }}</a></li>@endif
          @if($__email !== '')<li>@include('sections::_shared.icon', ['ic_name' => 'mail'])<a href="mailto:{{ $__email }}">{{ $__email }}</a></li>@endif
          @if($__hours !== '')<li>@include('sections::_shared.icon', ['ic_name' => 'clock'])<span>{{ $__hours }}</span></li>@endif
        </ul>
        @if($h->img($__qr))<figure class="qr">@include('sections::_shared.img', ['i_src' => $__qr, 'i_alt' => $props['qr_label'] ?? '二维码', 'i_sizes' => '120px', 'i_cls' => '', 'i_label' => '', 'i_eager' => false])<figcaption>{{ $props['qr_label'] ?? '' }}</figcaption></figure>@endif
        @if($__map)<a class="btn" href="{{ $__map }}" target="_blank" rel="noopener">在地图中打开</a>@endif
      </div>
    </div>
    @if($props['show_map'] ?? true)
      <div class="map">@include('sections::_shared.img', ['i_src' => $props['map_image'] ?? null, 'i_alt' => '公司位置地图', 'i_sizes' => '(max-width:768px) 100vw, 50vw', 'i_cls' => '', 'i_label' => '地图（上传截图）', 'i_eager' => false])</div>
    @endif
  </div>
</section>
