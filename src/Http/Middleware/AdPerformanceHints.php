<?php

namespace Inova\NovaAdmin\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 前台公开页广告加载加速中间件（挂入 nova.public 组，全部下游站点升级包即自动受益）：
 * 仅当当前 200 HTML 页面的 <head> 真实渲染了白名单广告网络 <script> 时：
 * 1. 自动在 <head> 与 HTTP Link（Cloudflare 103 Early Hints）中输出对应入口域及必经二级隐藏域的
 *    preconnect（合计最多 2 个），提前完成 DNS+TCP+TLS 握手；
 * 2. 为首个 Google 广告入口总脚本（gpt.js / adsbygoogle.js）输出带精确镜像 crossorigin 的
 *    preload as=script，跳过大段内联样式与 JSON-LD 提前下载且零重复下载；
 * 3. 无广告或关闭广告页 0 输出；已有同名 preconnect / preload / Link 头时严格去重不覆盖。
 */
class AdPerformanceHints
{
    private const MAX_PRECONNECTS = 2;

    /** @var list<string> 允许自动输出 preconnect 的主流广告脚本主机名白名单 */
    private const ALLOWED_HOSTS = [
        'pagead2.googlesyndication.com',
        'securepubads.g.doubleclick.net',
        'cdn.taboola.com',
        'widgets.outbrain.com',
        'ads.pubmatic.com',
        'js.revcontent.com',
        'jsc.mgid.com',
    ];

    /** @var array<string, string> 入口广告脚本域 => 脚本执行后必经的二级隐藏竞价/核心库域 */
    private const SECONDARY_ORIGIN_MAP = [
        'securepubads.g.doubleclick.net' => 'https://pagead2.googlesyndication.com',
        'pagead2.googlesyndication.com'  => 'https://googleads.g.doubleclick.net',
    ];

    /** @var list<string> 允许自动输出 preload as=script 的 Google 广告入口总脚本主机名 */
    private const PRELOAD_SCRIPT_HOSTS = [
        'securepubads.g.doubleclick.net',
        'pagead2.googlesyndication.com',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (
            ! config('nova-admin.ad_performance_hints.enabled', true)
            || ! $request->isMethodCacheable()
            || $response->getStatusCode() !== 200
        ) {
            return $response;
        }

        $contentType = strtolower((string) $response->headers->get('Content-Type', ''));
        if (! str_contains($contentType, 'text/html')) {
            return $response;
        }

        $content = $response->getContent();
        if (! is_string($content) || $content === '') {
            return $response;
        }

        $headEnd = stripos($content, '</head>');
        if ($headEnd === false) {
            return $response;
        }

        $headRaw = substr($content, 0, $headEnd);
        $head = (string) preg_replace('#<noscript\b[^>]*>.*?</noscript>#is', '', $headRaw);
        $hints = $this->extractAdHints($head);
        $origins = $hints['origins'];
        $preloadScript = $hints['preload_script'];

        if ($origins === [] && $preloadScript === null) {
            return $response;
        }

        $updated = $this->injectHeadTags($content, $headEnd, $origins, $preloadScript);
        if ($updated !== $content) {
            $response->setContent($updated);
        }

        $this->appendUniqueLinkHeaders($response, $origins, $preloadScript);

        return $response;
    }

    /**
     * @return array{origins: list<string>, preload_script: array{src: string, crossorigin: ?string}|null}
     */
    private function extractAdHints(string $head): array
    {
        if (! preg_match_all('/<script\b[^>]*>/i', $head, $matches)) {
            return ['origins' => [], 'preload_script' => null];
        }

        $primaryHosts = [];
        $origins = [];
        $seen = [];
        $preloadScript = null;

        foreach ($matches[0] as $tag) {
            $attrs = $this->parseAttributes($tag);
            $src = trim($attrs['src'] ?? '');
            if ($src === '' || preg_match('/[\r\n<>"]/', $src) === 1) {
                continue;
            }
            if (str_starts_with($src, '//')) {
                $src = 'https:'.$src;
            }

            $parts = parse_url($src);
            $scheme = strtolower((string) ($parts['scheme'] ?? ''));
            $host = strtolower((string) ($parts['host'] ?? ''));
            if ($scheme !== 'https' || $host === '' || ! in_array($host, self::ALLOWED_HOSTS, true)) {
                continue;
            }

            $origin = 'https://'.$host;
            if (! isset($seen[$origin]) && count($origins) < self::MAX_PRECONNECTS) {
                $seen[$origin] = true;
                $origins[] = $origin;
                $primaryHosts[] = $host;
            }

            if ($preloadScript === null && in_array($host, self::PRELOAD_SCRIPT_HOSTS, true)) {
                $crossorigin = null;
                if (array_key_exists('crossorigin', $attrs)) {
                    $crossorigin = strtolower($attrs['crossorigin']) === 'use-credentials' ? 'use-credentials' : 'anonymous';
                } elseif (preg_match('/\bcrossorigin(?=\s|>|\/)/i', $tag) === 1) {
                    $crossorigin = 'anonymous';
                }

                $preloadScript = [
                    'src'         => $src,
                    'crossorigin' => $crossorigin,
                ];
            }
        }

        if (count($origins) < self::MAX_PRECONNECTS) {
            foreach ($primaryHosts as $host) {
                $secondary = self::SECONDARY_ORIGIN_MAP[$host] ?? null;
                if ($secondary !== null && ! isset($seen[$secondary])) {
                    $seen[$secondary] = true;
                    $origins[] = $secondary;
                    if (count($origins) >= self::MAX_PRECONNECTS) {
                        break;
                    }
                }
            }
        }

        return [
            'origins'        => $origins,
            'preload_script' => $preloadScript,
        ];
    }

