<?php

namespace Inova\NovaAdmin\Filament\Resources\UrlRuleResource\Pages;

use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Support\Exceptions\Halt;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\HtmlString;
use Inova\NovaAdmin\Filament\Resources\UrlRuleResource;
use Inova\NovaAdmin\Models\UrlRule;
use Inova\NovaAdmin\Services\UrlGovernanceService;

class ListUrlRules extends ListRecords
{
    protected static string $resource = UrlRuleResource::class;

    public function getTitle(): string
    {
        return '301 / 410 下线管理';
    }

    public function getSubheading(): ?string
    {
        $prefix = '以下为已生效的 301 / 410 记录（导入后自动生成，供查询或撤销）';
        $svc = app(UrlGovernanceService::class);
        if (! $svc->hasContentAdapters()) {
            return $prefix.' ｜ 未接入内容表（仅处理 URL 响应、Sitemap 与 CDN）';
        }

        $names = implode('、', array_map(static fn ($a) => $a->name, $svc->adapters()));

        return $prefix." ｜ 已接入：{$names}";
    }

    protected function getHeaderActions(): array
    {
        $svc = app(UrlGovernanceService::class);

        return [
            Action::make('batch_govern')
                ->label('导入 Excel / 批量处理')
                ->icon(Heroicon::OutlinedArrowUpTray)
                ->color('primary')
                ->modalHeading('批量 301 合并 / 410 下线')
                ->modalWidth('4xl')
                ->modalSubmitActionLabel('确认执行')
                ->steps([
                    Step::make('导入清单')
                        ->description('上传 Excel 或粘贴 URL')
                        ->schema([
                            ToggleButtons::make('mode')
                                ->label('导入方式')
                                ->options([
                                    'xlsx' => '上传 Excel（.xlsx）',
                                    'text' => '直接粘贴文本',
                                ])
                                ->icons([
                                    'xlsx' => Heroicon::OutlinedDocumentArrowUp,
                                    'text' => Heroicon::OutlinedClipboardDocumentList,
                                ])
                                ->default('xlsx')
                                ->grouped()
                                ->live(),

                            FileUpload::make('xlsx_file')
                                ->label('Excel 清单文件')
                                ->disk('local')
                                ->directory('url-governance-uploads')
                                ->acceptedFileTypes([
                                    'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                                    'application/octet-stream',
                                ])
                                ->helperText('自动识别名称含「301」与「410」的工作表（也兼容单表三列格式）。')
                                ->visible(fn (Get $get): bool => $get('mode') !== 'text')
                                ->required(fn (Get $get): bool => $get('mode') !== 'text'),

                            Textarea::make('redirects_text')
                                ->label('301 合并清单')
                                ->helperText('每行一条：旧URL -> 目标URL（支持 ->、Tab 或英文逗号分隔）')
                                ->rows(4)
                                ->placeholder("/posts/old-duplicate -> /posts/canonical-guide\nhttps://example.com/old -> https://example.com/new")
                                ->visible(fn (Get $get): bool => $get('mode') === 'text'),

                            Textarea::make('gones_text')
                                ->label('410 下线清单')
                                ->helperText('每行一个 URL，可选逗号或 Tab 后附下线原因')
                                ->rows(4)
                                ->placeholder("/posts/thin-article, 正文不足 750 词\n/posts/off-topic, 内容跑题")
                                ->visible(fn (Get $get): bool => $get('mode') === 'text'),

                            Section::make('执行选项')
                                ->columns(2)
                                ->schema([
                                    Toggle::make('retire_content')
                                        ->label('同步下线站内对应内容（保留原发布日期）')
                                        ->default($svc->hasContentAdapters())
                                        ->disabled(! $svc->hasContentAdapters())
                                        ->helperText($svc->hasContentAdapters() ? '通过站点内容适配器将旧内容标为下线/合并' : '当前站点未注册内容适配器'),
                                    Toggle::make('validate_targets')
                                        ->label('校验 301 目标内容必须在线')
                                        ->default($svc->hasContentAdapters())
                                        ->disabled(! $svc->hasContentAdapters())
                                        ->helperText('防错站或误指向 404；若需 301 到栏目页/静态页可关闭此项'),
                                    Toggle::make('rewrite_links')
                                        ->label('清理保留正文内指向旧 URL 的站内链接')
                                        ->default($svc->supportsLinkRewrite())
                                        ->disabled(! $svc->supportsLinkRewrite())
                                        ->helperText($svc->supportsLinkRewrite() ? '301 内链改新路径（防自链），410 内链去链接留纯文本' : '当前适配器未配置正文 HTML 列'),
                                    Toggle::make('rebuild_sitemap')
                                        ->label('执行后重建 Sitemap')
                                        ->default(true),
                                    Toggle::make('purge_edge_cache')
                                        ->label('执行后清理 Cloudflare 边缘缓存')
                                        ->default(true),
                                ]),
                        ])
                        ->afterValidation(function (Get $get): void {
                            $parsed = $this->parseWizardInput($get);
                            if ($parsed['error'] !== null) {
                                Notification::make()->title('解析清单失败')->body($parsed['error'])->danger()->send();
                                throw new Halt;
                            }
                            if ($parsed['redirects'] === [] && $parsed['gones'] === []) {
                                Notification::make()->title('清单为空')->body('请至少输入 1 条有效的 301 或 410 URL。')->warning()->send();
                                throw new Halt;
                            }
                        }),

                    Step::make('预检确认')
                        ->description('核对冲突后再执行')
                        ->schema([
                            Placeholder::make('preview_report')
                                ->hiddenLabel()
                                ->content(function (Get $get): HtmlString {
                                    $parsed = $this->parseWizardInput($get);
                                    if ($parsed['error'] !== null) {
                                        return new HtmlString('<div style="color:#b91c1c;font-weight:600;">'.e($parsed['error']).'</div>');
                                    }

                                    $plan = app(UrlGovernanceService::class)->preview(
                                        $parsed['redirects'],
                                        $parsed['gones'],
                                        [
                                            'retire_content'   => (bool) $get('retire_content'),
                                            'validate_targets' => (bool) $get('validate_targets'),
                                            'rewrite_links'    => (bool) $get('rewrite_links'),
                                        ],
                                    );
                                    $plan['parse_warnings'] = $parsed['warnings'];

                                    return new HtmlString(view('nova-admin::filament.components.url-governance-preview', [
                                        'plan' => $plan,
                                    ])->render());
                                }),
                        ]),
                ])
                ->action(function (array $data): void {
                    $parsed = $this->parseInputFromArray($data);
                    if ($parsed['error'] !== null) {
                        Notification::make()->title('执行中止')->body($parsed['error'])->danger()->send();
                        throw new Halt;
                    }

                    $svc = app(UrlGovernanceService::class);
                    $options = [
                        'retire_content'   => (bool) ($data['retire_content'] ?? true),
                        'validate_targets' => (bool) ($data['validate_targets'] ?? true),
                        'rewrite_links'    => (bool) ($data['rewrite_links'] ?? true),
                        'rebuild_sitemap'  => (bool) ($data['rebuild_sitemap'] ?? true),
                        'purge_edge_cache' => (bool) ($data['purge_edge_cache'] ?? true),
                    ];

                    $plan = $svc->preview($parsed['redirects'], $parsed['gones'], $options);
                    if (! $plan['ok']) {
                        Notification::make()
                            ->title('预检存在阻断项，未执行变更')
                            ->body(implode('；', array_slice($plan['errors'], 0, 3)))
                            ->danger()
                            ->send();
                        throw new Halt;
                    }

                    $result = $svc->apply($parsed['redirects'], $parsed['gones'], $options);

                    // 清理临时上传文件
                    $uploaded = $this->extractUploadedPath($data['xlsx_file'] ?? null);
                    if ($uploaded !== null && Storage::disk('local')->exists($uploaded)) {
                        Storage::disk('local')->delete($uploaded);
                    }

                    $parts = [
                        "301 合并 {$result['redirect_count']} 条",
                        "410 下线 {$result['gone_count']} 条",
                    ];
                    if ($result['retired_301'] + $result['retired_410'] > 0) {
                        $parts[] = '下线内容 '.($result['retired_301'] + $result['retired_410']).' 条';
                    }
                    if ($result['link_rewrite_301'] + $result['link_rewrite_410'] > 0) {
                        $parts[] = "清理 {$result['link_rewrite_records']} 篇正文的 ".($result['link_rewrite_301'] + $result['link_rewrite_410']).' 条内链';
                    }
                    if ($result['sitemap_message']) {
                        $parts[] = $result['sitemap_message'];
                    }
                    $parts[] = $result['cdn_purged']
                        ? 'Cloudflare 缓存已清理'
                        : (app()->environment('local', 'testing') ? '本地环境跳过 CDN 清理' : 'CDN 清理跳过/失败（见日志）');

                    Notification::make()
                        ->title('批量 URL 治理已完成')
                        ->body(implode('；', $parts))
                        ->success()
                        ->persistent()
                        ->send();
                }),

            CreateAction::make()
                ->label('单篇 301 / 410')
                ->color('gray')
                ->outlined()
                ->modalHeading('单篇 301 合并 / 410 下线')
                ->modalWidth('2xl')
                ->schema([
                    TextInput::make('source_path')
                        ->label('源 URL 或路径')
                        ->placeholder('/old-article 或 https://example.com/old-article')
                        ->required()
                        ->maxLength(320)
                        ->columnSpanFull(),
                    Select::make('status_code')
                        ->label('处理动作')
                        ->options([
                            UrlRule::STATUS_REDIRECT => '301 永久重定向（合并）',
                            UrlRule::STATUS_GONE     => '410 永久下线（Gone）',
                        ])
                        ->default(UrlRule::STATUS_GONE)
                        ->required()
                        ->live()
                        ->native(false),
                    TextInput::make('target_path')
                        ->label('目标 URL 或路径')
                        ->placeholder('/target-article 或 https://example.com/target-article')
                        ->visible(fn (Get $get): bool => (int) $get('status_code') === UrlRule::STATUS_REDIRECT)
                        ->required(fn (Get $get): bool => (int) $get('status_code') === UrlRule::STATUS_REDIRECT)
                        ->maxLength(320),
                    TextInput::make('reason')
                        ->label('原因 / 备注')
                        ->placeholder('例如：重复内容合并 / 正文不足 750 词')
                        ->maxLength(255)
                        ->columnSpanFull(),
                    Section::make('联动选项（与批量治理一致）')
                        ->columns(2)
                        ->schema([
                            Toggle::make('retire_content')
                                ->label('同步下线站内对应内容（保留原发布日期）')
                                ->default($svc->hasContentAdapters())
                                ->disabled(! $svc->hasContentAdapters()),
                            Toggle::make('validate_targets')
                                ->label('校验 301 目标内容必须在线')
                                ->default($svc->hasContentAdapters())
                                ->disabled(! $svc->hasContentAdapters())
                                ->visible(fn (Get $get): bool => (int) $get('status_code') === UrlRule::STATUS_REDIRECT),
                            Toggle::make('rewrite_links')
                                ->label('清理保留正文内指向旧 URL 的站内链接')
                                ->default($svc->supportsLinkRewrite())
                                ->disabled(! $svc->supportsLinkRewrite()),
                            Toggle::make('rebuild_sitemap')
                                ->label('保存后重建 Sitemap')
                                ->default(true),
                            Toggle::make('purge_edge_cache')
                                ->label('保存后清理 Cloudflare 边缘缓存')
                                ->default(true),
                        ]),
                ])
                ->successNotification(null)
                ->using(function (array $data): UrlRule {
                    $svc = app(UrlGovernanceService::class);
                    $statusCode = (int) $data['status_code'];
                    $source = (string) $data['source_path'];
                    $target = $data['target_path'] ?? null;
                    $reason = $data['reason'] ?? null;

                    $redirects = $statusCode === UrlRule::STATUS_REDIRECT
                        ? [['source' => $source, 'target' => (string) $target, 'reason' => $reason]]
                        : [];
                    $gones = $statusCode === UrlRule::STATUS_GONE
                        ? [['source' => $source, 'reason' => $reason]]
                        : [];

                    $options = [
                        'retire_content'   => (bool) ($data['retire_content'] ?? true),
                        'validate_targets' => (bool) ($data['validate_targets'] ?? true),
                        'rewrite_links'    => (bool) ($data['rewrite_links'] ?? true),
                        'rebuild_sitemap'  => (bool) ($data['rebuild_sitemap'] ?? true),
                        'purge_edge_cache' => (bool) ($data['purge_edge_cache'] ?? true),
                    ];

                    $plan = $svc->preview($redirects, $gones, $options);
                    if (! $plan['ok']) {
                        Notification::make()
                            ->title('规则校验未通过')
                            ->body(implode('；', array_slice($plan['errors'], 0, 3)))
                            ->danger()
                            ->send();
                        throw new Halt;
                    }

                    $result = $svc->apply($redirects, $gones, $options);

                    $normalizedSource = UrlRule::normalizePath($source);
                    $rule = UrlRule::query()->where('source_path', $normalizedSource)->firstOrFail();

                    $parts = [$statusCode === UrlRule::STATUS_REDIRECT ? "已设置 301 → {$rule->target_path}" : '已设置 410 下线'];
                    if ($result['retired_301'] + $result['retired_410'] > 0) {
                        $parts[] = '已下线对应内容';
                    }
                    if ($result['flattened_history'] + $result['converted_history'] > 0) {
                        $parts[] = '联动更新历史规则 '.($result['flattened_history'] + $result['converted_history']).' 条';
                    }
                    if ($result['link_rewrite_301'] + $result['link_rewrite_410'] > 0) {
                        $parts[] = "清理 {$result['link_rewrite_records']} 篇正文的 ".($result['link_rewrite_301'] + $result['link_rewrite_410']).' 条内链';
                    }
                    if ($result['sitemap_message']) {
                        $parts[] = $result['sitemap_message'];
                    }
                    if ($options['purge_edge_cache']) {
                        $parts[] = $result['cdn_purged']
                            ? 'Cloudflare 缓存已清理'
                            : (app()->environment('local', 'testing') ? '本地环境跳过 CDN 清理' : 'CDN 清理跳过/失败（见日志）');
                    }

                    Notification::make()
                        ->title('单条 URL 规则已生效')
                        ->body(implode('；', $parts))
                        ->success()
                        ->send();

                    return $rule;
                }),
        ];
    }

