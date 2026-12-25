<?php

namespace Inova\NovaAdmin\View\Components;

use Illuminate\Support\HtmlString;
use Illuminate\View\Component;
use Inova\NovaAdmin\Services\AdService;

class AdBody extends Component
{
    // 本请求是否已输出居中样式（容器实例随请求重建）
    private const STYLE_FLAG = 'nova-admin.ad-slot-style-emitted';

    public string $html;

    public function __construct(
        public string $position,
        AdService $ads,
        // anchor / interstitial 这类浮层广告自己定位，套居中容器会破坏其布局。
        public bool $wrapper = true,
    ) {
        $this->html = $ads->body($position);
    }

    public function shouldRender(): bool
    {
        return trim($this->html) !== '';
    }

    public function render(): HtmlString
    {
        if (! $this->wrapper) {
            return new HtmlString($this->html);
        }

        return new HtmlString(self::centeringStyle().view('nova-admin::components.ad-slot', [
            'html' => $this->html,
            'position' => $this->position,
        ])->render());
    }

    /**
     * 包装层的 text-align:center 只能居中行内元素，而：
     * 1) GPT 渲染时不仅生成外层块级 `[id$="__container__"]`（部分 Fluid/自适应槽位该容器是 width:100% 且自带 text-align:left），
     *    还会把实际固定尺寸创意（如 300x250）填进内层块级 `<iframe id="google_ads_iframe_...">`（display:block 时不受 text-align 约束而贴左）；
     * 2) 第三方 SSP / 广告商的固定尺寸代码也常是多层块级 div + iframe。
     * 这里同时对块级子元素、GPT container 以及 `.ad iframe` 强制 `margin-left/right: auto !important`，
     * 并确保 `[id$="__container__"]` 内部保持 `text-align: center !important`；
     * 宽度 auto 的块（AdSense 自适应 ins）照常 100% 撑满，不会像 flex 那样收缩为 availableWidth=0。
     *
     * 放在组件而不是 ad-slot 视图里输出：项目 publish 覆盖了视图也照样生效；每个请求只输出一次。
     */
    private static function centeringStyle(): string
    {
        if (app()->bound(self::STYLE_FLAG)) {
            return '';
        }
        app()->instance(self::STYLE_FLAG, true);

        return '<style>.ad>div,.ad>ins,.ad iframe,.ad [id$="__container__"]{margin-left:auto!important;margin-right:auto!important}.ad [id$="__container__"]{text-align:center!important}</style>';
    }
}
