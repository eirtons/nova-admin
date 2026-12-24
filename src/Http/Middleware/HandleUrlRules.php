<?php

namespace Inova\NovaAdmin\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\View;
use Inova\NovaAdmin\Models\UrlRule;
use Inova\NovaAdmin\Services\UrlGovernanceService;
use Symfony\Component\HttpFoundation\Response;

/**
 * 全局 URL 治理拦截中间件（位于路由匹配之前，无 Session/Cookie，可被 Cloudflare 边缘缓存）：
 * - 仅处理 GET / HEAD，跳过后台、Livewire 与静态资源路径；
 * - 命中 url_rules 缓存（O(1) 内存查找，常规请求 0 DB 查询）：
 *   - 301：单跳重定向至目标路径（保留 query）；
 *   - 410：直接返回 HTTP 410 Gone 零广告页面（不跳首页、不先 301 再 410）。
 */
class HandleUrlRules
{
    private const STATIC_ASSET_EXTENSIONS = [
        'css', 'js', 'mjs', 'map', 'png', 'jpg', 'jpeg', 'gif', 'webp', 'avif',
        'svg', 'ico', 'woff', 'woff2', 'ttf', 'eot', 'xml', 'txt', 'json', 'pdf',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        if (! config('nova-admin.url_governance.enabled', true)) {
            return $next($request);
        }

        if (! $request->isMethodSafe()) {
            return $next($request);
        }

        $path = $request->getPathInfo();
        $trimmed = trim($path, '/');
        if ($trimmed === '') {
            return $next($request);
        }

        $firstSegment = strtolower(explode('/', $trimmed, 2)[0]);
        $excluded = (array) config('nova-admin.url_governance.excluded_prefixes', [
            'admin', 'livewire', 'vendor', 'build', 'storage', 'images', 'up',
        ]);
        if (in_array($firstSegment, $excluded, true)) {
            return $next($request);
        }

        $ext = strtolower(pathinfo($trimmed, PATHINFO_EXTENSION));
        if ($ext !== '' && in_array($ext, self::STATIC_ASSET_EXTENSIONS, true)) {
            return $next($request);
        }

        $matchKey = UrlRule::matchKey($path);
        if ($matchKey === null || $matchKey === '/') {
            return $next($request);
        }

        try {
            $rules = app(UrlGovernanceService::class)->rulesMap();
        } catch (\Throwable) {
            return $next($request);
        }

        $rule = $rules[$matchKey] ?? null;
        if ($rule === null) {
            return $next($request);
        }

        if ($rule['code'] === UrlRule::STATUS_REDIRECT && filled($rule['target'])) {
            $query = $request->getQueryString();
            $destination = $request->getSchemeAndHttpHost().$request->getBaseUrl().$rule['target'].($query ? '?'.$query : '');

            return redirect()->to($destination, 301);
        }

        if ($rule['code'] === UrlRule::STATUS_GONE) {
            return $this->goneResponse();
        }

        return $next($request);
    }

    protected function goneResponse(): Response
    {
        $configuredView = (string) config('nova-admin.url_governance.error_410_view', 'nova-admin::errors.410');

        // 若宿主自建了 resources/views/errors/410.blade.php，优先使用宿主模板（并走 abort(410) 让宿主 Composer 生效）
        if ($configuredView === 'nova-admin::errors.410' && View::exists('errors.410')) {
            abort(410);
        }

        $viewName = View::exists($configuredView) ? $configuredView : 'nova-admin::errors.410';

        return response()
            ->view($viewName, [], 410)
            ->header('X-Robots-Tag', 'noindex');
    }
}
