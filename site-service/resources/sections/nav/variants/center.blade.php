{{-- 导航栏 · 居中 logo --}}
<header class="s-nav v-center{{ !empty($props['sticky']) ? ' sticky' : '' }}">
  <div class="wrap">
    @include('sections::nav._logo')
    @include('sections::nav._menu')
    @include('sections::nav._tools')
    <button class="s-burger" type="button" data-burger aria-expanded="false" aria-controls="nav-{{ $section['id'] ?? 'main' }}" aria-label="菜单"><span></span></button>
  </div>
</header>
