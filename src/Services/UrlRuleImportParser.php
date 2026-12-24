<?php

namespace Inova\NovaAdmin\Services;

use Inova\NovaAdmin\Models\UrlRule;
use RuntimeException;
use SimpleXMLElement;
use ZipArchive;

/**
 * 解析 301 / 410 治理清单：
 * - 支持纯 PHP 解析 .xlsx（ZipArchive + SimpleXML，零额外 Composer 依赖）；
 * - 支持后台直接粘贴文本 / CSV。
 */
class UrlRuleImportParser
{
    /**
     * 解析 .xlsx 文件，自动识别「301 合并」与「410 下线」工作表。
     *
     * @return array{
     *     redirects: list<array{source: string, target: string, reason: ?string}>,
     *     gones: list<array{source: string, reason: ?string}>,
     *     warnings: list<string>
     * }
     */
    public function parseXlsx(string $filePath): array
    {
        if (! is_file($filePath)) {
            throw new RuntimeException("文件不存在：{$filePath}");
        }

        if (! class_exists(ZipArchive::class)) {
            throw new RuntimeException('当前 PHP 环境缺少 zip 扩展，无法解析 .xlsx 文件，请改用文本粘贴。');
        }

        $zip = new ZipArchive;
        if ($zip->open($filePath) !== true) {
            throw new RuntimeException('无法打开 .xlsx 文件，请确认文件未损坏且为标准 Excel 格式。');
        }

        try {
            $sharedStrings = $this->readSharedStrings($zip);
            $sheets = $this->readSheets($zip, $sharedStrings);
        } finally {
            $zip->close();
        }

        $redirects = [];
        $gones = [];
        $warnings = [];
        $matchedAnySheet = false;

        foreach ($sheets as $name => $rows) {
            if ($rows === []) {
                continue;
            }

            if (preg_match('/301|redirect|合并|重定向/iu', $name)) {
                $matchedAnySheet = true;
                $redirects = array_merge($redirects, $this->extractRedirectsFromSheet($rows));
            } elseif (preg_match('/410|gone|下线|删除/iu', $name)) {
                $matchedAnySheet = true;
                $gones = array_merge($gones, $this->extractGonesFromSheet($rows));
            }
        }

        // 若工作表名未含 301/410 关键词，尝试按第一张表做通用三列解析（旧URL / 目标URL或410 / 原因）
        if (! $matchedAnySheet && $sheets !== []) {
            $firstRows = reset($sheets);
            foreach ($firstRows as $idx => $row) {
                $colA = trim((string) ($row['A'] ?? ''));
                $colB = trim((string) ($row['B'] ?? ''));
                $colC = trim((string) ($row['C'] ?? ''));
                if ($colA === '' || ($idx === 0 && ! $this->looksLikeUrlOrPath($colA))) {
                    continue;
                }
                if ($colB === '' || strcasecmp($colB, '410') === 0 || strcasecmp($colB, 'gone') === 0) {
                    $gones[] = ['source' => $colA, 'reason' => $colC !== '' ? $colC : null];
                } elseif ($this->looksLikeUrlOrPath($colB)) {
                    $redirects[] = ['source' => $colA, 'target' => $colB, 'reason' => $colC !== '' ? $colC : null];
                } elseif ($this->looksLikeUrlOrPath($colC)) {
                    $redirects[] = ['source' => $colA, 'target' => $colC, 'reason' => null];
                }
            }
            if ($redirects === [] && $gones === []) {
                $warnings[] = '未找到名称含「301」或「410」的工作表，也未能从首表识别出有效 URL。';
            }
        }

        return [
            'redirects' => $redirects,
            'gones'     => $gones,
            'warnings'  => $warnings,
        ];
    }

