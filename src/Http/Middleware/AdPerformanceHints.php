<?php

namespace Inova\NovaAdmin\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 前台公开页性能加速中间件（挂入 nova.public 组，全部下游站点升级包即自动受益）：
 * 1. 同源关键资源 103 Early Hints（same_origin_early_hints=true）：自动从 200 HTML 的 <head>
 *    提取同源关键 CSS（排除 print、/vendor/、/filament/）与 LCP 图片 preload，按同源优先顺序
 *    输出 RFC 8288 HTTP Link 响应头（Cloudflare 103 Early Hints）；
 * 2. 广告条件加速：仅当 <head> 真实渲染白名单广告网络 <script> 时，自动在 <head> 与 Link 头中
 *    补齐入口域与必经二级隐藏域 preconnect（合计 ≤2 个）及首个 Google 入口总脚本
 *    （gpt.js / adsbygoogle.js）带精确镜像 crossorigin 的 preload as=script；
 * 3. 无广告或关闭广告页 0 广告输出；已有同名 preconnect / preload / Link 头时严格去重不覆盖。
 */
class AdPerformanceHints
{
    private const MAX_PRECONNECTS = 2;

    /** @var list<string> 允许自动输出 preconnect 与脚本去重的主流广告/SSP 脚本主机名白名单 */
    private const ALLOWED_HOSTS = [
        'pagead2.googlesyndication.com',
        'securepubads.g.doubleclick.net',
        'cdn.pubfuture-ssp.com',
        'cdn.taboola.com',
        'widgets.outbrain.com',
        'ads.pubmatic.com',
        'js.revcontent.com',
        'jsc.mgid.com',
        'hb.vntsm.com',
        'cdn.snigelweb.com',
        'scripts.mediavine.com',
        'ads.adthrive.com',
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

        $mutated = false;

        if (config('nova-admin.ad_performance_hints.deduplicate_ad_scripts', true)) {
            $deduped = $this->deduplicateHeadAdScripts($content, $headEnd);
            if ($deduped !== $content) {
                $content = $deduped;
                $mutated = true;
                $headEnd = stripos($content, '</head>');
                if ($headEnd === false) {
                    $this->setResponseContent($response, $content);

                    return $response;
                }
            }
        }

        $headRaw = substr($content, 0, $headEnd);
        $head = (string) preg_replace('#<noscript\b[^>]*>.*?</noscript>#is', '', $headRaw);

        $sameOriginLinks = config('nova-admin.ad_performance_hints.same_origin_early_hints', true)
            ? $this->extractSameOriginEarlyHintLinks($head, $this->allowedHosts($request))
            : [];

        $hints = $this->extractAdHints($head);
        $origins = $hints['origins'];
        $preloadScript = $hints['preload_script'];

        if ($origins !== [] || $preloadScript !== null) {
            $updated = $this->injectHeadTags($content, $headEnd, $origins, $preloadScript);
            if ($updated !== $content) {
                $content = $updated;
                $mutated = true;
            }
        }

        if (config('nova-admin.ad_performance_hints.speculation_rules', true)) {
            $withSpeculation = $this->injectSpeculationRules($content);
            if ($withSpeculation !== $content) {
                $content = $withSpeculation;
                $mutated = true;
            }
        }

        if ($mutated) {
            $this->setResponseContent($response, $content);
        }

        if ($sameOriginLinks !== [] || $origins !== [] || $preloadScript !== null) {
            $this->mergeUniqueLinkHeaders($response, $sameOriginLinks, $origins, $preloadScript);
        }

        return $response;
    }

    /**
     * 写回修改后的 HTML 字符串时保留原始 View 实例，避免覆盖 Illuminate\Http\Response::$original
     * 导致下游宿主测试中的 assertViewHas() / assertViewIs() 报 "The response is not a view"。
     */
    private function setResponseContent(Response $response, string $content): void
    {
        $original = $response instanceof \Illuminate\Http\Response ? $response->original : null;
        $response->setContent($content);
        if ($response instanceof \Illuminate\Http\Response && $original instanceof \Illuminate\Contracts\View\View) {
            $response->original = $original;
        }
    }

