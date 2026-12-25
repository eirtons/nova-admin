<?php

namespace Inova\NovaAdmin\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 把前台页面标记为可被浏览器与 CDN 缓存。
 *
 * 用于包自己的前台路由与宿主的 nova.public 路由组。这些路由刻意不挂 web 组：
 * 带 Cookie 的响应 Cloudflare 一律按 DYNAMIC 处理、每次回源，
 * 去掉会话后配合这里的 Cache-Control，边缘才能真正命中。
 */
class CacheablePage
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        // 开发与测试环境一律不发缓存头：max-age 那份副本在浏览器里，谁也清不掉，
        // 后台切换主题、改站点配置后前台还会拿旧页面（点链接回来时尤其明显，
        // 只有按 F5 才会回源）。本地调试不需要这点缓存收益。
        if (app()->environment('local', 'testing')) {
            return $response;
        }

        $ttl = (int) config('nova-admin.page_cache.ttl');
        $cdnTtl = (int) config('nova-admin.page_cache.cdn_ttl');

        // 只缓存正常的 GET/HEAD 成功响应；重定向与错误页不缓存
        if ($ttl <= 0 || ! $request->isMethodCacheable() || $response->getStatusCode() !== 200) {
            return $response;
        }

        // 带 Cookie 的响应在 CDN 上不可共享缓存，宁可不缓存也不能串号
        if (count($response->headers->getCookies()) > 0) {
            return $response;
        }

        // 路由已经自己定过缓存时长的就不要覆盖
        if ($response->headers->hasCacheControlDirective('max-age')) {
            return $response;
        }

        // 按路由名对带非空查询参数的请求收紧缓存（如 /search?q=... 防止随机词污染 CDN）
        $routeName = $request->route()?->getName();
        $shortRules = (array) config('nova-admin.page_cache.query_short_cache', []);
        if (is_string($routeName) && isset($shortRules[$routeName]) && is_array($shortRules[$routeName])) {
            $rule = $shortRules[$routeName];
            $param = (string) ($rule['param'] ?? 'q');
            if ($param !== '' && trim((string) $request->query($param, '')) !== '') {
                $ttl = max(0, (int) ($rule['max_age'] ?? 60));
                $cdnTtl = max(0, (int) ($rule['s_maxage'] ?? 300));
            }
        }

        // 仅在显式开启时按自然日午夜封顶；默认关闭，避免全站边缘缓存在 00:00 同时失效引发回源雪崩。
        if ((bool) config('nova-admin.page_cache.cap_at_end_of_day', false)) {
            // 留 5 分钟下限，避免临近午夜时 TTL 掉到几秒。
            $cdnTtl = min($cdnTtl, max(300, (int) now()->diffInSeconds(now()->endOfDay())));
        }

        $directives = [
            'public',
            "max-age={$ttl}",
            "s-maxage={$cdnTtl}",
        ];

        $staleWhileRevalidate = (int) config('nova-admin.page_cache.stale_while_revalidate', 3600);
        if ($staleWhileRevalidate > 0) {
            $directives[] = "stale-while-revalidate={$staleWhileRevalidate}";
        }

        $staleIfError = (int) config('nova-admin.page_cache.stale_if_error', 86400);
        if ($staleIfError > 0) {
            $directives[] = "stale-if-error={$staleIfError}";
        }

        $response->headers->set('Cache-Control', implode(', ', $directives));

        return $response;
    }
}
