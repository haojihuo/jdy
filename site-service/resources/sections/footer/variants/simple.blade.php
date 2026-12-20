{{-- 页脚 · 简洁（公司名 + 联系方式一行 + 版权备案） --}}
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
<footer class="s-foot v-simple">
  <div class="wrap">
    <div class="row">
      <strong>{{ $site['name'] ?? '' }}</strong>
      @if($props['show_contact'] ?? true)
        <span class="ct">
          @if($__tel)<a href="{{ $__tel }}">电话 {{ $__c['phone'] }}</a>@endif
          @if($__email !== '')<a href="mailto:{{ $__email }}">{{ $__email }}</a>@endif
          @if(($__c['address'] ?? '') !== '')<span>{{ $__c['address'] }}</span>@endif
        </span>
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