    /**
     * 提取同源关键 CSS（排除 print / /vendor/ / /filament/）与同源 LCP 图片 preload。
     * LCP 图片排在同源样式之前，确保首图与关键样式优先获得 103 Early Hints 通道。
     *
     * @param  list<string>  $allowedHosts
     * @return list<string>
     */
    private function extractSameOriginEarlyHintLinks(string $head, array $allowedHosts): array
    {
        if (! preg_match_all('/<link\b[^>]*>/i', $head, $matches)) {
            return [];
        }

        $maxStyles = max(0, (int) config('nova-admin.ad_performance_hints.max_early_hint_styles', 4));
        $imageHeaders = [];
        $styleHeaders = [];
        $seen = [];

        foreach ($matches[0] as $tag) {
            $attrs = $this->parseAttributes($tag);
            $rel = strtolower($attrs['rel'] ?? '');
            $hrefRaw = $attrs['href'] ?? '';

            if ($rel === '' || $hrefRaw === '') {
                continue;
            }

            if ($rel === 'stylesheet') {
                if (count($styleHeaders) >= $maxStyles || strtolower($attrs['media'] ?? '') === 'print') {
                    continue;
                }

                $href = $this->toSameOriginRelativePath($hrefRaw, $allowedHosts);
                if ($href === null) {
                    continue;
                }

                $path = strtolower((string) parse_url($href, PHP_URL_PATH));
                if (
                    ! str_ends_with($path, '.css')
                    || str_starts_with($path, '/vendor/')
                    || str_starts_with($path, '/filament/')
                    || str_contains($path, '/filament/')
                ) {
                    continue;
                }

                $dedupKey = 'style:'.$href;
                if (isset($seen[$dedupKey])) {
                    continue;
                }
                $seen[$dedupKey] = true;
                $styleHeaders[] = "<{$href}>; rel=preload; as=style";

                continue;
            }

            if ($rel === 'preload' && strtolower($attrs['as'] ?? '') === 'image') {
                $href = $this->toSameOriginRelativePath($hrefRaw, $allowedHosts);
                if ($href === null) {
                    continue;
                }

                $dedupKey = 'image:'.$href;
                if (isset($seen[$dedupKey])) {
                    continue;
                }

                $parts = ["<{$href}>", 'rel=preload', 'as=image'];

                if (isset($attrs['imagesrcset']) && $attrs['imagesrcset'] !== '') {
                    $normalizedSrcset = $this->normalizeSameOriginSrcset($attrs['imagesrcset'], $allowedHosts);
                    if ($normalizedSrcset === null) {
                        continue;
                    }
                    $parts[] = 'imagesrcset="'.$normalizedSrcset.'"';
                }

                if (isset($attrs['imagesizes']) && $attrs['imagesizes'] !== '') {
                    $safeSizes = str_replace('"', '', $attrs['imagesizes']);
                    if ($safeSizes !== '') {
                        $parts[] = 'imagesizes="'.$safeSizes.'"';
                    }
                }

                $priority = strtolower($attrs['fetchpriority'] ?? '');
                if (in_array($priority, ['high', 'low', 'auto'], true)) {
                    $parts[] = 'fetchpriority='.$priority;
                }

                $seen[$dedupKey] = true;
                $imageHeaders[] = implode('; ', $parts);
            }
        }

        return array_merge($imageHeaders, $styleHeaders);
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
     * 按「同源关键资源 → 宿主既有 Link 头 → 广告预连与脚本预载」顺序去重合并 Link 响应头。
     *
     * @param  list<string>  $sameOriginLinks
     * @param  list<string>  $origins
     * @param  array{src: string, crossorigin: ?string}|null  $preloadScript
     */
    private function mergeUniqueLinkHeaders(
        Response $response,
        array $sameOriginLinks,
        array $origins,
        ?array $preloadScript,
    ): void {
        $existingLines = array_values(array_filter(
            array_map('strval', $response->headers->all('link')),
            static fn (string $line): bool => $line !== ''
        ));
        $existingBlob = implode("\n", $existingLines);

        $toPrepend = [];
        foreach ($sameOriginLinks as $entry) {
            if (preg_match('/^<([^>]+)>/', $entry, $m) === 1 && str_contains($existingBlob, '<'.$m[1].'>')) {
                continue;
            }
            $toPrepend[] = $entry;
        }

        $combinedBlob = implode("\n", array_merge($toPrepend, $existingLines));
        $toAppend = [];

        foreach ($origins as $origin) {
            if (! str_contains($combinedBlob, "<{$origin}>")) {
                $toAppend[] = "<{$origin}>; rel=preconnect; crossorigin";
            }
        }

        if ($preloadScript !== null && ! str_contains($combinedBlob, "<{$preloadScript['src']}>")) {
            $link = "<{$preloadScript['src']}>; rel=preload; as=script";
            if ($preloadScript['crossorigin'] !== null) {
                $link .= $preloadScript['crossorigin'] === 'use-credentials'
                    ? '; crossorigin=use-credentials'
                    : '; crossorigin';
            }
            $toAppend[] = $link;
        }

        $merged = array_merge($toPrepend, $existingLines, $toAppend);
        if ($merged !== $existingLines) {
            $response->headers->set('Link', $merged, true);
        }
    }

    /**
     * @param  list<string>  $allowedHosts
     */
    private function toSameOriginRelativePath(string $url, array $allowedHosts): ?string
    {
        $url = trim($url);
        if ($url === '' || preg_match('/[\r\n<>]/', $url) === 1) {
            return null;
        }

        if (str_starts_with($url, '/') && ! str_starts_with($url, '//')) {
            return $url;
        }

        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($host === '' || ! in_array($host, $allowedHosts, true)) {
            return null;
        }

        $path = $parts['path'] ?? '/';
        if (! str_starts_with($path, '/')) {
            $path = '/'.$path;
        }

        return isset($parts['query']) && $parts['query'] !== ''
            ? $path.'?'.$parts['query']
            : $path;
    }

    /**
     * @param  list<string>  $allowedHosts
     */
    private function normalizeSameOriginSrcset(string $srcset, array $allowedHosts): ?string
    {
        $normalized = [];
        foreach (explode(',', $srcset) as $entry) {
            $entry = trim($entry);
            if ($entry === '') {
                continue;
            }

            $tokens = preg_split('/\s+/', $entry, 2);
            $url = $tokens[0] ?? '';
            $descriptor = isset($tokens[1]) ? trim($tokens[1]) : '';
            $rel = $this->toSameOriginRelativePath($url, $allowedHosts);
            if ($rel === null || str_contains($rel, '"')) {
                return null;
            }

            $normalized[] = $descriptor !== '' ? $rel.' '.$descriptor : $rel;
        }

        return $normalized !== [] ? implode(', ', $normalized) : null;
    }

    /** @return list<string> */
    private function allowedHosts(Request $request): array
    {
        $hosts = [strtolower($request->getHost())];
        $appHost = strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));
        if ($appHost !== '' && ! in_array($appHost, $hosts, true)) {
            $hosts[] = $appHost;
        }

