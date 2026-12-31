<?php

namespace Inova\NovaAdmin\Filament\Resources;

use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Exceptions\Halt;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\LazyCollection;
use Inova\NovaAdmin\Filament\Pages\SiteOpsPage;
use Inova\NovaAdmin\Filament\Resources\UrlRuleResource\Pages;
use Inova\NovaAdmin\Models\UrlRule;
use Inova\NovaAdmin\Services\UrlGovernanceService;
use UnitEnum;

class UrlRuleResource extends Resource
{
    protected static ?string $model = UrlRule::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowsRightLeft;

    protected static string|UnitEnum|null $navigationGroup = '系统';

    protected static ?int $navigationSort = 4;

    protected static ?string $navigationLabel = '301 / 410 管理';

    protected static ?string $modelLabel = '301 / 410 记录';

    protected static ?string $pluralModelLabel = '301 / 410 下线管理';

    protected static ?string $slug = 'url-rules';

    public static function getNavigationGroup(): ?string
    {
        return config('nova-admin.navigation.groups.system', '系统');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('source_path')
                ->label('源 URL 或路径')
                ->placeholder('/old-article 或 https://example.com/old-article')
                ->required()
                ->disabled(fn (?UrlRule $record): bool => $record !== null)
                ->helperText(fn (?UrlRule $record): ?string => $record !== null
                    ? '更换源路径或需联动下线/清理内链请先撤销后重新单篇处理'
                    : null)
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
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->emptyStateHeading('暂无 301 / 410 记录')
            ->emptyStateDescription('点击右上角「导入 Excel / 批量处理」上传清单，生效后的 301 / 410 记录会自动显示在这里。')
            ->columns([
                TextColumn::make('source_path')
                    ->label('旧路径')
                    ->searchable()
                    ->copyable()
                    ->limit(65),
                TextColumn::make('status_code')
                    ->label('处理方式')
                    ->badge()
                    ->formatStateUsing(fn (int $state): string => $state === UrlRule::STATUS_REDIRECT ? '301 合并' : '410 下线')
                    ->color(fn (int $state): string => $state === UrlRule::STATUS_REDIRECT ? 'warning' : 'danger')
                    ->sortable(),
                TextColumn::make('target_path')
                    ->label('跳转到')
                    ->placeholder('—')
                    ->searchable()
                    ->limit(55),
                TextColumn::make('reason')
                    ->label('原因')
                    ->placeholder('—')
                    ->limit(36)
                    ->toggleable(),
                TextColumn::make('updated_at')
                    ->label('生效时间')
                    ->dateTime('m-d H:i')
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('status_code')
                    ->label('处理方式')
                    ->options([
                        UrlRule::STATUS_REDIRECT => '301 合并',
                        UrlRule::STATUS_GONE     => '410 下线',
                    ]),
            ])
            ->recordActions([
                EditAction::make()
                    ->using(function (UrlRule $record, array $data): UrlRule {
                        try {
                            $rule = app(UrlGovernanceService::class)->saveRule(
                                sourceInput: (string) $record->source_path,
                                statusCode: (int) $data['status_code'],
                                targetInput: $data['target_path'] ?? null,
                                reason: $data['reason'] ?? null,
                                ignoreId: $record->id,
                            );
                        } catch (\RuntimeException $e) {
                            Notification::make()->title('保存失败')->body($e->getMessage())->danger()->send();
                            throw new Halt;
                        }

                        if (SiteOpsPage::shouldShowRebuildSitemap()) {
                            SiteOpsPage::runRebuildSitemap(purgeEdgeCache: false);
                        }

                        return $rule;
                    }),
                DeleteAction::make()
                    ->label('撤销')
                    ->modalHeading('撤销该条 301 / 410 记录')
                    ->modalDescription(fn (): string => app(UrlGovernanceService::class)->supportsRestore()
                        ? '撤销后网站不再对该旧路径返回 301/410，并自动重建 Sitemap 与清理缓存；勾选下方开关可同步恢复站内对应内容。'
                        : '撤销后网站不再对该旧路径返回 301/410，并自动重建 Sitemap 与清理缓存；已下线内容不会自动恢复。')
                    ->schema(fn (): array => app(UrlGovernanceService::class)->supportsRestore()
                        ? [Toggle::make('restore_content')->label('同步恢复站内对应内容')->default(true)]
                        : [])
                    ->successNotification(null)
                    ->using(function (UrlRule $record, array $data): bool {
                        $result = app(UrlGovernanceService::class)->revokeRules([$record], [
                            'restore_content'  => (bool) ($data['restore_content'] ?? false),
                            'rebuild_sitemap'  => true,
                            'purge_edge_cache' => true,
                        ]);

                        if ($result['revoked'] === 0) {
                            return false;
                        }

                        $parts = ['已撤销该条记录'];
                        if ($result['restored'] > 0) {
                            $parts[] = '已恢复站内对应内容';
                        }
                        if ($result['sitemap_message']) {
                            $parts[] = $result['sitemap_message'];
                        }
                        $parts[] = 'CDN 清理已排队';

                        Notification::make()
                            ->title('撤销完成')
                            ->body(implode('；', $parts))
                            ->success()
                            ->send();

                        return true;
                    }),
            ])
            ->toolbarActions([
                DeleteBulkAction::make()
                    ->label('批量撤销')
                    ->modalHeading('批量撤销 301 / 410 记录')
                    ->modalDescription(fn (): string => app(UrlGovernanceService::class)->supportsRestore()
                        ? '撤销后网站不再对所选旧路径返回 301/410，并自动重建 Sitemap 与清理缓存；勾选下方开关可同步恢复站内对应内容。'
                        : '撤销后网站不再对所选旧路径返回 301/410，并自动重建 Sitemap 与清理缓存；已下线内容不会自动恢复。')
                    ->schema(fn (): array => app(UrlGovernanceService::class)->supportsRestore()
                        ? [Toggle::make('restore_content')->label('同步恢复站内对应内容')->default(true)]
                        : [])
                    ->successNotification(null)
                    ->using(function (EloquentCollection|Collection|LazyCollection $records, array $data): void {
                        $result = app(UrlGovernanceService::class)->revokeRules($records, [
                            'restore_content'  => (bool) ($data['restore_content'] ?? false),
                            'rebuild_sitemap'  => true,
                            'purge_edge_cache' => true,
                        ]);

                        if ($result['revoked'] === 0) {
                            return;
                        }

                        $parts = ["已撤销 {$result['revoked']} 条记录"];
                        if ($result['restored'] > 0) {
                            $parts[] = "恢复站内内容 {$result['restored']} 条";
                        }
                        if ($result['sitemap_message']) {
                            $parts[] = $result['sitemap_message'];
                        }
                        $parts[] = 'CDN 清理已排队';

                        Notification::make()
                            ->title('批量撤销完成')
                            ->body(implode('；', $parts))
                            ->success()
                            ->send();
                    }),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListUrlRules::route('/'),
        ];
    }
}
