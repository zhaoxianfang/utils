<?php

/**
 * ============================================================================
 * Excel 复杂表格数据处理与智能识别引擎
 * ============================================================================
 *
 * 在 Import / Structured 的读取结果之上，提供面向真实业务表格的识别与加工能力：
 * 表头自动定位、列类型推断、数据画像、清洗去重、条件筛选、多列排序、
 * 分组聚合、透视/逆透视、多表关联、差异比对、行列拆分与结构化互转。
 *
 * 所有计算均为纯 PHP 内存实现，不使用 eval，不写服务器临时文件；
 * 对行数、单元格数、正则长度设有硬上限，避免恶意大表造成内存与 CPU 耗尽。
 *
 * @package     zxf\Utils\Office\Excel
 */

declare(strict_types=1);

namespace zxf\Utils\Office\Excel;

use InvalidArgumentException;
use zxf\Utils\Office\OfficeUtil;

/**
 * 复杂表格数据处理与识别引擎
 */
final class DataTable
{
    /** @var int 单次处理允许的最大单元格数，防止内存耗尽 */
    public const MAX_CELLS = 500000;

    /** @var int 单次处理允许的最大行数 */
    public const MAX_ROWS = 100000;

    /** @var int 正则表达式最大长度，防止 ReDoS */
    public const MAX_REGEX_LENGTH = 200;

    /** @var array<int,string> 支持的聚合函数 */
    public const AGGREGATES = ['sum', 'avg', 'count', 'count_distinct', 'min', 'max', 'first', 'last', 'median'];

    /** @var array<int,string> 支持的筛选运算符 */
    public const OPERATORS = ['eq', 'ne', 'gt', 'gte', 'lt', 'lte', 'between', 'in', 'not_in',
        'contains', 'not_contains', 'starts_with', 'ends_with', 'regex', 'empty', 'not_empty'];

    /** @var array<string,bool> 已校验正则缓存（上限 64 条，避免大表重复编译） */
    private static array $regexCache = [];

    /**
     * 从文件读取并识别/处理表格（支持 .xlsx / .xlsm / .csv）
     *
     * @param  string  $filePath  文件路径
     * @param  array<string,mixed>  $options  clean / detect / transform 等选项；
     * 可用键：sheet（表名或序号）、header（bool，默认自动识别）、
     * clean（bool，默认 false）、detect_types（bool，默认 false）、
     * skip_empty_rows / trim / dedupe / normalization / encoding / delimiter 等
     * @return array<string,mixed> headers / rows / types / header_row / stats
     */
    public static function fromFile(string $filePath, array $options = []): array
    {
        $sheet = $options['sheet'] ?? 0;
        $raw = Excel::rows($filePath, $sheet, $options);
        $raw = self::toList($raw);

        return self::analyze($raw, $options);
    }

    /**
     * 完整数据识别与画像：表头定位、类型推断、统计摘要与异常值
     *
     * @param  array<int,array<int|string,mixed>>  $rows  原始二维表
     * @param  array<string,mixed>  $options  header / clean / detect_types / max_rows 等
     * @return array<string,mixed>
     */
    public static function analyze(array $rows, array $options = []): array
    {
        $rows = self::toList($rows);
        self::guardSize($rows);
        if (($options['clean'] ?? false) === true) {
            $rows = self::clean($rows, $options);
        }
        $headerInfo = self::detectHeader($rows, $options);
        $headerRow = $headerInfo['row'];
        $header = $headerInfo['headers'];
        $data = [];
        for ($i = $headerRow + 1, $n = count($rows); $i < $n; $i++) {
            $row = self::toList([$rows[$i]])[0] ?? [];
            $assoc = [];
            foreach ($header as $col => $name) {
                $assoc[$name] = $row[$col] ?? null;
            }
            $data[] = $assoc;
        }

        $types = ($options['detect_types'] ?? true) === false ? [] : self::inferTypes($data, $header);
        $stats = self::summarize($data, $header, $types);

        return [
            'header_row' => $headerRow,
            'headers' => $header,
            'rows' => $data,
            'types' => $types,
            'stats' => $stats,
            'row_count' => count($data),
            'column_count' => count($header),
        ];
    }

    /**
     * 自动识别表头行（支持多行合并表头与统计评分）
     *
     * 评分维度：非空率、字符串占比、列值类型一致性、与相邻行差异度、
     * 是否包含典型表头关键词（名称/编号/金额/日期等）。
     *
     * @param  array<int,array<int|string,mixed>>  $rows  原始二维表
     * @param  array<string,mixed>  $options  max_scan（默认 10）、header（显式指定行号）、
     * merged_headers（是否合并多行表头，默认 true）
     * @return array{row:int,headers:array<int,string>,confidence:float,merged:bool,score:float}
     */
    public static function detectHeader(array $rows, array $options = []): array
    {
        $rows = self::toList($rows);
        self::guardSize($rows);
        if ($rows === []) {
            return ['row' => -1, 'headers' => [], 'confidence' => 0.0, 'merged' => false, 'score' => 0.0];
        }
        if (array_key_exists('header', $options) && $options['header'] !== null && $options['header'] !== false) {
            $row = max(0, min(count($rows) - 1, (int) $options['header']));
            $headers = self::uniqueHeaders(array_map(static fn ($v): string => self::stringify($v), $rows[$row]));

            return ['row' => $row, 'headers' => $headers, 'confidence' => 1.0, 'merged' => false, 'score' => 1.0];
        }

        $maxScan = max(1, min(50, (int) ($options['max_scan'] ?? 10)));
        $limit = min(count($rows), $maxScan);
        $maxCols = 0;
        for ($i = 0; $i < $limit; $i++) {
            $maxCols = max($maxCols, count($rows[$i]));
        }
        $bestRow = 0;
        $bestScore = -1.0;
        $keyword = '/(名称|编号|序号|日期|时间|金额|数量|单价|合计|单位|姓名|电话|地址|类型|状态|备注|合计|总计|code|name|date|amount|price|qty|id|total|status)/iu';

        for ($i = 0; $i < $limit; $i++) {
            $row = $rows[$i];
            $filled = 0;
            $textCount = 0;
            $keywordHits = 0;
            $unique = [];
            foreach ($row as $value) {
                $text = trim(self::stringify($value));
                if ($text !== '') {
                    $filled++;
                    $unique[$text] = true;
                    if (self::looksNumeric($text)) {
                        $textCount++;
                    }
                    if (preg_match($keyword, $text) === 1) {
                        $keywordHits++;
                    }
                }
            }
            if ($filled === 0) {
                continue;
            }
            $next = $rows[$i + 1] ?? [];
            $nextFilled = 0;
            foreach ($next as $value) {
                if (trim(self::stringify($value)) !== '') {
                    $nextFilled++;
                }
            }
            $nonEmptyRate = $filled / max(1, $maxCols);
            $textRatio = ($filled - $textCount) / $filled;
            $distinctRatio = count($unique) / $filled;
            $keywordRatio = min(1.0, $keywordHits / max(1, $filled));
            $nextRate = $next === [] ? 0.6 : min(1.0, $nextFilled / max(1, $maxCols));
            $score = $nonEmptyRate * 0.25 + $textRatio * 0.25 + $distinctRatio * 0.15
                + $keywordRatio * 0.20 + $nextRate * 0.15;
            if ($score > $bestScore) {
                $bestScore = $score;
                $bestRow = $i;
            }
        }

        $headers = [];
        $merged = false;
        $mergedOption = (bool) ($options['merged_headers'] ?? true);
        if ($mergedOption && $bestRow > 0 && $bestScore >= 0.55) {
            // 上方存在短标题行或分组行时，合并相邻表头候选行
            $prev = $rows[$bestRow - 1];
            $prevFilled = 0;
            foreach ($prev as $value) {
                if (trim(self::stringify($value)) !== '') {
                    $prevFilled++;
                }
            }
            // 仅当上方存在多列分组表头（至少 2 个有值单元格且少于表头列数）时才合并，避免误并单行大标题
            $prevShort = $prevFilled >= 2 && $prevFilled < max(1, count($rows[$bestRow]));
            if ($prevShort) {
                $merged = true;
                $upper = array_map(static fn ($v): string => trim(self::stringify($v)), $prev);
                $lower = array_map(static fn ($v): string => trim(self::stringify($v)), $rows[$bestRow]);
                $span = count($upper) >= count($lower) ? $upper : $lower;
                for ($col = 0; $col < max(count($upper), count($lower)); $col++) {
                    $partA = trim((string) ($upper[$col] ?? ''));
                    $partB = trim((string) ($lower[$col] ?? ''));
                    $headers[$col] = $partA !== '' && $partB !== '' && $partA !== $partB
                        ? $partA.' / '.$partB : ($partB !== '' ? $partB : $partA);
                }
            }
        }
        if ($headers === []) {
            $headers = array_map(static fn ($v): string => trim(self::stringify($v)), $rows[$bestRow]);
        }
        $headers = self::uniqueHeaders($headers);

        return [
            'row' => $bestRow,
            'headers' => $headers,
            'confidence' => round(max(0.0, min(1.0, $bestScore)), 4),
            'merged' => $merged,
            'score' => round($bestScore, 4),
        ];
    }