    /**
     * @param  list<string>  $origins
     * @param  array{src: string, crossorigin: ?string}|null  $preloadScript
     */
    private function injectHeadTags(string $html, int $headEnd, array $origins, ?array $preloadScript): string
    {
        $head = substr($html, 0, $headEnd);
        $tags = [];

        foreach ($origins as $origin) {
            if (preg_match('/<link\b[^>]*\brel=["\']preconnect["\'][^>]*\bhref=["\']'.preg_quote($origin, '/').'\/?["\']/i', $head) === 1) {
                continue;
            }
            $tags[] = '<link rel="preconnect" href="'.$origin.'" crossorigin>';
        }

        if ($preloadScript !== null) {
            $escapedSrc = htmlspecialchars($preloadScript['src'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $alreadyPreloaded = preg_match('/<link\b[^>]*\brel=["\']preload["\'][^>]*\bhref=["\']'.preg_quote($preloadScript['src'], '/').'["\']/i', $head) === 1
                || preg_match('/<link\b[^>]*\brel=["\']preload["\'][^>]*\bhref=["\']'.preg_quote($escapedSrc, '/').'["\']/i', $head) === 1;

            if (! $alreadyPreloaded) {
                $coAttr = $preloadScript['crossorigin'] !== null
                    ? ' crossorigin="'.$preloadScript['crossorigin'].'"'
                    : '';
                $tags[] = '<link rel="preload" as="script" href="'.$escapedSrc.'"'.$coAttr.'>';
            }
        }

        if ($tags === []) {
            return $html;
        }

        $injection = "\n    ".implode("\n    ", $tags);

        if (preg_match('/<link\b[^>]*\brel=["\']stylesheet["\'][^>]*>/i', $head, $m, PREG_OFFSET_CAPTURE) === 1) {
            $pos = $m[0][1] + strlen($m[0][0]);

            return substr($html, 0, $pos).$injection.substr($html, $pos);
        }

        return substr($html, 0, $headEnd).$injection."\n".substr($html, $headEnd);
    }

    /**
     * 向已有 Link 响应头去重追加广告预连与脚本预加载条目，不覆盖宿主已输出的关键 CSS/LCP preload。
     *
     * @param  list<string>  $origins
     * @param  array{src: string, crossorigin: ?string}|null  $preloadScript
     */
    private function appendUniqueLinkHeaders(Response $response, array $origins, ?array $preloadScript): void
    {
        $existing = implode("\n", array_map('strval', $response->headers->all('link')));
        $toAdd = [];

        foreach ($origins as $origin) {
            $header = "<{$origin}>; rel=preconnect; crossorigin";
            if (! str_contains($existing, "<{$origin}>")) {
                $toAdd[] = $header;
            }
        }

        if ($preloadScript !== null && ! str_contains($existing, "<{$preloadScript['src']}>")) {
            $link = "<{$preloadScript['src']}>; rel=preload; as=script";
            if ($preloadScript['crossorigin'] !== null) {
                $link .= $preloadScript['crossorigin'] === 'use-credentials'
                    ? '; crossorigin=use-credentials'
                    : '; crossorigin';
            }
            $toAdd[] = $link;
        }

        if ($toAdd !== []) {
            $response->headers->set('Link', $toAdd, false);
        }
    }

    /** @return array<string, string> */
    private function parseAttributes(string $tag): array
    {
        $attrs = [];
        if (! preg_match_all('/([a-zA-Z0-9_-]+)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))/', $tag, $m, PREG_SET_ORDER)) {
            return $attrs;
        }

        foreach ($m as $item) {
            $name = strtolower($item[1]);
            $raw = ($item[2] ?? '') !== '' ? $item[2] : (($item[3] ?? '') !== '' ? $item[3] : ($item[4] ?? ''));
            $value = trim(html_entity_decode($raw, ENT_QUOTES | ENT_HTML5));
            if ($value === '' || preg_match('/[\r\n]/', $value) === 1) {
                continue;
            }
            $attrs[$name] = $value;
        }

        return $attrs;
    }
}
