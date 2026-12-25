<?php

namespace Inova\NovaAdmin\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 非生产环境沙盒防收录：在 local / staging / development 等非生产环境自动补充
 * X-Robots-Tag: noindex, nofollow，避免测试或预发域名被搜索引擎抓进索引稀释主站权重。
 * 生产环境与 PHPUnit testing 环境默认不介入（避免干扰宿主针对可收录页的断言），
 * 响应已自行声明 X-Robots-Tag 时同样保留原值。
 */
class NoIndexOutsideProduction
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (
            ! config('nova-admin.seo.noindex_outside_production', true)
            || app()->isProduction()
            || app()->environment('testing')
            || $response->headers->has('X-Robots-Tag')
        ) {
            return $response;
        }

        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $response;
    }
}
