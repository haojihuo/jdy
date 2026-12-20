{{-- 导航：菜单（来自站点导航配置 $site['nav']，最多二级） --}}
@php
  $__cur = $page['key'] ?? '';
@endphp
<nav class="s-menu" id="nav-{{ $section['id'] ?? 'main' }}" aria-label="主导航">
  <ul>
  @foreach(array_slice($site['nav'] ?? [], 0, 10) as $__it)
    @php
      $__kids = array_slice(is_array($__it['children'] ?? null) ? $__it['children'] : [], 0, 12);
      $__isOn = fn ($x) => !empty($x['active']) || (($x['page'] ?? null) !== null && ($x['page'] ?? null) === $__cur) || (($x['link'] ?? null) === 'page:' . $__cur);
      $__on = $__isOn($__it) || count(array_filter($__kids, $__isOn)) > 0;
      $__href = $h->url($__it) ?? '#';
    @endphp
    <li @class(['has-sub' => count($__kids) > 0])>
      <a href="{{ $__href }}" @class(['on' => $__on]) @if($__on) aria-current="page" @endif @if($h->isExternal($__href)) target="_blank" rel="noopener" @endif>{{ $__it['title'] ?? '' }}</a>
      @if($__kids)
      <ul class="sub">
        @foreach($__kids as $__k)
          @php($__kh = $h->url($__k) ?? '#')
          <li><a href="{{ $__kh }}" @if($__isOn($__k)) class="on" aria-current="page" @endif @if($h->isExternal($__kh)) target="_blank" rel="noopener" @endif>{{ $__k['title'] ?? '' }}</a></li>
        @endforeach
      </ul>
      @endif
    </li>
  @endforeach
  </ul>
</nav>