    /**
     * 解析后台粘贴的文本 / CSV：
     * - 301 每行支持：旧URL -> 新URL / 旧URL => 新URL / 旧URL,新URL / 旧URL\t新URL / 空格分隔
     * - 410 每行支持：URL 或 URL,原因 / URL\t原因 / URL | 原因
     *
     * @return array{
     *     redirects: list<array{source: string, target: string, reason: ?string}>,
     *     gones: list<array{source: string, reason: ?string}>,
     *     warnings: list<string>
     * }
     */
    public function parseText(string $redirectsText = '', string $gonesText = ''): array
    {
        $redirects = [];
        $gones = [];
        $warnings = [];

        foreach ($this->splitLines($redirectsText) as $lineNum => $line) {
            $parts = preg_split('/\s*(?:->|=>|\t|,)\s*|\s+/u', $line, 3);
            $source = trim((string) ($parts[0] ?? ''));
            $target = trim((string) ($parts[1] ?? ''));
            $reason = trim((string) ($parts[2] ?? ''));

            if ($source === '' || ! $this->looksLikeUrlOrPath($source)) {
                if ($lineNum === 0 && ! $this->looksLikeUrlOrPath($source)) {
                    continue; // 跳过表头
                }
                $warnings[] = "301 第 ".($lineNum + 1)." 行无法识别源 URL：{$line}";
                continue;
            }

            if ($target === '' || ! $this->looksLikeUrlOrPath($target)) {
                $warnings[] = "301 第 ".($lineNum + 1)." 行缺少有效目标 URL：{$line}";
                continue;
            }

            $redirects[] = [
                'source' => $source,
                'target' => $target,
                'reason' => $reason !== '' ? $reason : null,
            ];
        }

        foreach ($this->splitLines($gonesText) as $lineNum => $line) {
            $parts = preg_split('/\s*(?:\t|,|\|)\s*/u', $line, 2);
            $source = trim((string) ($parts[0] ?? ''));
            $reason = trim((string) ($parts[1] ?? ''));

            if ($source === '' || ! $this->looksLikeUrlOrPath($source)) {
                if ($lineNum === 0 && ! $this->looksLikeUrlOrPath($source)) {
                    continue;
                }
                $warnings[] = "410 第 ".($lineNum + 1)." 行无法识别 URL：{$line}";
                continue;
            }

            $gones[] = [
                'source' => $source,
                'reason' => $reason !== '' ? $reason : null,
            ];
        }

        return [
            'redirects' => $redirects,
            'gones'     => $gones,
            'warnings'  => $warnings,
        ];
    }

    /** @return list<string> */
    protected function splitLines(string $text): array
    {
        $rawLines = preg_split('/\r\n|\r|\n/', trim($text)) ?: [];
        $lines = [];
        foreach ($rawLines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                continue;
            }
            $lines[] = $trimmed;
        }