    /**
     * 推断每列数据类型（保留超长数字字符串原始精度）
     *
     * @param  array<int,array<string,mixed>>  $rows  关联数组行
     * @param  array<int,string>|null  $columns  列名列表；null 时取首行键
     * @return array<string,array<string,mixed>> 列名 => ['type'=>, 'confidence'=>, 'counts'=>, 'non_empty'=>, 'samples'=>]
     */
    public static function inferTypes(array $rows, ?array $columns = null): array
    {
        if ($columns === null) {
            $columns = ($rows[0] ?? []) !== [] ? array_keys((array) $rows[0]) : [];
        }
        $detectors = [
            'idcard' => static fn (string $s): bool => preg_match('/^\d{17}[\dXx]$/', $s) === 1,
            'email' => static fn (string $s): bool => filter_var($s, FILTER_VALIDATE_EMAIL) !== false,
            'url' => static fn (string $s): bool => filter_var($s, FILTER_VALIDATE_URL) !== false
                && preg_match('/^https?:\/\//i', $s) === 1,
            'uuid' => static fn (string $s): bool => preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $s) === 1,
            'ip' => static fn (string $s): bool => filter_var($s, FILTER_VALIDATE_IP) !== false,
            'phone' => static fn (string $s): bool => preg_match('/^1[3-9]\d{9}$/', $s) === 1,
            'datetime' => static fn (string $s): bool => self::isDateTimeText($s, true),
            'date' => static fn (string $s): bool => self::isDateTimeText($s, false),
            'time' => static fn (string $s): bool => preg_match('/^\d{1,2}:\d{2}(:\d{2})?$/', $s) === 1,
            'percent' => static fn (string $s): bool => preg_match('/^-?\d+(?:\.\d+)?\s*%$/', $s) === 1,
            'currency' => static fn (string $s): bool => preg_match('/^[¥$€£]\s*-?\d[\d,]*(?:\.\d+)?$/u', $s) === 1,
            'bool' => static fn (string $s): bool => in_array(strtolower($s), ['true', 'false', 'yes', 'no', '是', '否', 'y', 'n'], true),
            'bigint' => static fn (string $s): bool => preg_match('/^-?\d{16,}$/', $s) === 1,
            'int' => static fn (string $s): bool => preg_match('/^-?\d{1,15}$/', $s) === 1,
            'float' => static fn (string $s): bool => is_numeric($s) && str_contains($s, '.'),
            'text' => static fn (string $s): bool => $s !== '',
        ];
        $result = [];
        foreach ($columns as $column) {
            $column = (string) $column;
            $counts = array_fill_keys(array_keys($detectors), 0);
            $samples = [];
            $nonEmpty = 0;
            foreach ($rows as $row) {
                $raw = is_array($row) ? ($row[$column] ?? null) : null;
                if ($raw === null || $raw === '') {
                    continue;
                }
                $nonEmpty++;
                if (count($samples) < 5) {
                    $samples[] = is_scalar($raw) ? (string) $raw : gettype($raw);
                }
                if (is_bool($raw)) {
                    $counts['bool']++;

                    continue;
                }
                if (is_int($raw)) {
                    $counts[abs($raw) > 999999999999999 ? 'bigint' : 'int']++;

                    continue;
                }
                if (is_float($raw)) {
                    $counts['float']++;

                    continue;
                }
                $text = trim(self::stringify($raw));
                if ($text === '') {
                    $nonEmpty--;

                    continue;
                }
                foreach ($detectors as $name => $fn) {
                    if ($fn($text)) {
                        $counts[$name]++;
                        if ($name !== 'text') {
                            break;
                        }
                    }
                }
            }
            $type = 'empty';
            $confidence = 0.0;
            if ($nonEmpty > 0) {
                $score = $counts;
                $score['text'] = 0;
                arsort($score);
                $type = (string) array_key_first($score);
                $confidence = round($counts[$type] / $nonEmpty, 4);
                // 单一类型占比不足 70% 时降级为混合文本
                if ($confidence < 0.7) {
                    $type = 'text';
                    $confidence = round(1 - $confidence, 4);
                }
            }
            $result[$column] = [
                'type' => $type,
                'confidence' => $confidence,
                'non_empty' => $nonEmpty,
                'counts' => array_filter($counts, static fn (int $c): bool => $c > 0),
                'samples' => $samples,
            ];
        }

