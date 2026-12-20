{{-- 页脚 · 多列（公司信息 + 链接分组 + 二维码 + 版权备案） --}}
@php
  $__f = $site['footer'] ?? [];
  $__c = $site['contact'] ?? [];
  $__copy = ($props['copyright'] ?? '') !== '' ? $props['copyright'] : ((($__f['copyright'] ?? '') !== '') ? $__f['copyright'] : ('Copyright © ' . date('Y') . ' ' . ($site['name'] ?? '') . ' 版权所有'));
  $__icp = is_string($__f['icp'] ?? null) ? $__f['icp'] : '';
  $__pol = is_string($__f['police'] ?? null) ? $__f['police'] : '';
  $__polCode = preg_replace('/\D/', '', $__pol);
  $__tel = $h->tel($__c['phone'] ?? null);
  $__email = filter_var($__c['email'] ?? '', FILTER_VALIDATE_EMAIL) ? $__c['email'] : '';
  $__qr = $props['qr_image'] ?? null; if (!$h->img($__qr)) { $__qr = $__c['wechat_qr'] ?? null; }
@endphp
<footer class="s-foot v-columns">
  <div class="wrap">
    <div class="cols">
      <div class="co">
        <h2>{{ $site['name'] ?? '' }}</h2>
        @if(($props['about'] ?? '') !== '')<p>{{ $props['about'] }}</p>@endif
        @if($props['show_contact'] ?? true)
          <p>
            @if(($__c['address'] ?? '') !== '')地址：{{ $__c['address'] }}<br>@endif
            @if($__tel)电话：<a href="{{ $__tel }}">{{ $__c['phone'] }}</a><br>@endif
            @if($__email !== '')邮箱：<a href="mailto:{{ $__email }}">{{ $__email }}</a>@endif
          </p>
        @endif
      </div>
      @foreach(array_slice($props['columns'] ?? [], 0, 4) as $__col)
        <nav aria-label="{{ $__col['title'] ?? '' }}">
          <h2>{{ $__col['title'] ?? '' }}</h2>
          <ul>
            @foreach(array_slice($__col['links'] ?? [], 0, 8) as $__l)
              @php($__u = $h->url($__l['link'] ?? null))
              <li>@if($__u)<a href="{{ $__u }}" @if($h->isExternal($__u)) target="_blank" rel="noopener" @endif>{{ $__l['text'] ?? '' }}</a>@else{{ $__l['text'] ?? '' }}@endif</li>
            @endforeach
          </ul>
        </nav>
      @endforeach
      @if($h->img($__qr))
        <div class="qrc"><h2>{{ $props['qr_label'] ?? '' }}</h2>@include('sections::_shared.img', ['i_src' => $__qr, 'i_alt' => $props['qr_label'] ?? '二维码', 'i_sizes' => '96px', 'i_cls' => 'qr', 'i_label' => '', 'i_eager' => false])</div>
      @endif
    </div>
  <div class="copy">
    <span>{{ $__copy }}</span>
    @if($__icp !== '')<a href="https://beian.miit.gov.cn/" target="_blank" rel="noopener nofollow">{{ $__icp }}</a>@endif
    @if($__pol !== '')<a href="https://beian.mps.gov.cn/#/query/webSearch?code={{ $__polCode }}" target="_blank" rel="noopener nofollow">{{ $__pol }}</a>@endif
    @if($props['show_support'] ?? true)<span>技术支持：津点云</span>@endif
  </div>
  </div>
</footer>