        return $lines;
    }

    /**
     * @param  list<array<string, string>>  $rows
     * @return list<array{source: string, target: string, reason: ?string}>
     */
    protected function extractRedirectsFromSheet(array $rows): array
    {
        $header = $rows[0] ?? [];
        $hasHeader = ! $this->looksLikeUrlOrPath((string) ($header['A'] ?? ''));
        $dataRows = $hasHeader ? array_slice($rows, 1) : $rows;

        // 优先从表头定位目标列，其次从首行数据判断（兼容 A=旧URL, B=旧标题, C=目标URL 或 A=旧URL, B=目标URL）
        $targetCol = null;
        $reasonCol = null;
        if ($hasHeader) {
            foreach ($header as $col => $label) {
                if ($col === 'A') {
                    continue;
                }
                if ($targetCol === null && preg_match('/跳|target|new|目标|保留.*url|to/iu', $label)) {
                    $targetCol = $col;
                } elseif ($reasonCol === null && preg_match('/原因|reason|备注|note/iu', $label)) {
                    $reasonCol = $col;
                }
            }
        }

        if ($targetCol === null && isset($dataRows[0])) {
            foreach ($dataRows[0] as $col => $val) {
                if ($col !== 'A' && $this->looksLikeUrlOrPath($val)) {
                    $targetCol = $col;
                    break;
                }
            }
        }
        $targetCol ??= 'B';

        $items = [];
        foreach ($dataRows as $row) {
            $source = trim((string) ($row['A'] ?? ''));
            $target = trim((string) ($row[$targetCol] ?? ''));
            if ($source === '' || $target === '' || ! $this->looksLikeUrlOrPath($source) || ! $this->looksLikeUrlOrPath($target)) {
                continue;
            }
            $reason = $reasonCol !== null ? trim((string) ($row[$reasonCol] ?? '')) : '';
            $items[] = [
                'source' => $source,
                'target' => $target,
                'reason' => $reason !== '' ? $reason : null,
            ];
        }

        return $items;
    }

    /**
     * @param  list<array<string, string>>  $rows
     * @return list<array{source: string, reason: ?string}>
     */
    protected function extractGonesFromSheet(array $rows): array
    {
        $header = $rows[0] ?? [];
        $hasHeader = ! $this->looksLikeUrlOrPath((string) ($header['A'] ?? ''));
        $dataRows = $hasHeader ? array_slice($rows, 1) : $rows;

        $reasonCol = null;
        if ($hasHeader) {
            foreach ($header as $col => $label) {
                if ($col !== 'A' && preg_match('/原因|reason|备注|note/iu', $label)) {
                    $reasonCol = $col;
                    break;
                }
            }
        }

        $items = [];
        foreach ($dataRows as $row) {
            $source = trim((string) ($row['A'] ?? ''));
            if ($source === '' || ! $this->looksLikeUrlOrPath($source)) {
                continue;
            }
            $reason = $reasonCol !== null ? trim((string) ($row[$reasonCol] ?? '')) : '';
            $items[] = [
                'source' => $source,
                'reason' => $reason !== '' ? $reason : null,
            ];
        }

        return $items;
    }

    protected function looksLikeUrlOrPath(string $value): bool
    {
        $v = trim($value);
        if ($v === '' || preg_match('/\s/', $v)) {
            return false;
        }

        return str_starts_with($v, '/') || preg_match('#^https?://#i', $v) === 1;
    }

    /** @return list<string> */
    protected function readSharedStrings(ZipArchive $zip): array
    {
        $xml = $zip->getFromName('xl/sharedStrings.xml');
        if (! is_string($xml) || $xml === '') {
            return [];
        }

        $root = @simplexml_load_string($xml);
        if (! $root instanceof SimpleXMLElement) {
            return [];
        }

        $root->registerXPathNamespace('m', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
        $strings = [];
        foreach ($root->xpath('//m:si') ?: [] as $si) {
            $si->registerXPathNamespace('m', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
            $parts = [];
            foreach ($si->xpath('.//m:t') ?: [] as $t) {
                $parts[] = (string) $t;
            }
            $strings[] = implode('', $parts);
        }

        return $strings;
    }

    /**
     * @param  list<string>  $sharedStrings
     * @return array<string, list<array<string, string>>>
     */
    protected function readSheets(ZipArchive $zip, array $sharedStrings): array
    {
        $wbXml = $zip->getFromName('xl/workbook.xml');
        $relsXml = $zip->getFromName('xl/_rels/workbook.xml.rels');
        if (! is_string($wbXml) || ! is_string($relsXml)) {
            return [];
        }

        $wb = @simplexml_load_string($wbXml);
        $rels = @simplexml_load_string($relsXml);
        if (! $wb instanceof SimpleXMLElement || ! $rels instanceof SimpleXMLElement) {
            return [];
        }

        $relMap = [];
        foreach ($rels->children() as $rel) {
            $id = (string) ($rel['Id'] ?? '');
            $target = ltrim((string) ($rel['Target'] ?? ''), '/');
            if ($id !== '' && $target !== '') {
                $relMap[$id] = str_starts_with($target, 'xl/') ? $target : 'xl/'.$target;
            }
        }

        $wb->registerXPathNamespace('m', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
        $sheets = [];
        foreach ($wb->xpath('//m:sheet') ?: [] as $sheetEl) {
            $name = (string) ($sheetEl['name'] ?? '');
            $rAttrs = $sheetEl->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships');
            $rid = (string) ($rAttrs['id'] ?? '');
            $path = $relMap[$rid] ?? null;
            if ($name === '' || $path === null) {
                continue;
            }

            $sheetXml = $zip->getFromName($path);
            if (! is_string($sheetXml)) {
                continue;
            }

            $sheets[$name] = $this->parseWorksheetXml($sheetXml, $sharedStrings);
        }

        return $sheets;
    }

    /**
     * @param  list<string>  $sharedStrings
     * @return list<array<string, string>>
     */
    protected function parseWorksheetXml(string $xml, array $sharedStrings): array
    {
        $root = @simplexml_load_string($xml);
        if (! $root instanceof SimpleXMLElement) {
            return [];
        }

        $root->registerXPathNamespace('m', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
        $rows = [];

        foreach ($root->xpath('//m:sheetData/m:row') ?: [] as $rowEl) {
            $rowEl->registerXPathNamespace('m', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
            $vals = [];
            foreach ($rowEl->xpath('m:c') ?: [] as $cell) {
                $ref = (string) ($cell['r'] ?? '');
                $col = (string) preg_replace('/[^A-Z]/i', '', $ref);
                if ($col === '') {
                    continue;
                }
                $type = (string) ($cell['t'] ?? '');
                $cell->registerXPathNamespace('m', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
                $vNodes = $cell->xpath('m:v') ?: [];
                if ($vNodes !== []) {
                    $raw = (string) $vNodes[0];
                    $vals[$col] = $type === 's' ? ($sharedStrings[(int) $raw] ?? '') : $raw;
                } else {
                    $tNodes = $cell->xpath('m:is//m:t') ?: [];
                    $parts = array_map(static fn ($t) => (string) $t, $tNodes);
                    $vals[$col] = implode('', $parts);
                }
            }
            if ($vals !== []) {
                $rows[] = $vals;
            }
        }

        return $rows;
    }

    /** 便于调用方直接测试规范化。 */
    public static function normalize(string $input): ?string
    {
        return UrlRule::normalizePath($input);
    }
}
