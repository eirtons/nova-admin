{{-- 广告位包装。项目可 publish 到 resources/views/vendor/nova-admin/components/ad-slot.blade.php 覆盖，
     或直接通过 config/nova-admin.php 的 ad_slot.margin / ad_slot.min_height 配置，无需覆盖模板。
     保留 class="ad"：块级子元素的居中样式（AdBody 输出）与主题用 :has(.ad) 预留高度都靠它；
     同时附带 data-ad-position="{{ $position }}" 便于按位定制样式。 --}}
@php
    $margin = (string) config('nova-admin.ad_slot.margin', '10px auto');
    $minHeightConfig = config('nova-admin.ad_slot.min_height', '250px');
    if (is_array($minHeightConfig)) {
        $rawMinHeight = array_key_exists($position, $minHeightConfig)
            ? $minHeightConfig[$position]
            : ($minHeightConfig['default'] ?? null);
        $minHeight = is_string($rawMinHeight) && trim($rawMinHeight) !== '' ? trim($rawMinHeight) : null;
    } else {
        $minHeight = is_string($minHeightConfig) && trim($minHeightConfig) !== '' ? trim($minHeightConfig) : null;
    }
    $containConfig = config('nova-admin.ad_slot.contain', 'layout');
    $contain = is_string($containConfig) && trim($containConfig) !== '' ? trim($containConfig) : null;
@endphp
<div class="ad" data-ad-position="{{ $position }}" style="width: 100% !important; text-align: center !important; margin: {{ $margin }} !important; overflow: hidden !important;{{ $contain ? ' contain: '.$contain.';' : '' }}{{ $minHeight ? ' min-height: '.$minHeight.' !important;' : '' }}">{!! $html !!}</div>