        return $result;
    }

    /**
     * 数据画像：每列空值率、唯一值数、数值统计（最小/最大/均值/总和）与离群值
     *
     * @param  array<int,array<string,mixed>>  $rows  关联数组行
     * @param  array<int,string>|null  $columns  列名列表
     * @param  array<string,mixed>|null  $types  inferTypes() 结果
     * @return array<string,array<string,mixed>>
     */
    public static function summarize(array $rows, ?array $columns = null, ?array $types = null): array
    {
        $columns ??= ($rows[0] ?? []) !== [] ? array_keys((array) $rows[0]) : [];
        $types ??= self::inferTypes($rows, $columns);
        $total = count($rows);
        $result = [];
        foreach ($columns as $column) {
            $column = (string) $column;
            $values = [];
            $unique = [];
            $empty = 0;
            $numeric = [];
            $type = (string) ($types[$column]['type'] ?? 'text');
            foreach ($rows as $row) {
                $raw = is_array($row) ? ($row[$column] ?? null) : null;
                if ($raw === null || $raw === '' || (is_string($raw) && trim($raw) === '')) {
                    $empty++;

                    continue;
                }
                $values[] = $raw;
                $unique[self::stringify($raw)] = true;
                if (self::isSafeNumeric($raw)) {
                    $numeric[] = (float) $raw;
                } elseif (in_array($type, ['percent', 'currency'], true) && is_string($raw)) {
                    $cleaned = preg_replace('/[^\d.\-]/', '', $raw) ?? '';
                    if (is_numeric($cleaned)) {
                        $numeric[] = (float) $cleaned;
                    }
                }
            }
            $summary = [
                'type' => $type,
                'total' => $total,
                'non_empty' => count($values),
                'empty' => $empty,
                'empty_rate' => $total > 0 ? round($empty / $total, 4) : 0.0,
                'unique' => count($unique),
            ];
            if ($numeric !== []) {
                sort($numeric);
                $sum = array_sum($numeric);
                $mean = $sum / count($numeric);
                $median = self::median($numeric);
                $variance = 0.0;
                foreach ($numeric as $n) {
                    $variance += ($n - $mean) ** 2;
                }
                $std = sqrt($variance / count($numeric));
                $summary += [
                    'min' => $numeric[0],
                    'max' => $numeric[count($numeric) - 1],
                    'sum' => $sum,
                    'avg' => $mean,
                    'median' => $median,
                    'std' => $std,
                    'outliers' => $std > 0 ? array_values(array_filter($numeric,
                        static fn (float $n): bool => abs($n - $mean) > 3 * $std)) : [],
                ];
            }
            $result[$column] = $summary;
        }

        return $result;
    }

    /**
     * 清洗：去空行/空列、修剪空白、全半角归一、去重、空值填充、非法字符剔除
     *
     * @param  array<int,array<int|string,mixed>>  $rows  原始二维表
     * @param  array<string,mixed>  $options
     * 可选参数：trim（bool，默认 true）、skip_empty_rows（bool，默认 true）、
     * skip_empty_columns（bool，默认 false）、dedupe（bool，默认 false）、
     * dedupe_keys（array，按指定列去重）、normalize_width（bool，默认 false，全角转半角）、
     * strip_control（bool，默认 true）、null_as（mixed，默认 null）、
     * fill_empty（array，按列名填充）、max_rows（int，默认 0 不限制）
     * @return array<int,array<int|string,mixed>>
     */
    public static function clean(array $rows, array $options = []): array
    {
        $rows = self::toList($rows);
        self::guardSize($rows);
        $trim = (bool) ($options['trim'] ?? true);
        $skipEmptyRows = (bool) ($options['skip_empty_rows'] ?? true);
        $stripControl = (bool) ($options['strip_control'] ?? true);
        $normalizeWidth = (bool) ($options['normalize_width'] ?? false);
        $nullAs = $options['null_as'] ?? null;
        $fillEmpty = is_array($options['fill_empty'] ?? null) ? $options['fill_empty'] : [];
        $maxRows = max(0, (int) ($options['max_rows'] ?? 0));

        $cleaned = [];
        $seen = [];
        $dedupe = (bool) ($options['dedupe'] ?? false);
        $dedupeKeys = is_array($options['dedupe_keys'] ?? null) ? $options['dedupe_keys'] : [];
        $isAssoc = self::isAssociativeRows($rows);

        foreach ($rows as $row) {
            $row = is_array($row) ? $row : [];
            $out = [];
            foreach ($row as $key => $value) {
                if (is_string($value)) {
                    if ($stripControl) {
                        // 剔除 XML 非法控制字符与零宽字符，保留制表与换行
                        $value = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F\x{200B}-\x{200F}\x{FEFF}]/u', '', $value);
                    }
                    if ($normalizeWidth) {
                        $value = self::normalizeWidth($value);
                    }
                    if ($trim) {
                        $value = trim($value);
                    }
                    if ($value === '') {
                        $value = $nullAs;
                    }
                }
                if (array_key_exists($key, $fillEmpty) && ($value === null || $value === '')) {
                    $value = $fillEmpty[$key];
                }
                $out[$key] = $value;
            }
            if ($skipEmptyRows && self::isEmptyRow($out)) {
                continue;
            }
            if ($dedupe) {
                $keyValues = $dedupeKeys !== []
                    ? array_map(static fn ($k): string => self::stringify($out[$k] ?? ''), $dedupeKeys)
                    : array_map(static fn ($v): string => self::stringify($v), $out);
                $fingerprint = implode("\x1F", $keyValues);
                if (isset($seen[$fingerprint])) {
                    continue;
                }
                $seen[$fingerprint] = true;
            }
            $cleaned[] = $isAssoc ? $out : array_values($out);
            if ($maxRows > 0 && count($cleaned) >= $maxRows) {
                break;
            }
        }
        if (($options['skip_empty_columns'] ?? false) === true && $cleaned !== []) {
            $cleaned = self::dropEmptyColumns($cleaned);
        }

        return $cleaned;
    }

    /**
     * 多条件筛选（AND / OR），支持 18 种比较运算符
     *
     * @param  array<int,array<string,mixed>>  $rows  二维表
     * @param  array<int,array<string,mixed>>  $conditions  条件列表：
     * 每项 ['column'=>, 'op'=>, 'value'=>, 'case_sensitive'=>bool]
     * @param  string  $logic  and / or
     * @return array<int,array<string,mixed>>
     */
    public static function filter(array $rows, array $conditions, string $logic = 'and'): array
    {
        $rows = self::toList($rows);
        self::guardSize($rows);
        if ($conditions === []) {
            return $rows;
        }
        $logic = strtolower($logic) === 'or' ? 'or' : 'and';
        $result = [];
        foreach ($rows as $row) {
            $matched = [];
            foreach ($conditions as $condition) {
                if (! is_array($condition)) {
                    continue;
                }
                $matched[] = self::matchCondition($row, $condition);
            }
            if ($matched === []) {
                continue;
            }
            $ok = $logic === 'or' ? in_array(true, $matched, true) : ! in_array(false, $matched, true);
            if ($ok) {
                $result[] = $row;
            }
        }

        return $result;
    }

    /**
     * 多列排序（支持数值、日期、字符串自然排序与空值置顶/置底）
     *
     * @param  array<int,array<string,mixed>>  $rows  二维表
     * @param  array<int|string,array<string,mixed>|string>  $criteria  列名或列索引 => 'asc'/'desc'
     * 或 ['column'=>, 'direction'=>, 'numeric'=>, 'nulls'=>]
     * @return array<int,array<string,mixed>>
     */
    public static function sort(array $rows, array $criteria): array
    {
        $rows = self::toList($rows);
        self::guardSize($rows);
        if ($rows === [] || $criteria === []) {
            return $rows;
        }
        $parsed = [];
        foreach ($criteria as $key => $spec) {
            if (is_array($spec)) {
                $parsed[] = [
                    'column' => $spec['column'] ?? $key,
                    'direction' => strtolower((string) ($spec['direction'] ?? 'asc')) === 'desc' ? -1 : 1,
                    'numeric' => (bool) ($spec['numeric'] ?? false),
                    'nulls' => strtolower((string) ($spec['nulls'] ?? 'last')),
                ];
            } else {
                $parsed[] = [
                    'column' => $key,
                    'direction' => strtolower((string) $spec) === 'desc' ? -1 : 1,
                    'numeric' => false,
                    'nulls' => 'last',
                ];
            }
        }
        usort($rows, static function (array $a, array $b) use ($parsed): int {
            foreach ($parsed as $rule) {
                $va = $a[$rule['column']] ?? null;
                $vb = $b[$rule['column']] ?? null;
                $emptyA = $va === null || $va === '';
                $emptyB = $vb === null || $vb === '';
                if ($emptyA || $emptyB) {
                    if ($emptyA && $emptyB) {
                        continue;
                    }
                    $nullFirst = $rule['nulls'] === 'first';
                    return (($emptyA ? 1 : 0) <=> ($emptyB ? 1 : 0)) * ($nullFirst ? -1 : 1);
                }
                if ($rule['numeric'] || (self::isSafeNumeric($va) && self::isSafeNumeric($vb))) {
                    $cmp = (float) $va <=> (float) $vb;
                } else {
                    $cmp = strnatcasecmp(self::stringify($va), self::stringify($vb));
                }
                if ($cmp !== 0) {
                    return $cmp * $rule['direction'];
                }
            }

            return 0;
        });

        return $rows;
    }

    /**
     * 分组聚合（count / count_distinct / sum / avg / min / max / first / last / median）
     *
     * @param  array<int,array<string,mixed>>  $rows  数据行（首行表头或关联数组）
     * @param  array<int,int|string>  $groupColumns  分组列
     * @param  array<string,array<string,mixed>>  $aggregates  输出列名 => ['column'=>, 'func'=>]
     * @return array<int,array<string,mixed>> 首行为表头，其余为分组结果
     */
    public static function groupBy(array $rows, array $groupColumns, array $aggregates): array
    {
        $parsed = self::parseTable($rows);
        $headers = $parsed['headers'];
        $data = $parsed['data'];
        self::guardSize($data);
        if ($headers === [] || $data === [] || $groupColumns === []) {
            return $headers === [] ? [] : [$headers];
        }
        $groupIndexes = array_map(static fn ($col): int => self::resolveColumn($col, $headers), $groupColumns);
        $metrics = [];
        foreach ($aggregates as $name => $spec) {
            $func = strtolower((string) ($spec['func'] ?? 'count'));
            if (! in_array($func, self::AGGREGATES, true)) {
                throw new InvalidArgumentException('不支持的聚合函数：'.$func);
            }
            $metrics[(string) $name] = [
                'index' => self::resolveColumn($spec['column'] ?? $groupColumns[0], $headers),
                'func' => $func,
            ];
        }
        $groups = [];
        foreach ($data as $row) {
            $values = array_values($row);
            $keyParts = [];
            foreach ($groupIndexes as $index) {
                $keyParts[] = self::stringify($values[$index] ?? '');
            }
            $key = implode("\x1F", $keyParts);
            if (! isset($groups[$key])) {
                $groups[$key] = ['keys' => $keyParts, 'values' => []];
            }
            foreach ($metrics as $name => $metric) {
                $groups[$key]['values'][$name][] = $values[$metric['index']] ?? null;
            }
        }
        $header = array_map(static fn ($col): string => $headers[self::resolveColumn($col, $headers)], $groupColumns);
        $out = [array_merge($header, array_keys($metrics))];
        foreach ($groups as $group) {
            $line = $group['keys'];
            foreach ($metrics as $name => $metric) {
                $line[] = self::aggregate($group['values'][$name], $metric['func']);
            }
            $out[] = $line;
        }

        return $out;
    }

    /**
     * 行转列透视表（按行维度 × 列维度聚合度量）
     *
     * @param  array<int,array<string,mixed>>  $rows  明细表（首行表头或关联数组）
     * @param  int|string  $rowField  行维度列
     * @param  int|string  $columnField  列维度列
     * @param  int|string  $valueField  度量列
     * @param  string  $aggregate  聚合函数
     * @return array<int,array<int|string,mixed>> 首行为表头
     */
    public static function pivot(array $rows, int|string $rowField, int|string $columnField, int|string $valueField, string $aggregate = 'sum'): array
    {
        $parsed = self::parseTable($rows);
        $headers = $parsed['headers'];
        $data = $parsed['data'];
        self::guardSize($data);
        if (! in_array($aggregate, self::AGGREGATES, true)) {
            throw new InvalidArgumentException('不支持的聚合函数：'.$aggregate);
        }
        if ($headers === [] || $data === []) {
            return [];
        }
        $rIdx = self::resolveColumn($rowField, $headers);
        $cIdx = self::resolveColumn($columnField, $headers);
        $vIdx = self::resolveColumn($valueField, $headers);
        $rowKeys = [];
        $colKeys = [];
        $cells = [];
        foreach ($data as $row) {
            $values = array_values($row);
            $rk = self::stringify($values[$rIdx] ?? '');
            $ck = self::stringify($values[$cIdx] ?? '');
            $rowKeys[$rk] = true;
            $colKeys[$ck] = true;
            $cells[$rk][$ck][] = $values[$vIdx] ?? null;
        }
        $cols = array_keys($colKeys);
        $out = [array_merge([$headers[$rIdx]], $cols)];
        foreach (array_keys($rowKeys) as $rk) {
            $line = [$rk];
            foreach ($cols as $ck) {
                $line[] = isset($cells[$rk][$ck]) ? self::aggregate($cells[$rk][$ck], $aggregate) : null;
            }
            $out[] = $line;
        }

        return $out;
    }

    /**
     * 列转行逆透视（宽表转长表）
     *
     * @param  array<int,array<string,mixed>>  $rows  宽表（首行表头或关联数组）
     * @param  array<int,int|string>  $keepColumns  保留的标识列
     * @param  string  $fieldName  字段名列标题
     * @param  string  $valueName  值列标题
     * @return array<int,array<string,mixed>>
     */
    public static function unpivot(array $rows, array $keepColumns, string $fieldName = '字段', string $valueName = '值'): array
    {
        $parsed = self::parseTable($rows);
        $headers = $parsed['headers'];
        $data = $parsed['data'];
        self::guardSize($data);
        if ($headers === [] || $data === []) {
            return [];
        }
        $keeps = array_map(static fn ($col): int => self::resolveColumn($col, $headers), $keepColumns);
        $keepSet = array_flip($keeps);
        $out = [];
        foreach ($headers as $index => $name) {
            if (! isset($keepSet[$index])) {
                $out[] = array_merge(
                    array_map(static fn ($k): string => $headers[$k], $keeps),
                    [$fieldName, $valueName]
                );

                break;
            }
        }
        foreach ($data as $row) {
            $values = array_values($row);
            $prefix = array_map(static fn ($k) => $values[$k] ?? null, $keeps);
            foreach ($headers as $index => $name) {
                if (isset($keepSet[$index])) {
                    continue;
                }
                $out[] = array_merge($prefix, [$name, $values[$index] ?? null]);
            }
        }

        return $out;
    }

    /**
     * 多表关联（inner / left / right / full，支持多键与重复键笛卡尔展开）
     *
     * @param  array<int,array<string,mixed>>  $left  左表
     * @param  array<int,array<string,mixed>>  $right  右表
     * @param  array<string,mixed>  $options  left_keys / right_keys（列名或索引列表）、
     * type（inner/left/right/full）、right_prefix（默认 '右_'）、
     * keys（同时指定左右键名的关联数组，如 ['id' => 'user_id']）
     * @return array<int,array<string,mixed>> 首行为表头
     */
    public static function merge(array $left, array $right, array $options = []): array
    {
        $l = self::parseTable($left);
        $r = self::parseTable($right);
        self::guardSize($l['data']);
        self::guardSize($r['data']);
        if ($l['headers'] === [] || $r['headers'] === []) {
            return [];
        }
        $keys = is_array($options['keys'] ?? null) ? $options['keys'] : [];
        $leftKeys = is_array($options['left_keys'] ?? null) ? array_values($options['left_keys']) : array_keys($keys);
        $rightKeys = is_array($options['right_keys'] ?? null) ? array_values($options['right_keys']) : array_values($keys);
        if ($leftKeys === [] || count($leftKeys) !== count($rightKeys)) {
            throw new InvalidArgumentException('merge 需要提供等长的左右关联键');
        }
        $lIdx = array_map(static fn ($col): int => self::resolveColumn($col, $l['headers']), $leftKeys);
        $rIdx = array_map(static fn ($col): int => self::resolveColumn($col, $r['headers']), $rightKeys);
        $type = strtolower((string) ($options['type'] ?? 'inner'));
        if (! in_array($type, ['inner', 'left', 'right', 'full'], true)) {
            throw new InvalidArgumentException('不支持的关联类型：'.$type);
        }
        $prefix = (string) ($options['right_prefix'] ?? '右_');
        $rightHeaders = [];
        foreach ($r['headers'] as $index => $name) {
            $rightHeaders[$index] = in_array($index, $rIdx, true) ? (string) $name : $prefix.(string) $name;
        }
        $header = array_merge($l['headers'], array_values($rightHeaders));
        $rightCount = count($r['headers']);
        $blankRight = array_fill(0, $rightCount, null);
        $index = [];
        foreach ($r['data'] as $row) {
            $values = array_values($row);
            $key = self::joinKey($values, $rIdx);
            $index[$key][] = $values;
        }
        $matched = array_fill_keys(array_keys($index), false);
        $out = [$header];
        foreach ($l['data'] as $row) {
            $values = array_values($row);
            $key = self::joinKey($values, $lIdx);
            $hits = $index[$key] ?? [];
            if ($hits === []) {
                if (in_array($type, ['left', 'full'], true)) {
                    $out[] = array_merge($values, $blankRight);
                }

                continue;
            }
            foreach ($hits as $hit) {
                $matched[$key] = true;
                $out[] = array_merge($values, $hit);
            }
        }
        if (in_array($type, ['right', 'full'], true)) {
            $blankLeft = array_fill(0, count($l['headers']), null);
            foreach ($r['data'] as $row) {
                $values = array_values($row);
                $key = self::joinKey($values, $rIdx);
                if (! ($matched[$key] ?? false)) {
                    $out[] = array_merge($blankLeft, $values);
                }
            }
        }

        return $out;
    }

    /**
     * 两表按主键差异比对（新增 / 删除 / 变更 / 未变）
     *
     * @param  array<int,array<string,mixed>>  $left  基准表
     * @param  array<int,array<string,mixed>>  $right  对比表
     * @param  array<string,mixed>  $options  keys（主键列名或索引列表）、ignore（忽略列）、
     * case_sensitive（bool，默认 false）
     * @return array<string,mixed> added / removed / changed / unchanged / summary
     */
    public static function compare(array $left, array $right, array $options = []): array
    {
        $l = self::parseTable($left);
        $r = self::parseTable($right);
        self::guardSize($l['data']);
        self::guardSize($r['data']);
        if ($l['headers'] === [] || $r['headers'] === []) {
            return ['added' => [], 'removed' => [], 'changed' => [], 'unchanged' => 0,
                'summary' => ['added' => 0, 'removed' => 0, 'changed' => 0, 'unchanged' => 0]];
        }
        $keys = is_array($options['keys'] ?? null) ? $options['keys'] : [0];
        $leftKeys = array_keys($keys);
        $rightKeys = array_values($keys);
        $lIdx = array_map(static fn ($col): int => self::resolveColumn($col, $l['headers']), $leftKeys);
        $rIdx = array_map(static fn ($col): int => self::resolveColumn($col, $r['headers']), $rightKeys);
        $ignore = array_flip(array_map('strval', is_array($options['ignore'] ?? null) ? $options['ignore'] : []));
        $caseSensitive = (bool) ($options['case_sensitive'] ?? false);
        $normalize = static function (mixed $v) use ($caseSensitive): string {
            $s = self::stringify($v);

            return $caseSensitive ? $s : mb_strtolower($s);
        };
        $rightMap = [];
        foreach ($r['data'] as $row) {
            $values = array_values($row);
            $rightMap[self::joinKey(array_map($normalize, $values), $rIdx)] = $row;
        }
        $leftMap = [];
        foreach ($l['data'] as $row) {
            $values = array_values($row);
            $leftMap[self::joinKey(array_map($normalize, $values), $lIdx)] = $row;
        }
        $result = ['added' => [], 'removed' => [], 'changed' => [], 'unchanged' => 0];
        foreach ($leftMap as $key => $row) {
            if (! isset($rightMap[$key])) {
                $result['removed'][] = $row;

                continue;
            }
            $diff = [];
            foreach ($l['headers'] as $col => $name) {
                if (isset($ignore[(string) $name]) || ! array_key_exists($name, $rightMap[$key])) {
                    continue;
                }
                $a = $normalize($row[$name] ?? null);
                $b = $normalize($rightMap[$key][$name] ?? null);
                if ($a !== $b) {
                    $diff[$name] = ['old' => $row[$name] ?? null, 'new' => $rightMap[$key][$name] ?? null];
                }
            }
            if ($diff === []) {
                $result['unchanged']++;
            } else {
                $result['changed'][] = ['key' => $key, 'diff' => $diff, 'before' => $row, 'after' => $rightMap[$key]];
            }
        }
        foreach ($rightMap as $key => $row) {
            if (! isset($leftMap[$key])) {
                $result['added'][] = $row;
            }
        }
        $result['summary'] = [
            'added' => count($result['added']),
            'removed' => count($result['removed']),
            'changed' => count($result['changed']),
            'unchanged' => $result['unchanged'],
        ];

        return $result;
    }

    /**
     * 行列转置
     *
     * @param  array<int,array<int|string,mixed>>  $rows  二维表
     * @return array<int,array<int,mixed>>
     */
    public static function transpose(array $rows): array
    {
        $rows = self::toList($rows);
        self::guardSize($rows);
        if ($rows === []) {
            return [];
        }
        $maxCols = 0;
        foreach ($rows as $row) {
            $maxCols = max($maxCols, count($row));
        }
        $out = [];
        for ($col = 0; $col < $maxCols; $col++) {
            $line = [];
            foreach ($rows as $row) {
                $line[] = array_values($row)[$col] ?? null;
            }
            $out[] = $line;
        }

        return $out;
    }

    /**
     * 拆分：按分组字段拆成多张表，或按最大行数分块
     *
     * @param  array<int,array<string,mixed>>  $rows  数据行
     * @param  array<string,mixed>  $options  group_by（列名）、chunk_size（int）
     * @return array<string,array<int,array<string,mixed>>> 分组名 => 表（含表头）
     */
    public static function split(array $rows, array $options = []): array
    {
        $parsed = self::parseTable($rows);
        $headers = $parsed['headers'];
        $data = $parsed['data'];
        self::guardSize($data);
        $groupBy = $options['group_by'] ?? null;
        $chunkSize = max(1, min(self::MAX_ROWS, (int) ($options['chunk_size'] ?? 0)));
        if ($groupBy === null || $groupBy === '') {
            if ($chunkSize <= 1) {
                return ['part_1' => array_merge([$headers], $data)];
            }
            $result = [];
            foreach (array_chunk($data, $chunkSize, true) as $index => $chunk) {
                $result['part_'.($index + 1)] = array_merge([$headers], $chunk);
            }

            return $result;
        }
        $index = self::resolveColumn($groupBy, $headers);
        $grouped = [];
        foreach ($data as $row) {
            $values = array_values($row);
            $name = self::stringify($values[$index] ?? '');
            $key = $name !== '' ? $name : '_empty';
            $grouped[$key][] = $row;
        }
        $out = [];
        foreach ($grouped as $key => $rows) {
            $out[$key] = array_merge([$headers], $rows);
        }

        return $out;
    }

    /**
     * 转换为 Structured 兼容的 sheet1 / row_1 / A1（或自定义列名）结构
     *
     * @param  array<int,array<int|string,mixed>>  $rows  二维表
     * @param  array<string,mixed>  $options  columns / title / sheet_prefix / row_prefix / header
     * @return array<string,mixed>
     */
    public static function toStructured(array $rows, array $options = []): array
    {
        $rows = self::toList($rows);
        self::guardSize($rows);
        $columns = is_array($options['columns'] ?? null) ? $options['columns'] : [];
        $sheetPrefix = (string) ($options['sheet_prefix'] ?? 'sheet');
        $rowPrefix = (string) ($options['row_prefix'] ?? 'row_');
        $title = (string) ($options['title'] ?? '表1');
        $columnMap = [];
        foreach ($columns as $key => $name) {
            if (is_int($key)) {
                $columnMap[$key >= 1 ? $key - 1 : $key] = (string) $name;
            } elseif (ctype_digit((string) $key)) {
                $n = (int) $key;
                $columnMap[$n >= 1 ? $n - 1 : $n] = (string) $name;
            } elseif (preg_match('/^[A-Z]{1,3}$/i', (string) $key) === 1) {
                $columnMap[Cell::columnToIndex(strtoupper((string) $key))] = (string) $name;
            }
        }
        $structuredRows = [];
        foreach ($rows as $rowIndex => $row) {
            $item = [];
            foreach (array_values($row) as $colIndex => $value) {
                if ($value === null && ($options['keep_null_cells'] ?? false) !== true) {
                    continue;
                }
                $item[$columnMap[$colIndex] ?? Cell::indexToColumn($colIndex).($rowIndex + 1)] = $value;
            }
            $structuredRows[$rowPrefix.($rowIndex + 1)] = $item;
        }

        return [$sheetPrefix.'1' => ['title' => $title, 'rows' => $structuredRows]];
    }

    /**
     * 从 Structured 结果还原为普通二维表
     *
     * @param  array<string,mixed>  $structured  Structured::format() 结果
     * @param  string  $sheetKey  工作表键
     * @return array<int,array<int|string,mixed>>
     */
    public static function fromStructured(array $structured, string $sheetKey = 'sheet1'): array
    {
        $sheet = $structured[$sheetKey] ?? reset($structured);
        if (! is_array($sheet) || ! is_array($sheet['rows'] ?? null)) {
            return [];
        }
        $out = [];
        foreach ($sheet['rows'] as $row) {
            $out[] = is_array($row) ? array_values($row) : [];
        }

        return $out;
    }

    /**
     * 二维数组转 RFC 4180 CSV 字符串（含公式注入防护与 BOM 选项）
     *
     * @param  array<int,array<int|string,mixed>>  $rows  二维表
     * @param  array<string,mixed>  $options  delimiter / bom / escape_formula（默认 true）
     */
    public static function toCsv(array $rows, array $options = []): string
    {
        $rows = self::toList($rows);
        self::guardSize($rows);
        $delimiter = (string) ($options['delimiter'] ?? ',');
        if (! in_array($delimiter, [',', ';', "\t", '|'], true)) {
            $delimiter = ',';
        }
        $escapeFormula = (bool) ($options['escape_formula'] ?? true);
        $handle = fopen('php://temp', 'r+');
        if ($handle === false) {
            throw new \RuntimeException('无法创建内存 CSV 流');
        }
        foreach ($rows as $row) {
            $line = [];
            foreach (array_values($row) as $value) {
                $text = is_array($value) ? json_encode($value, JSON_UNESCAPED_UNICODE) : self::stringify($value);
                if ($escapeFormula && preg_match('/^[=+\-@\t\r]/', $text) === 1) {
                    $text = "'".$text;
                }
                $line[] = $text;
            }
            // PHP 8.4 起空 escape 参数已弃用；用 '"' 作为转义符遵循 RFC 4180 双引号转义，
            // 不会像默认 '\\' 那样向用户内容注入反斜杠
            fputcsv($handle, $line, $delimiter, '"', '"');
        }
        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);
        if (($options['bom'] ?? false) === true) {
            $csv = "\xEF\xBB\xBF".$csv;
        }

        return $csv;
    }

    /**
     * 自动识别 CSV 分隔符（基于前 N 行非引号区域出现频次与一致性）
     */
    public static function detectDelimiter(string $text, array $candidates = [',', ';', "\t", '|']): string
    {
        $lines = array_slice(preg_split('/\R/u', $text) ?: [], 0, 20);
        $best = ',';
        $bestScore = -1.0;
        foreach ($candidates as $delimiter) {
            $counts = [];
            foreach ($lines as $line) {
                if (trim($line) === '') {
                    continue;
                }
                $counts[] = substr_count(self::stripQuoted($line), $delimiter);
            }
            if ($counts === []) {
                continue;
            }
            $first = $counts[0];
            if ($first === 0) {
                continue;
            }
            $consistent = 0;
            foreach ($counts as $count) {
                if ($count === $first) {
                    $consistent++;
                }
            }
            $score = ($consistent / count($counts)) * 0.6 + min(1.0, $first / 8) * 0.4;
            if ($score > $bestScore) {
                $bestScore = $score;
                $best = $delimiter;
            }
        }

        return $best;
    }

    /**
     * 将单行映射为关联数组（以首行作为表头）
     *
     * @param  array<int,array<int|string,mixed>>  $rows
     * @return array{headers:array<int,string>,data:array<int,array<string,mixed>>}
     */
    public static function parseTable(array $rows): array
    {
        $rows = self::toList($rows);
        self::guardSize($rows);
        if ($rows === []) {
            return ['headers' => [], 'data' => []];
        }
        if (self::isAssociativeRows($rows)) {
            $headers = array_keys($rows[0]);
            $headers = array_map('strval', $headers);

            return ['headers' => $headers, 'data' => array_values($rows)];
        }
        $headers = self::uniqueHeaders(array_map(static fn ($v): string => trim(self::stringify($v)), $rows[0]));
        $data = [];
        foreach (array_slice($rows, 1) as $row) {
            $row = array_values($row);
            $assoc = [];
            foreach ($headers as $index => $name) {
                $assoc[$name] = $row[$index] ?? null;
            }
            $data[] = $assoc;
        }

        return ['headers' => $headers, 'data' => $data];
    }

    /*
    |--------------------------------------------------------------------------
    | 内部工具
    |--------------------------------------------------------------------------
    */

    /** 统一为 list<int,array> 结构；保留关联数组列名，数值索引归一为 0 起始 */
    private static function toList(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            if (! is_array($row)) {
                $out[] = [$row];

                continue;
            }
            $keys = array_keys($row);
            $isAssoc = $row !== [] && $keys !== range(0, count($row) - 1);
            $out[] = $isAssoc ? $row : array_values($row);
        }

        return $out;
    }

    /** 检查数据行是否为关联数组（表头已解析） */
    private static function isAssociativeRows(array $rows): bool
    {
        $first = $rows[0] ?? null;

        return is_array($first) && $first !== [] && array_keys($first) !== range(0, count($first) - 1);
    }

    /** 内存守卫：限制行列总量 */
    private static function guardSize(array $rows): void
    {
        if (count($rows) > self::MAX_ROWS) {
            throw new InvalidArgumentException('表格行数超过上限 '.self::MAX_ROWS);
        }
        $cells = 0;
        foreach ($rows as $row) {
            $cells += is_array($row) ? count($row) : 1;
            if ($cells > self::MAX_CELLS) {
                throw new InvalidArgumentException('表格单元格数超过上限 '.self::MAX_CELLS);
            }
        }
    }

    /** 表头重复时自动追加序号，避免关联键覆盖 */
    private static function uniqueHeaders(array $headers): array
    {
        $used = [];
        $out = [];
        foreach (array_values($headers) as $index => $name) {
            $name = trim((string) $name);
            if ($name === '') {
                $name = Cell::indexToColumn($index);
            }
            $unique = $name;
            $suffix = 2;
            while (isset($used[$unique])) {
                $unique = $name.'_'.$suffix++;
            }
            $used[$unique] = true;
            $out[] = $unique;
        }

        return $out;
    }

    /** 列名或 0 起始索引解析为表头下标 */
    private static function resolveColumn(int|string $column, array $headers): int
    {
        if (is_int($column)) {
            if ($column >= 0 && $column < count($headers)) {
                return $column;
            }
            throw new InvalidArgumentException('列索引越界：'.$column);
        }
        $pos = array_search($column, $headers, true);
        if ($pos === false) {
            throw new InvalidArgumentException('列不存在：'.$column);
        }

        return (int) $pos;
    }

    /** 聚合计算 */
    private static function aggregate(array $values, string $func): mixed
    {
        $clean = array_values(array_filter($values, static fn ($v): bool => $v !== null && $v !== ''));
        if ($func === 'count') {
            return count($clean);
        }
        if ($func === 'count_distinct') {
            $set = [];
            foreach ($clean as $v) {
                $set[self::stringify($v)] = true;
            }

            return count($set);
        }
        if ($clean === []) {
            return null;
        }
        if ($func === 'first') {
            return $clean[0];
        }
        if ($func === 'last') {
            return $clean[count($clean) - 1];
        }
        if ($func === 'median') {
            $numeric = array_map('floatval', array_filter($clean, static fn ($v): bool => self::isSafeNumeric($v)));

            return $numeric !== [] ? self::median($numeric) : null;
        }
        $numeric = [];
        foreach ($clean as $v) {
            if (self::isSafeNumeric($v)) {
                $numeric[] = (float) $v;
            }
        }
        if ($numeric === []) {
            return null;
        }
        if ($func === 'sum') {
            return array_sum($numeric);
        }
        if ($func === 'avg') {
            return array_sum($numeric) / count($numeric);
        }
        if ($func === 'min') {
            return min($numeric);
        }
        if ($func === 'max') {
            return max($numeric);
        }

        return null;
    }

    /** 中位数 */
    private static function median(array $sorted): float
    {
        sort($sorted);
        $count = count($sorted);
        $mid = intdiv($count, 2);

        return $count % 2 === 1 ? (float) $sorted[$mid] : ((float) $sorted[$mid - 1] + (float) $sorted[$mid]) / 2;
    }

    /** 单条件判定 */
    private static function matchCondition(array $row, array $condition): bool
    {
        $column = $condition['column'] ?? null;
        if ($column === null) {
            return false;
        }
        $actual = $row[$column] ?? null;
        $op = strtolower((string) ($condition['op'] ?? 'eq'));
        if (! in_array($op, self::OPERATORS, true)) {
            throw new InvalidArgumentException('不支持的筛选运算符：'.$op);
        }
        $expected = $condition['value'] ?? null;
        $cs = (bool) ($condition['case_sensitive'] ?? false);
        $a = $actual === null ? '' : (string) $actual;
        $b = is_array($expected) ? '' : (string) $expected;
        if (! $cs) {
            $a = mb_strtolower($a);
            $b = mb_strtolower($b);
        }
        $numericBoth = self::isSafeNumeric($actual) && self::isSafeNumeric($expected);
        switch ($op) {
            case 'eq':
                return $numericBoth ? (float) $actual === (float) $expected : $a === $b;
            case 'ne':
                return $numericBoth ? (float) $actual !== (float) $expected : $a !== $b;
            case 'gt':
                return $numericBoth ? (float) $actual > (float) $expected : strcmp($a, $b) > 0;
            case 'gte':
                return $numericBoth ? (float) $actual >= (float) $expected : strcmp($a, $b) >= 0;
            case 'lt':
                return $numericBoth ? (float) $actual < (float) $expected : strcmp($a, $b) < 0;
            case 'lte':
                return $numericBoth ? (float) $actual <= (float) $expected : strcmp($a, $b) <= 0;
            case 'between':
                $range = is_array($expected) ? array_values($expected) : [];

                return count($range) >= 2 && $a >= mb_strtolower((string) $range[0]) && $a <= mb_strtolower((string) $range[1]);
            case 'in':
                return in_array($a, array_map(static fn ($v): string => mb_strtolower((string) $v),
                    is_array($expected) ? $expected : [$expected]), true);
            case 'not_in':
                return ! in_array($a, array_map(static fn ($v): string => mb_strtolower((string) $v),
                    is_array($expected) ? $expected : [$expected]), true);
            case 'contains':
                return str_contains($a, $b);
            case 'not_contains':
                return ! str_contains($a, $b);
            case 'starts_with':
                return str_starts_with($a, $b);
            case 'ends_with':
                return str_ends_with($a, $b);
            case 'regex':
                $pattern = (string) $expected;
                if (! isset(self::$regexCache[$pattern])) {
                    if (strlen($pattern) > self::MAX_REGEX_LENGTH) {
                        throw new InvalidArgumentException('正则表达式超过长度上限 '.self::MAX_REGEX_LENGTH);
                    }
                    // 以局部错误处理器捕获编译告警，避免在严格错误处理器下产生 PHP Warning
                    $invalid = false;
                    set_error_handler(static function () use (&$invalid): bool {
                        $invalid = true;

                        return true;
                    });
                    $compiled = preg_match($pattern, '');
                    restore_error_handler();
                    if ($invalid || $compiled === false) {
                        throw new InvalidArgumentException('非法正则表达式');
                    }
                    if (count(self::$regexCache) >= 64) {
                        self::$regexCache = [];
                    }
                    self::$regexCache[$pattern] = true;
                }

                return preg_match($pattern, $a) === 1;
            case 'empty':
                return $actual === null || trim(self::stringify($actual)) === '';
            case 'not_empty':
                return $actual !== null && trim(self::stringify($actual)) !== '';
        }

        return false;
    }

    /** 关联键拼接 */
    private static function joinKey(array $values, array $indexes): string
    {
        $parts = [];
        foreach ($indexes as $index) {
            $parts[] = self::stringify($values[$index] ?? '');
        }

        return implode("\x1F", $parts);
    }

    /** 安全转字符串（保留浮点精度但不泄露数组结构） */
    private static function stringify(mixed $value): string
    {
        if ($value === null || $value === false) {
            return '';
        }
        if ($value === true) {
            return '1';
        }
        if (is_float($value)) {
            return OfficeUtil::formatDisplayNumber($value);
        }
        if (is_scalar($value)) {
            return (string) $value;
        }

        return json_encode($value, JSON_UNESCAPED_UNICODE) ?: '';
    }

    /** 判断是否为空行 */
    private static function isEmptyRow(array $row): bool
    {
        foreach ($row as $value) {
            if ($value !== null && trim(self::stringify($value)) !== '') {
                return false;
            }
        }

        return true;
    }

    /** 删除整列为空的列 */
    private static function dropEmptyColumns(array $rows): array
    {
        $maxCols = 0;
        foreach ($rows as $row) {
            $maxCols = max($maxCols, count($row));
        }
        $keep = [];
        for ($col = 0; $col < $maxCols; $col++) {
            foreach ($rows as $row) {
                if (isset($row[$col]) && trim(self::stringify($row[$col])) !== '') {
                    $keep[$col] = true;

                    break;
                }
            }
        }
        foreach ($rows as &$row) {
            $row = array_values(array_intersect_key($row, $keep));
        }
        unset($row);

        return $rows;
    }

    /** 全角数字/字母/空格归一为半角 */
    private static function normalizeWidth(string $text): string
    {
        return strtr($text, [
            '　' => ' ', '０' => '0', '１' => '1', '２' => '2', '３' => '3', '４' => '4',
            '５' => '5', '６' => '6', '７' => '7', '８' => '8', '９' => '9',
            '．' => '.', '％' => '%', '，' => ',', '：' => ':',
            'Ａ' => 'A', 'Ｂ' => 'B', 'Ｃ' => 'C', 'Ｄ' => 'D', 'Ｅ' => 'E', 'Ｆ' => 'F',
            'Ｇ' => 'G', 'Ｈ' => 'H', 'Ｉ' => 'I', 'Ｊ' => 'J', 'Ｋ' => 'K', 'Ｌ' => 'L',
            'Ｍ' => 'M', 'Ｎ' => 'N', 'Ｏ' => 'O', 'Ｐ' => 'P', 'Ｑ' => 'Q', 'Ｒ' => 'R',
            'Ｓ' => 'S', 'Ｔ' => 'T', 'Ｕ' => 'U', 'Ｖ' => 'V', 'Ｗ' => 'W', 'Ｘ' => 'X',
            'Ｙ' => 'Y', 'Ｚ' => 'Z',
            'ａ' => 'a', 'ｂ' => 'b', 'ｃ' => 'c', 'ｄ' => 'd', 'ｅ' => 'e', 'ｆ' => 'f',
            'ｇ' => 'g', 'ｈ' => 'h', 'ｉ' => 'i', 'ｊ' => 'j', 'ｋ' => 'k', 'ｌ' => 'l',
            'ｍ' => 'm', 'ｎ' => 'n', 'ｏ' => 'o', 'ｐ' => 'p', 'ｑ' => 'q', 'ｒ' => 'r',
            'ｓ' => 's', 'ｔ' => 't', 'ｕ' => 'u', 'ｖ' => 'v', 'ｗ' => 'w', 'ｘ' => 'x',
            'ｙ' => 'y', 'ｚ' => 'z',
        ]);
    }

    /** 数值文本判断（不含科学计数法中的超长精度串） */
    private static function looksNumeric(string $text): bool
    {
        return preg_match('/^-?\d{1,15}(?:\.\d+)?$/', $text) === 1;
    }

    /** 安全数值判断：整数部分不超过 15 位，避免超过 2^53 后浮点比较丢精度 */
    private static function isSafeNumeric(mixed $value): bool
    {
        if (is_int($value)) {
            return true;
        }
        if (is_float($value)) {
            return is_finite($value);
        }
        if (! is_string($value)) {
            return false;
        }
        $text = trim($value);
        if (! self::looksNumeric($text)) {
            return false;
        }
        $intPart = explode('.', ltrim($text, '-'))[0];

        return strlen($intPart) <= 15;
    }

    /** 日期 / 日期时间文本判断 */
    private static function isDateTimeText(string $text, bool $withTime): bool
    {
        if ($withTime) {
            return preg_match('/^\d{4}[-\/.年]\d{1,2}[-\/.月]\d{1,2}日?[\sT]+\d{1,2}:\d{2}(:\d{2})?$/u', $text) === 1;
        }

        return preg_match('/^\d{4}[-\/.年]\d{1,2}[-\/.月]\d{1,2}日?$/u', $text) === 1;
    }

    /** 剔除引号包裹内容后再统计分隔符 */
    private static function stripQuoted(string $line): string
    {
        return (string) preg_replace('/"[^"]*"/', '""', $line);
    }
}
