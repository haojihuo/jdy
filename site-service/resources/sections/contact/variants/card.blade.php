{{-- 联系方式 + 地图 · 卡片（地图为客户上传的截图 + 「在地图中打开」链接，不嵌入第三方地图脚本） --}}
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
<section @class(['s-contact', 'v-card', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    @include('sections::_shared.title', ['t_title' => $props['title'] ?? '', 't_sub' => $props['subtitle'] ?? '', 't_intro' => ''])
    <ul class="s-ct-cards">
      @if($__addr !== '')<li><i>@include('sections::_shared.icon', ['ic_name' => 'map'])</i><h3>地址</h3><p>{{ $__addr }}</p></li>@endif
      @if($__tel)<li><i>@include('sections::_shared.icon', ['ic_name' => 'phone'])</i><h3>电话</h3><p><a href="{{ $__tel }}">{{ $__phone }}</a></p></li>@endif
      @if($__email !== '')<li><i>@include('sections::_shared.icon', ['ic_name' => 'mail'])</i><h3>邮箱</h3><p><a href="mailto:{{ $__email }}">{{ $__email }}</a></p></li>@endif
      @if($__hours !== '')<li><i>@include('sections::_shared.icon', ['ic_name' => 'clock'])</i><h3>工作时间</h3><p>{{ $__hours }}</p></li>@endif
    </ul>
    @if(($props['show_map'] ?? true) || $h->img($__qr))
      <div class="s-ct-map">
        @if($props['show_map'] ?? true)
          <div class="map">@include('sections::_shared.img', ['i_src' => $props['map_image'] ?? null, 'i_alt' => '公司位置地图', 'i_sizes' => '(max-width:768px) 100vw, 800px', 'i_cls' => '', 'i_label' => '地图（上传截图）', 'i_eager' => false])
            @if($__map)<a class="btn-o open" href="{{ $__map }}" target="_blank" rel="noopener">在地图中打开</a>@endif</div>
        @endif
        @if($h->img($__qr))<figure class="qr">@include('sections::_shared.img', ['i_src' => $__qr, 'i_alt' => $props['qr_label'] ?? '二维码', 'i_sizes' => '160px', 'i_cls' => '', 'i_label' => '', 'i_eager' => false])<figcaption>{{ $props['qr_label'] ?? '' }}</figcaption></figure>@endif
      </div>
    @endif
  </div>
</section>