    /** @return array{redirects: list<array>, gones: list<array>, warnings: list<string>, error: ?string} */
    protected function parseWizardInput(Get $get): array
    {
        return $this->parseInputFromArray([
            'mode'           => $get('mode'),
            'xlsx_file'      => $get('xlsx_file'),
            'redirects_text' => $get('redirects_text'),
            'gones_text'     => $get('gones_text'),
        ]);
    }

    /** @return array{redirects: list<array>, gones: list<array>, warnings: list<string>, error: ?string} */
    protected function parseInputFromArray(array $data): array
    {
        $parser = app(UrlGovernanceService::class)->parser();

        try {
            if (($data['mode'] ?? 'xlsx') !== 'text') {
                $file = $data['xlsx_file'] ?? null;
                $realPath = $this->resolveUploadedFilePath($file);
                if ($realPath === null) {
                    return ['redirects' => [], 'gones' => [], 'warnings' => [], 'error' => '请先上传有效的 .xlsx 文件。'];
                }

                return $parser->parseXlsx($realPath) + ['error' => null];
            }

            return $parser->parseText(
                (string) ($data['redirects_text'] ?? ''),
                (string) ($data['gones_text'] ?? ''),
            ) + ['error' => null];
        } catch (\Throwable $e) {
            return ['redirects' => [], 'gones' => [], 'warnings' => [], 'error' => $e->getMessage()];
        }
    }

    protected function resolveUploadedFilePath(mixed $file): ?string
    {
        if (is_array($file)) {
            $file = reset($file);
        }

        if ($file instanceof \Livewire\Features\SupportFileUploads\TemporaryUploadedFile) {
            return $file->getRealPath() ?: null;
        }

        if (is_string($file) && $file !== '') {
            if (is_file($file)) {
                return $file;
            }
            $diskPath = Storage::disk('local')->path($file);
            if (is_file($diskPath)) {
                return $diskPath;
            }
        }

        return null;
    }

    protected function extractUploadedPath(mixed $file): ?string
    {
        if (is_array($file)) {
            $file = reset($file);
        }

        return is_string($file) && $file !== '' ? $file : null;
    }
}
