{{-- 清样 · 公示：报告编号打头的对照表；手机上每条记录变成一张小表 --}}
@php
  $__names = ['name' => '项目名称', 'client' => '委托单位', 'category' => '服务类别', 'date' => '完成时间', 'report_no' => '报告编号', 'status' => '状态', 'remark' => '备注'];
  $__cols = [];
  foreach (array_slice($props['columns'] ?? [], 0, 7) as $__c) {
      $__k = $__c['key'] ?? null;
      if (is_string($__k) && isset($__names[$__k])) { $__cols[] = ['key' => $__k, 'label' => ($__c['label'] ?? '') !== '' ? $__c['label'] : $__names[$__k], 'hm' => !empty($__c['hide_mobile'])]; }
  }
  if (!$__cols) { foreach (['report_no', 'name', 'client', 'category', 'date'] as $__k) { $__cols[] = ['key' => $__k, 'label' => $__names[$__k], 'hm' => false]; } }
  $__list = array_values(array_slice(is_array($items ?? null) ? $items : ($props['items'] ?? []), 0, max(1, min(100, (int) ($props['limit'] ?? 10)))));
  $__pg = !empty($props['paginate']) ? max(5, min(50, (int) ($props['page_size'] ?? 10))) : 0;
@endphp
<section @class(['cs-table', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    @include('themes::_kit._title', ['k_more' => $props['more'] ?? []])
    <div @if($__pg) data-pager="{{ $__pg }}" @endif>
      <div class="bx"><table>
        <thead><tr>@foreach($__cols as $__c)<th scope="col" @class(['hm' => $__c['hm']])>{{ $__c['label'] }}</th>@endforeach</tr></thead>
        <tbody>
          @forelse($__list as $__row)
            <tr>@foreach($__cols as $__c)<td @class(['hm' => $__c['hm'], 'k-' . $__c['key']]) data-label="{{ $__c['label'] }}">{{ is_scalar($__row[$__c['key']] ?? null) ? $__row[$__c['key']] : '' }}</td>@endforeach</tr>
          @empty
            <tr><td colspan="{{ count($__cols) }}">暂无公示信息</td></tr>
          @endforelse
        </tbody>
      </table></div>
      @if($__pg)<nav class="pager" aria-label="公示分页"></nav>@endif
    </div>
  </div>
</section>
