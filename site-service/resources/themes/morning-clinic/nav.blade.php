{{-- 晨诊 · 导航：上面一条写时间、地址、电话，下面是菜单；往下滚只留菜单 --}}
@php
  $__c = $site['contact'] ?? [];
  $__ph = ($props['phone'] ?? '') !== '' ? $props['phone'] : ($__c['phone'] ?? '');
  $__tel = ($props['show_phone'] ?? true) ? $h->tel($__ph) : null;
  $__hrs = is_string($__c['hours'] ?? null) ? $__c['hours'] : ''; $__ad = is_string($__c['address'] ?? null) ? $__c['address'] : '';
@endphp
@if($__hrs !== '' || $__ad !== '' || $__tel)
<div class="mc-top"><div class="wrap">
  @if($__hrs !== '')<span>@include('sections::_shared.icon', ['ic_name' => 'clock']) {{ $__hrs }}</span>@endif
  @if($__ad !== '')<span class="ad">@include('sections::_shared.icon', ['ic_name' => 'map']) {{ $__ad }}</span>@endif
  @if($__tel)<a href="{{ $__tel }}">@include('sections::_shared.icon', ['ic_name' => 'phone']) <b>{{ $__ph }}</b></a>@endif
</div></div>
@endif
<header class="s-nav k-nav mc-nav {{ !empty($props['sticky']) ? 'stick' : '' }} {{ $h->navFit($site['name'] ?? '', $site['nav'] ?? []) }}">
  <div class="wrap">
    @include('sections::nav._logo')
    @include('sections::nav._menu')
    @include('sections::nav._tools')
    <button class="s-burger" type="button" data-burger aria-expanded="false" aria-controls="nav-{{ $section['id'] ?? 'main' }}" aria-label="菜单"><span></span></button>
  </div>
</header>
