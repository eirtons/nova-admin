@php
    $errors = $plan['errors'] ?? [];
    $warnings = array_merge($plan['parse_warnings'] ?? [], $plan['warnings'] ?? []);
@endphp

<div style="display:flex;flex-direction:column;gap:14px;font-size:0.9rem;">
    @if ($errors !== [])
        <div style="padding:12px 14px;border-radius:8px;border:1px solid #fca5a5;background:#fef2f2;color:#991b1b;">
            <div style="font-weight:600;margin-bottom:6px;">预检发现 {{ count($errors) }} 项阻断错误（修复前禁止执行）：</div>
            <ul style="margin:0;padding-left:18px;display:flex;flex-direction:column;gap:4px;">
                @foreach (array_slice($errors, 0, 12) as $err)
                    <li>{{ $err }}</li>
                @endforeach
                @if (count($errors) > 12)
                    <li>… 其余 {{ count($errors) - 12 }} 项已省略</li>
                @endif
            </ul>
        </div>
    @else
        <div style="padding:12px 14px;border-radius:8px;border:1px solid #86efac;background:#f0fdf4;color:#166534;font-weight:600;">
            预检通过，无冲突项，可点击下方「确认执行」一次性落库并更新 Sitemap / CDN。
        </div>
    @endif

    <div style="display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:10px;">
        <div style="padding:12px;border-radius:8px;border:1px solid #e5e7eb;background:#f9fafb;">
            <div style="font-size:0.78rem;color:#6b7280;">301 合并</div>
            <div style="font-size:1.35rem;font-weight:700;color:#b45309;">{{ $plan['redirect_count'] }} 条</div>
            <div style="font-size:0.78rem;color:#4b5563;margin-top:4px;">
                @if ($plan['has_content_adapters'])
                    命中站内内容 {{ $plan['matched_301_sources'] }} 篇 · 拍平历史链 {{ $plan['flatten_history_301'] }} 条
                @else
                    拍平历史链 {{ $plan['flatten_history_301'] }} 条
                @endif
            </div>
        </div>

        <div style="padding:12px;border-radius:8px;border:1px solid #e5e7eb;background:#f9fafb;">
            <div style="font-size:0.78rem;color:#6b7280;">410 下线</div>
            <div style="font-size:1.35rem;font-weight:700;color:#b91c1c;">{{ $plan['gone_count'] }} 条</div>
            <div style="font-size:0.78rem;color:#4b5563;margin-top:4px;">
                @if ($plan['has_content_adapters'])
                    命中站内内容 {{ $plan['matched_410_sources'] }} 篇 · 历史旧链转 410：{{ $plan['convert_history_410'] }} 条
                @else
                    历史旧链转 410：{{ $plan['convert_history_410'] }} 条
                @endif
            </div>
        </div>

        <div style="padding:12px;border-radius:8px;border:1px solid #e5e7eb;background:#f9fafb;">
            <div style="font-size:0.78rem;color:#6b7280;">保留正文内链清理</div>
            <div style="font-size:1.35rem;font-weight:700;color:#1d4ed8;">{{ $plan['link_rewrite_301'] + $plan['link_rewrite_410'] }} 条</div>
            <div style="font-size:0.78rem;color:#4b5563;margin-top:4px;">
                涉及 {{ $plan['link_rewrite_records'] }} 篇（改指向 {{ $plan['link_rewrite_301'] }} · 去链留文 {{ $plan['link_rewrite_410'] }}）
            </div>
        </div>
    </div>

    @if ($warnings !== [])
        <div style="padding:10px 14px;border-radius:8px;border:1px solid #fde68a;background:#fffbeb;color:#92400e;">
            <div style="font-weight:600;margin-bottom:4px;">提示（{{ count($warnings) }}）：</div>
            <ul style="margin:0;padding-left:18px;">
                @foreach (array_slice($warnings, 0, 8) as $warn)
                    <li>{{ $warn }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    @if (($plan['redirects'] ?? []) !== [])
        <div>
            <div style="font-weight:600;margin-bottom:6px;">301 合并样本（前 5 条）</div>
            <div style="border:1px solid #e5e7eb;border-radius:6px;overflow:hidden;">
                @foreach (array_slice($plan['redirects'], 0, 5) as $r)
                    <div style="padding:6px 10px;border-bottom:1px solid #f3f4f6;font-family:ui-monospace,monospace;font-size:0.78rem;word-break:break-all;">
                        {{ $r['source'] }} <strong style="color:#b45309;">→</strong> {{ $r['target'] }}
                    </div>
                @endforeach
            </div>
        </div>
    @endif

    @if (($plan['gones'] ?? []) !== [])
        <div>
            <div style="font-weight:600;margin-bottom:6px;">410 下线样本（前 5 条）</div>
            <div style="border:1px solid #e5e7eb;border-radius:6px;overflow:hidden;">
                @foreach (array_slice($plan['gones'], 0, 5) as $g)
                    <div style="padding:6px 10px;border-bottom:1px solid #f3f4f6;font-family:ui-monospace,monospace;font-size:0.78rem;word-break:break-all;">
                        {{ $g['source'] }}
                        @if (! empty($g['reason']))
                            <span style="color:#6b7280;">（{{ $g['reason'] }}）</span>
                        @endif
                    </div>
                @endforeach
            </div>
        </div>
    @endif
</div>
