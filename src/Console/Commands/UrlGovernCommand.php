<?php

namespace Inova\NovaAdmin\Console\Commands;

use Illuminate\Console\Command;
use Inova\NovaAdmin\Services\UrlGovernanceService;

/**
 * 通用批量 URL 治理命令（支持 .xlsx 清单预检与一键执行）。
 */
class UrlGovernCommand extends Command
{
    protected $signature = 'url:govern
        {--file= : Excel 清单路径（.xlsx）}
        {--dry-run : 仅预检统计，不写入数据库}
        {--apply : 确认执行写入、下线内容、重建 Sitemap 与清缓存}
        {--no-retire : 仅写 url_rules，不下线站内内容}
        {--no-rewrite-links : 不改写保留文章正文内链}
        {--no-sitemap : 执行后不重建 Sitemap}
        {--no-purge : 执行后不清 Cloudflare 缓存}';

    protected $description = '从 Excel 清单批量执行 301 合并与 410 下线（支持 Dry-Run 预检）';

    public function handle(UrlGovernanceService $svc): int
    {
        $file = trim((string) $this->option('file'));
        if ($file === '') {
            $this->error('请通过 --file=/path/to/list.xlsx 指定清单文件。');

            return self::FAILURE;
        }

        $apply = (bool) $this->option('apply') && ! (bool) $this->option('dry-run');

        try {
            $parsed = $svc->parser()->parseXlsx($file);
        } catch (\Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $options = [
            'retire_content'   => ! (bool) $this->option('no-retire'),
            'rewrite_links'    => ! (bool) $this->option('no-rewrite-links'),
            'rebuild_sitemap'  => ! (bool) $this->option('no-sitemap'),
            'purge_edge_cache' => ! (bool) $this->option('no-purge'),
        ];

        $plan = $svc->preview($parsed['redirects'], $parsed['gones'], $options);

        $this->info(sprintf(
            '%s：301 合并 %d 条（命中内容 %d，拍平历史链 %d），410 下线 %d 条（命中内容 %d，历史链转 410：%d），内链清理 %d 篇共 %d 条（改向 %d / 去链 %d）。',
            $apply ? '[APPLY]' : '[DRY-RUN]',
            $plan['redirect_count'],
            $plan['matched_301_sources'],
            $plan['flatten_history_301'],
            $plan['gone_count'],
            $plan['matched_410_sources'],
            $plan['convert_history_410'],
            $plan['link_rewrite_records'],
            $plan['link_rewrite_301'] + $plan['link_rewrite_410'],
            $plan['link_rewrite_301'],
            $plan['link_rewrite_410'],
        ));

        foreach (array_merge($parsed['warnings'], $plan['warnings']) as $warn) {
            $this->warn('⚠ '.$warn);
        }

        if (! $plan['ok']) {
            foreach ($plan['errors'] as $err) {
                $this->error('✗ '.$err);
            }

            return self::FAILURE;
        }

        if (! $apply) {
            $this->line('预检通过。确认无误后附加 --apply 执行真实变更。');

            return self::SUCCESS;
        }

        $res = $svc->apply($parsed['redirects'], $parsed['gones'], $options);
        $this->info('✓ 批量治理完成：'.json_encode([
            'redirects' => $res['redirect_count'],
            'gones'     => $res['gone_count'],
            'retired'   => $res['retired_301'] + $res['retired_410'],
            'links'     => $res['link_rewrite_301'] + $res['link_rewrite_410'],
            'sitemap'   => $res['sitemap_message'],
            'cdn'       => $res['cdn_purged'],
        ], JSON_UNESCAPED_UNICODE));

        return self::SUCCESS;
    }
}
