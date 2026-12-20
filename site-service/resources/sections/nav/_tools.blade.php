{{-- 导航：右侧电话 / 按钮 --}}
@php
  $__phone = ($props['phone'] ?? '') !== '' ? $props['phone'] : ($site['contact']['phone'] ?? '');
  $__btn = $props['button'] ?? [];
  $__bh = $h->url($__btn['link'] ?? null);
@endphp
<div class="s-tools">
  @if(($props['show_phone'] ?? true) && $__phone !== '' && $h->tel($__phone))
    <a class="s-tel" href="{{ $h->tel($__phone) }}">@include('sections::_shared.icon', ['ic_name' => 'phone']) {{ $__phone }}</a>
  @endif
  @if(($__btn['text'] ?? '') !== '' && $__bh)
    <a class="btn s-navbtn" href="{{ $__bh }}" @if($h->isExternal($__bh)) target="_blank" rel="noopener" @endif>{{ $__btn['text'] }}</a>
  @endif
</div>
