{{-- 子页面模板 · 列表页（新闻 / 案例 / 项目公示 / 招聘 / 下载 / 证书）
     传入：$page、$crumbs、$list = {kind, variant?, props?, items[], categories[{title,url,active}], pagination{current,total,prev,next,pages[{n,url}]}}
     列表主体直接复用对应区块的变体模板（渲染器需同时把该区块的 style.css 拼进 $css） --}}
@php
  $__map = ['news' => ['news_list', 'list'], 'cases' => ['case_wall', 'grid'], 'disclosure' => ['disclosure', 'table'], 'jobs' => ['jobs', 'accordion'], 'downloads' => ['downloads', 'list'], 'certificates' => ['certificates', 'gallery']];
  $__kind = $list['kind'] ?? 'news';
  [$__type, $__var] = $__map[$__kind] ?? $__map['news'];
  $__allowed = ['news_list' => ['list', 'card', 'feature'], 'case_wall' => ['grid', 'scroll'], 'disclosure' => ['table'], 'jobs' => ['accordion'], 'downloads' => ['list'], 'certificates' => ['gallery', 'carousel']];
  if (in_array($list['variant'] ?? '', $__allowed[$__type], true)) { $__var = $list['variant']; }
  $__items = is_array($list['items'] ?? null) ? $list['items'] : [];
  $__props = array_merge(is_array($list['props'] ?? null) ? $list['props'] : [], ['title' => '', 'subtitle' => '', 'intro' => '', 'limit' => max(1, count($__items)), 'more' => [], 'background' => 'default']);
  $__pg = $list['pagination'] ?? [];
  $__cats = array_slice(is_array($list['categories'] ?? null) ? $list['categories'] : [], 0, 20);
@endphp
@include('site-pages::_banner')
<div class="s-listpage">
  @if($__cats)
    <div class="wrap"><nav class="s-cats" aria-label="分类">
      @foreach($__cats as $__c)
        @php($__cu = $h->url($__c['url'] ?? null) ?? '#')
        <a href="{{ $__cu }}" @class(['on' => !empty($__c['active'])]) @if(!empty($__c['active'])) aria-current="page" @endif>{{ $__c['title'] ?? '' }}</a>
      @endforeach
    </nav></div>
  @endif
  <h2 class="sr-only">{{ $page['title'] ?? '' }}</h2>
  @include('sections::' . $__type . '.variants.' . $__var, ['props' => $__props, 'items' => $__items, 'section' => ['id' => 'list', 'type' => $__type, 'variant' => $__var]])
  @if(((int) ($__pg['total'] ?? 1)) > 1)
    <nav class="s-pages wrap" aria-label="分页">
      @php($__pv = $h->url($__pg['prev'] ?? null))
      @if($__pv)<a href="{{ $__pv }}" rel="prev">上一页</a>@else<span class="dis">上一页</span>@endif
      @foreach(array_slice($__pg['pages'] ?? [], 0, 15) as $__p)
        @php($__pu = $h->url($__p['url'] ?? null))
        @if(((int) ($__p['n'] ?? 0)) === ((int) ($__pg['current'] ?? 1)))<span class="on" aria-current="page">{{ (int) ($__p['n'] ?? 0) }}</span>@elseif($__pu)<a href="{{ $__pu }}">{{ (int) ($__p['n'] ?? 0) }}</a>@endif
      @endforeach
      @php($__nx = $h->url($__pg['next'] ?? null))
      @if($__nx)<a href="{{ $__nx }}" rel="next">下一页</a>@else<span class="dis">下一页</span>@endif
    </nav>
  @endif
</div>