        return array_values(array_filter($hosts));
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

    /**
     * 自动移除 <head> 内完全重复的外部白名单广告 SDK <script src="..."></script> 标签
     * （例如多个广告位各自粘贴了一份相同的 SSP loader 脚本），保留首次出现位置与内联代码不变。
     */
    private function deduplicateHeadAdScripts(string $html, int $headEnd): string
    {
        $head = substr($html, 0, $headEnd);
        $seenSrc = [];
        $changed = false;

        $cleanedHead = (string) preg_replace_callback(
            '#<script\b([^>]*)>\s*</script>#is',
            function (array $m) use (&$seenSrc, &$changed): string {
                $attrs = $this->parseAttributes('<script'.$m[1].'>');
                $src = trim($attrs['src'] ?? '');
                if ($src === '') {
                    return $m[0];
                }

                $normalized = str_starts_with($src, '//') ? 'https:'.$src : $src;
                $parts = parse_url($normalized);
                $scheme = strtolower((string) ($parts['scheme'] ?? ''));
                $host = strtolower((string) ($parts['host'] ?? ''));
                if ($scheme !== 'https' || $host === '' || ! in_array($host, self::ALLOWED_HOSTS, true)) {
                    return $m[0];
                }

                if (isset($seenSrc[$normalized])) {
                    $changed = true;

                    return '';
                }

                $seenSrc[$normalized] = true;

                return $m[0];
            },
            $head
        );

        return $changed ? $cleanedHead.substr($html, $headEnd) : $html;
    }

    /**
     * 在公开 200 HTML 的 </body> 前注入原生 Speculation Rules API（零 JS 开销），
     * 对同源普通链接做 moderate 级（悬停 / 指针按下）HTML 预取，使 MPA 跳转接近瞬开且不提前触发新页广告曝光。
     * 页面已包含 speculationrules 或无 </body> 时跳过。
     */
    private function injectSpeculationRules(string $html): string
    {
        if (stripos($html, 'speculationrules') !== false) {
            return $html;
        }

        $bodyEnd = strripos($html, '</body>');
        if ($bodyEnd === false) {
            return $html;
        }

        $excludes = array_values(array_filter(
            (array) config('nova-admin.ad_performance_hints.speculation_exclude_urls', []),
            static fn (mixed $p): bool => is_string($p) && trim($p) !== ''
        ));

        $whereAnd = [
            ['href_matches' => '/*'],
            ['not' => ['selector_matches' => '[rel~="nofollow"], [target="_blank"], [download], [data-no-prefetch]']],
        ];

        if ($excludes !== []) {
            $whereAnd[] = ['not' => ['href_matches' => count($excludes) === 1 ? $excludes[0] : $excludes]];
        }

        $payload = json_encode([
            'prefetch' => [[
                'source'    => 'document',
                'where'     => ['and' => $whereAnd],
                'eagerness' => 'moderate',
            ]],
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        if (! is_string($payload) || $payload === '') {
            return $html;
        }

        $tag = '<script type="speculationrules">'.$payload.'</script>';

        return substr($html, 0, $bodyEnd).$tag."\n".substr($html, $bodyEnd);
    }
}
