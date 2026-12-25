{{-- 导航：各模板共用结构，样子由模板自己的 css 决定。navFit：公司名长、菜单多时加 ln、mn，样式在 kit.css --}}
<header class="s-nav k-nav {{ $h->navFit($site['name'] ?? '', $site['nav'] ?? []) }}" @if(!empty($props['sticky'])) data-knav @endif>
  <div class="wrap">
    @include('sections::nav._logo')
    @include('sections::nav._menu')
    @include('sections::nav._tools')
    <button class="s-burger" type="button" data-burger aria-expanded="false" aria-controls="nav-{{ $section['id'] ?? 'main' }}" aria-label="菜单"><span></span></button>
  </div>
</header>
