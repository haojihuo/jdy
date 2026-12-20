{{-- 导航栏 · 透明悬浮 --}}
<header class="s-nav v-transparent{{ !empty($props['sticky']) ? ' sticky' : '' }}" data-nav-overlay>
  <div class="wrap">
    @include('sections::nav._logo')
    @include('sections::nav._menu')
    @include('sections::nav._tools')
    <button class="s-burger" type="button" data-burger aria-expanded="false" aria-controls="nav-{{ $section['id'] ?? 'main' }}" aria-label="菜单"><span></span></button>
  </div>
</header>
