{{-- 团队 · 架构图片 --}}
<section @class(['s-team', 'v-chart', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    @include('sections::_shared.title', ['t_title' => $props['title'] ?? '', 't_sub' => $props['subtitle'] ?? '', 't_intro' => $props['intro'] ?? ''])
    <div class="s-team-chart">@include('sections::_shared.img', ['i_src' => $props['chart_image'] ?? null, 'i_alt' => ($props['chart_alt'] ?? '') !== '' ? $props['chart_alt'] : '组织架构图', 'i_sizes' => '(max-width:1140px) 100vw, 1000px', 'i_cls' => '', 'i_label' => '组织架构图（客户上传）', 'i_eager' => false])</div>
  </div>
</section>
