{{-- 留言/预约表单 · 左信息右表单 --}}
@php
  $__c = $site['contact'] ?? [];
  $__tel = $h->tel($__c['phone'] ?? null);
@endphp
<section @class(['s-lead', 'v-split', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap s-lead-row">
    <div class="info">
      @if(($props['title'] ?? '') !== '')<h2>{{ $props['title'] }}</h2>@endif
      @if(($props['intro'] ?? '') !== '')<p class="intro">{{ $props['intro'] }}</p>@endif
      @if($props['show_contact'] ?? true)
        <ul class="ct">
          @if(($__c['address'] ?? '') !== '')<li>@include('sections::_shared.icon', ['ic_name' => 'map'])<span>{{ $__c['address'] }}</span></li>@endif
          @if($__tel)<li>@include('sections::_shared.icon', ['ic_name' => 'phone'])<a href="{{ $__tel }}">{{ $__c['phone'] }}</a></li>@endif
          @if(($__c['email'] ?? '') !== '' && filter_var($__c['email'], FILTER_VALIDATE_EMAIL))<li>@include('sections::_shared.icon', ['ic_name' => 'mail'])<a href="mailto:{{ $__c['email'] }}">{{ $__c['email'] }}</a></li>@endif
          @if(($__c['hours'] ?? '') !== '')<li>@include('sections::_shared.icon', ['ic_name' => 'clock'])<span>{{ $__c['hours'] }}</span></li>@endif
        </ul>
      @endif
    </div>
    <div class="s-lead-box">@include('sections::lead_form._form')</div>
  </div>
</section>
