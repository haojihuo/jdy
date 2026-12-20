{{-- 留言/预约表单 · 单列 --}}
<section @class(['s-lead', 'v-single', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    @include('sections::_shared.title', ['t_title' => $props['title'] ?? '', 't_sub' => '', 't_intro' => $props['intro'] ?? ''])
    <div class="s-lead-box">@include('sections::lead_form._form')</div>
  </div>
</section>
