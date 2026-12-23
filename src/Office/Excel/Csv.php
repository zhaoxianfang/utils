<?php

/**
 * ============================================================================
 * CSV 表格读写器（与 Excel 门面统一数据结构）
 * ============================================================================
 *
 * 纯 PHP 流式状态机实现，不依赖 fgetcsv/fputcsv 的版本差异（PHP 8.4+ escape 弃用），
 * 兼容 PHP 8.2 ~ 8.6，支持 UTF-8 BOM / GB18030 自动识别、分隔符自动探测与公式注入防护。
 *
 * @package     zxf\Utils\Office\Excel
 */

declare(strict_types=1);

namespace zxf\Utils\Office\Excel;

use Generator;
use zxf\Utils\Office\FileGuard;
use zxf\Utils\Office\OfficeUtil;
use zxf\Utils\Office\Excel\Exception\InvalidFormatException;
use zxf\Utils\Office\Excel\Exception\LimitExceededException;
use zxf\Utils\Office\Excel\Exception\WriteException;

/**
 * CSV 读写器
 */
final class Csv
{
    /** @var int 默认最大源文件大小 50MB */
    public const DEFAULT_MAX_SOURCE_SIZE = 52428800;

    /** @var int 默认最大行数 */
    public const DEFAULT_MAX_ROWS = 1048576;

    /** @var int 默认单字段最大长度 */
    public const DEFAULT_MAX_FIELD_LENGTH = 1048576;

    /** @var int 默认最大网格元素数（防止稀疏列撑爆内存） */
    public const DEFAULT_MAX_GRID_CELLS = 5000000;

    /** @var string UTF-8 BOM */
    private const BOM = "\xEF\xBB\xBF";

    /**
     * 读取 CSV 文件为完整工作表结构（与 Import::getData() 中的单表结构一致）
     *
     * @param  string  $filePath  CSV 文件路径
     * @param  array<string,mixed>  $options  delimiter / encoding / header / max_rows / max_field_length / max_grid_cells / sheet_name
     * 可选参数 $options 枚举（类型 / 默认值 / 含义）：
     *   - `delimiter`（string，默认 ','）：字段分隔符（单字符）
     *   - `enclosure`（string，默认 "'"）：文本包围符（单字符，实际默认双引号）
     *   - `newline`（string，默认 "\r\n"）：行结束符
     *   - `bom`（bool，默认 true）：是否写入 UTF-8 BOM（Excel 中文兼容）
     *   - `escape_formula`（bool，默认 true）：是否为 = + - @ 开头字段加单引号防 CSV 公式注入
     *   - `encoding`（string|null，默认 null）：读取时字符编码，null 自动探测 UTF-8/GBK
     *   - `max_source_size`（int，默认 52428800）：CSV 源文件最大字节数
     *   - `max_rows`（int，默认 1048576）：最大行数
     *   - `max_field_length`（int，默认 1048576）：单字段最大字符数
     *   - `max_grid_cells`（int，默认 5000000）：网格元素总数上限
     *   - `sheet_name`（string，默认 Sheet1）：CSV 转工作表时的工作表名
     *
     * @return array<string,mixed>
     */
    public static function read(string $filePath, array $options = []): array
    {
        $rows = iterator_to_array(self::iterate($filePath, $options), false);
        $maxCol = 0;
        foreach ($rows as $row) {
            $maxCol = max($maxCol, count($row));
        }
        $normalized = [];
        foreach ($rows as $rowIndex => $row) {
            $normalized[$rowIndex] = array_pad(array_values($row), $maxCol, null);
        }
        $sheetName = isset($options['sheet_name']) && is_string($options['sheet_name']) && $options['sheet_name'] !== ''
            ? Cell::sanitizeSheetName($options['sheet_name'])
: pathinfo($filePath, PATHINFO_FILENAME);

        $formulas = [];
        if (($options['evaluate_text_formulas'] ?? false) === true) {
            $normalized = self::evaluateRows($normalized, $sheetName !== '' ? $sheetName : 'Sheet1', $formulas);
        }

        return [
            'name' => $sheetName !== '' ? $sheetName : 'Sheet1',
            'index' => 0,
            'rows' => $normalized,
            'formulas' => $formulas,
            'images' => [],
            'merges' => [],
            'max_row' => count($normalized),
            'max_col' => $maxCol,
            'source' => 'csv',
        ];
    }

    /**
     * 一行式读取 CSV 二维数组
     *
     * @param  string  $filePath  文件路径
     * @param  array  $options  可选配置参数（详见方法说明与 docs/参数字典）；默认 []
     * 可选参数 $options 枚举（类型 / 默认值 / 含义）：
     *   - `delimiter`（string，默认 ','）：字段分隔符（单字符）
     *   - `enclosure`（string，默认 "'"）：文本包围符（单字符，实际默认双引号）
     *   - `newline`（string，默认 "\r\n"）：行结束符
     *   - `bom`（bool，默认 true）：是否写入 UTF-8 BOM（Excel 中文兼容）
     *   - `escape_formula`（bool，默认 true）：是否为 = + - @ 开头字段加单引号防 CSV 公式注入
     *   - `encoding`（string|null，默认 null）：读取时字符编码，null 自动探测 UTF-8/GBK
     *   - `max_source_size`（int，默认 52428800）：CSV 源文件最大字节数
     *   - `max_rows`（int，默认 1048576）：最大行数
     *   - `max_field_length`（int，默认 1048576）：单字段最大字符数
     *   - `max_grid_cells`（int，默认 5000000）：网格元素总数上限
     *   - `sheet_name`（string，默认 Sheet1）：CSV 转工作表时的工作表名
     *
     * @return array<int,array<int,string|null>>
     */
    public static function rows(string $filePath, array $options = []): array
    {
        return self::read($filePath, $options)['rows'];
    }

    /**
     * 流式迭代 CSV 行（低内存，适合大文件）
     *
     * @param  string  $filePath  文件路径
     * @param  array  $options  可选配置参数（详见方法说明与 docs/参数字典）；默认 []
     * 可选参数 $options 枚举（类型 / 默认值 / 含义）：
     *   - `delimiter`（string，默认 ','）：字段分隔符（单字符）
     *   - `enclosure`（string，默认 "'"）：文本包围符（单字符，实际默认双引号）
     *   - `newline`（string，默认 "\r\n"）：行结束符
     *   - `bom`（bool，默认 true）：是否写入 UTF-8 BOM（Excel 中文兼容）
     *   - `escape_formula`（bool，默认 true）：是否为 = + - @ 开头字段加单引号防 CSV 公式注入
     *   - `encoding`（string|null，默认 null）：读取时字符编码，null 自动探测 UTF-8/GBK
     *   - `max_source_size`（int，默认 52428800）：CSV 源文件最大字节数
     *   - `max_rows`（int，默认 1048576）：最大行数
     *   - `max_field_length`（int，默认 1048576）：单字段最大字符数
     *   - `max_grid_cells`（int，默认 5000000）：网格元素总数上限
     *   - `sheet_name`（string，默认 Sheet1）：CSV 转工作表时的工作表名
     *
     * @return Generator<int,array<int,string|null>>
     */
    public static function iterate(string $filePath, array $options = []): Generator
    {
        if (str_contains($filePath, "\0")) {
            throw new InvalidFormatException('CSV 文件路径包含非法 NUL 字节');
        }
        if (! is_file($filePath) || ! is_readable($filePath)) {
            throw new InvalidFormatException("CSV 文件不存在或不可读：{$filePath}");
        }
        $fileSize = filesize($filePath);
        $maxSourceSize = max(1, (int) ($options['max_source_size'] ?? self::DEFAULT_MAX_SOURCE_SIZE));
        if ($fileSize !== false && $fileSize > $maxSourceSize) {
            throw new LimitExceededException("CSV 文件超过大小上限（{$maxSourceSize} 字节）");
        }

        $handle = fopen($filePath, 'rb');
        if ($handle === false) {
            throw new InvalidFormatException("无法打开 CSV 文件：{$filePath}");
        }

        try {
            $firstLine = fgets($handle);
            if ($firstLine === false) {
                return;
            }
            $encoding = is_string($options['encoding'] ?? null) ? strtoupper($options['encoding']) : 'AUTO';
            $hasBom = str_starts_with($firstLine, self::BOM);
            if ($hasBom) {
                $firstLine = substr($firstLine, 3);
                if ($encoding === 'AUTO') {
                    $encoding = 'UTF-8';
                }
            }
            // 首行常为纯 ASCII 表头：继续采样最多 8KB / 16 行，直到遇到非 ASCII 字节，
            // 避免把 GB18030 中文正文误判为 UTF-8 造成整表乱码；预读内容随后交还状态机解析
            $prefetched = [];
            if ($encoding === 'AUTO' && preg_match('/[\x80-\xFF]/', $firstLine) !== 1) {
                $sampleBytes = strlen($firstLine);
                for ($probe = 0; $probe < 16 && $sampleBytes < 8192; $probe++) {
                    $nextLine = fgets($handle);
                    if ($nextLine === false) {
                        break;
                    }
                    $prefetched[] = $nextLine;
                    $sampleBytes += strlen($nextLine);
                    if (preg_match('/[\x80-\xFF]/', $nextLine) === 1) {
                        break;
                    }
                }
            }
            if ($encoding === 'AUTO') {
                $sample = $firstLine.implode('', $prefetched);
                $encoding = mb_check_encoding($sample, 'UTF-8') ? 'UTF-8' : 'GB18030';
            }
            if (! in_array($encoding, ['UTF-8', 'GB18030', 'GBK', 'CP936', 'BIG5', 'ASCII'], true)) {
                throw new InvalidFormatException("不支持的 CSV 编码：{$encoding}");
            }

            $delimiter = $options['delimiter'] ?? 'auto';
            if ($delimiter === 'auto' || $delimiter === null || $delimiter === '') {
                $delimiter = self::detectDelimiter($firstLine);
                // 首行可能含引号或换行，优先取预读行用于分隔符判定，否则再读一行
                if ($delimiter === ',' && ! str_contains($firstLine, ',')) {
                    $secondLine = $prefetched !== [] ? array_shift($prefetched) : fgets($handle);
                    if ($secondLine !== false && is_string($secondLine)) {
                        $detected = self::detectDelimiter($secondLine);
                        if ($detected !== ',') {
                            $delimiter = $detected;
                        }
                        $firstLine .= $secondLine;
                    }
                }
            }
            if (! is_string($delimiter) || strlen($delimiter) !== 1) {
                throw new InvalidFormatException('CSV 分隔符必须为一个单字节字符');
            }

            $maxRows = max(1, (int) ($options['max_rows'] ?? self::DEFAULT_MAX_ROWS));
            $maxFieldLength = max(1, (int) ($options['max_field_length'] ?? self::DEFAULT_MAX_FIELD_LENGTH));
            $maxGridCells = max(0, (int) ($options['max_grid_cells'] ?? self::DEFAULT_MAX_GRID_CELLS));
            // 清洗 NUL 与 XML/JSON 不兼容的控制字符（保留 \t \r \n）
            $cleanText = static fn (string $text): string => preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $text) ?? $text;
            $convert = static fn (string $text): string => $cleanText(
                $encoding === 'UTF-8' || $encoding === 'ASCII'
                    ? $text
                    : (mb_convert_encoding($text, 'UTF-8', $encoding) ?: $text)
            );

            $rowIndex = 0;
            $state = ['field' => '', 'row' => [], 'in_quotes' => false, 'just_closed_quote' => false];
            $buffer = $firstLine.implode('', $prefetched);
            $emitRow = static function (array $fields) use (&$rowIndex, $maxRows, $maxGridCells): array {
                if ($rowIndex + 1 > $maxRows) {
                    throw new LimitExceededException("CSV 行数超过上限（{$maxRows}）");
                }
                if ($maxGridCells > 0 && count($fields) * ($rowIndex + 1) > $maxGridCells) {
                    throw new LimitExceededException("CSV 网格元素数超过上限（{$maxGridCells}）");
                }
                $rowIndex++;

                return $fields;
            };
            $flushRow = static function (array &$state) use ($convert, $maxFieldLength, $emitRow): ?array {
                if ($state['field'] === '' && $state['row'] === []) {
                    return null;
                }
                if (strlen($state['field']) > $maxFieldLength) {
                    throw new LimitExceededException("CSV 字段超过长度上限（{$maxFieldLength}）");
                }
                $state['row'][] = $convert($state['field']);
                $result = $emitRow($state['row']);
                $state = ['field' => '', 'row' => [], 'in_quotes' => false, 'just_closed_quote' => false];

                return $result;
            };

            while (true) {
                $length = strlen($buffer);
                for ($offset = 0; $offset < $length; $offset++) {
                    $char = $buffer[$offset];
                    if (strlen($state['field']) > $maxFieldLength) {
                        throw new LimitExceededException("CSV 第 ".($rowIndex + 1)." 行字段超过长度上限（{$maxFieldLength}）");
                    }
                    if ($state['in_quotes']) {
                        if ($char === '"') {
                            if ($offset + 1 < $length && $buffer[$offset + 1] === '"') {
                                $state['field'] .= '"';
                                $offset++;
                            } else {
                                $state['in_quotes'] = false;
                                $state['just_closed_quote'] = true;
                            }
                        } else {
                            $state['field'] .= $char;
                        }
                        continue;
                    }
                    if ($state['just_closed_quote']) {
                        if ($char === $delimiter) {
                            $state['row'][] = $convert($state['field']);
                            $state['field'] = '';
                            $state['just_closed_quote'] = false;
                        } elseif ($char === "\r" || $char === "\n") {
                            // 行尾由后续分支处理
                            $state['just_closed_quote'] = false;
                        } else {
                            $state['field'] .= $char;
                            $state['just_closed_quote'] = false;
                        }
                        continue;
                    }
                    // 任何列（含非首列）的字段开头都可能是引号包围字段，不能要求 $state['row'] 为空
                    if ($char === '"' && $state['field'] === '' && ! $state['just_closed_quote']) {
                        $state['in_quotes'] = true;
                    } elseif ($char === $delimiter) {
                        $state['row'][] = $convert($state['field']);
                        $state['field'] = '';
                    } elseif ($char === "\r" || $char === "\n") {
                        $row = $flushRow($state);
                        // 连续换行代表空行，保留一个空字段以对齐 Excel 行为；文件末尾换行不产生额外空行
                        if ($row === null && $rowIndex < $maxRows) {
                            $row = $emitRow([null]);
                        }
                        yield $row;
                        if ($char === "\r" && $offset + 1 < $length && $buffer[$offset + 1] === "\n") {
                            $offset++;
                        }
                    } else {
                        $state['field'] .= $char;
                    }
                }
                $nextLine = fgets($handle);
                if ($nextLine === false) {
                    break;
                }
                // 引号未闭合时追加换行，支持单元格内多行文本
                $buffer = $state['in_quotes'] ? "\n".$nextLine : $nextLine;
            }

            $row = $flushRow($state);
            if ($row !== null) {
                yield $row;
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * 把二维数组编码为 CSV 二进制内容
     *
     * @param  array<int,array<int,mixed>>  $rows
     * @param  array<string,mixed>  $options  delimiter / enclosure / bom / newline / escape_formula / max_rows / max_grid_cells
     * 可选参数 $options 枚举（类型 / 默认值 / 含义）：
     *   - `delimiter`（string，默认 ','）：字段分隔符（单字符）
     *   - `enclosure`（string，默认 "'"）：文本包围符（单字符，实际默认双引号）
     *   - `newline`（string，默认 "\r\n"）：行结束符
     *   - `bom`（bool，默认 true）：是否写入 UTF-8 BOM（Excel 中文兼容）
     *   - `escape_formula`（bool，默认 true）：是否为 = + - @ 开头字段加单引号防 CSV 公式注入
     *   - `encoding`（string|null，默认 null）：读取时字符编码，null 自动探测 UTF-8/GBK
     *   - `max_source_size`（int，默认 52428800）：CSV 源文件最大字节数
     *   - `max_rows`（int，默认 1048576）：最大行数
     *   - `max_field_length`（int，默认 1048576）：单字段最大字符数
     *   - `max_grid_cells`（int，默认 5000000）：网格元素总数上限
     *   - `sheet_name`（string，默认 Sheet1）：CSV 转工作表时的工作表名
     *
     * @return string 字符串结果
     */
    public static function binary(array $rows, array $options = []): string
    {
        $delimiter = is_string($options['delimiter'] ?? null) && strlen((string) $options['delimiter']) === 1
            ? (string) $options['delimiter'] : ',';
        $enclosure = is_string($options['enclosure'] ?? null) && strlen((string) $options['enclosure']) === 1
            ? (string) $options['enclosure'] : '"';
        if ($delimiter === $enclosure) {
            throw new InvalidFormatException('CSV 分隔符与文本包围符不能相同，否则无法正确解析');
        }
        $newline = is_string($options['newline'] ?? null) ? (string) $options['newline'] : "\r\n";
        $escapeFormula = (bool) ($options['escape_formula'] ?? true);
        $maxRows = max(1, (int) ($options['max_rows'] ?? self::DEFAULT_MAX_ROWS));
        $maxGridCells = max(0, (int) ($options['max_grid_cells'] ?? self::DEFAULT_MAX_GRID_CELLS));

        // 显式开启时先对 = 开头单元格求值并写回和值，避免 CSV 中出现公式表达式或注入文本
        if (($options['evaluate_formulas'] ?? false) === true) {
            $rows = self::evaluateRows($rows, $options['sheet_name'] ?? 'Sheet1');
        }

        $output = ($options['bom'] ?? true) === true ? self::BOM : '';
        $rowNumber = 0;
        foreach ($rows as $row) {
            if (++$rowNumber > $maxRows) {
                throw new LimitExceededException("CSV 导出行数超过上限（{$maxRows}）");
            }
            $fields = is_array($row) ? array_values($row) : [$row];
            if ($maxGridCells > 0 && count($fields) * $rowNumber > $maxGridCells) {
                throw new LimitExceededException("CSV 导出网格元素数超过上限（{$maxGridCells}）");
            }
            $encoded = [];
            foreach ($fields as $value) {
                if ($value instanceof \DateTimeInterface) {
                    $value = $value->format('Y-m-d H:i:s');
                } elseif (is_bool($value)) {
                    $value = $value ? '1' : '0';
                } elseif ($value === null) {
                    $value = '';
                } elseif (! is_scalar($value)) {
                    $value = '';
                }
                $text = (string) $value;
                // CSV 注入防护：Excel/WPS 打开 CSV 时会把 = + - @ 开头的文本解释为公式
                if ($escapeFormula && $text !== '' && preg_match('/^[=+\-@\t\r]/', $text) === 1) {
                    $text = "'".$text;
                }
                $encoded[] = self::encodeField($text, $delimiter, $enclosure);
            }
            $output .= implode($delimiter, $encoded).$newline;
        }

        return $output;
    }

    /**
     * 写入 CSV 文件
     *
     * @param  array<int,array<int,mixed>>  $rows
     * @param  string  $filePath  文件路径
     * @param  array  $options  可选配置参数（详见方法说明与 docs/参数字典）；默认 []
     * 可选参数 $options 枚举（类型 / 默认值 / 含义）：
     *   - `delimiter`（string，默认 ','）：字段分隔符（单字符）
     *   - `enclosure`（string，默认 "'"）：文本包围符（单字符，实际默认双引号）
     *   - `newline`（string，默认 "\r\n"）：行结束符
     *   - `bom`（bool，默认 true）：是否写入 UTF-8 BOM（Excel 中文兼容）
     *   - `escape_formula`（bool，默认 true）：是否为 = + - @ 开头字段加单引号防 CSV 公式注入
     *   - `encoding`（string|null，默认 null）：读取时字符编码，null 自动探测 UTF-8/GBK
     *   - `max_source_size`（int，默认 52428800）：CSV 源文件最大字节数
     *   - `max_rows`（int，默认 1048576）：最大行数
     *   - `max_field_length`（int，默认 1048576）：单字段最大字符数
     *   - `max_grid_cells`（int，默认 5000000）：网格元素总数上限
     *   - `sheet_name`（string，默认 Sheet1）：CSV 转工作表时的工作表名
     *
     * @return int 写入字节数
     */
    public static function write(string $filePath, array $rows, array $options = []): int
    {
        if (str_contains($filePath, "\0")) {
            throw new InvalidFormatException('CSV 保存路径包含非法 NUL 字节');
        }
        // CSV 内容可能被注入 PHP/脚本代码：扩展名白名单 + 落盘守卫（0444 可访问不可执行 + 系统目录保护）
        $extension = strtolower((string) pathinfo($filePath, PATHINFO_EXTENSION));
        if (! in_array($extension, ['csv', 'txt', 'tsv', 'tab', 'dat'], true)) {
            throw new WriteException("CSV 仅允许保存到文本类扩展名（csv/txt/tsv/tab/dat）：{$filePath}");
        }
        try {
            FileGuard::assertSafeTarget($filePath);
        } catch (\RuntimeException $exception) {
            throw new WriteException($exception->getMessage(), 0, $exception);
        }
        $directory = dirname($filePath);
        if (! is_dir($directory) && ! @mkdir($directory, 0755, true) && ! is_dir($directory)) {
            throw new WriteException("无法创建 CSV 保存目录：{$directory}");
        }
        FileGuard::assertDiskBudget($directory);
        $binary = self::binary($rows, $options);
        try {
            $written = FileGuard::writeReadOnly($filePath, $binary);
        } catch (\RuntimeException $exception) {
            throw new WriteException($exception->getMessage(), 0, $exception);
        }

        return $written;
    }

    /**
     * 根据首行内容自动探测分隔符
     *
     * @param  string  $line  参数 line
     * @return string 字符串结果
     */
    private static function detectDelimiter(string $line): string
    {
        $candidates = [',', "\t", ';', '|'];
        $sample = substr($line, 0, 8192);
        $best = ',';
        $bestCount = -1;
        foreach ($candidates as $candidate) {
            $count = substr_count($sample, $candidate);
            if ($count > $bestCount) {
                $bestCount = $count;
                $best = $candidate;
            }
        }

        return $best;
    }

    /**
     * 对 CSV 行数组中以 = 开头的公式单元格求值并替换为计算结果。
     *
     * 仅对白名单安全函数生效；危险公式（DDE/WEBSERVICE 等）保持原样，
     * 由后续 escape_formula 防注入逻辑处理。
     *
     * @param  array<int,array<int,mixed>>  $rows  原始行数组
     * @param  string  $sheetName  虚拟工作表名
     * @param  array<string,string>|null  $formulas  可选：输出检测到的公式映射
     * @return array<int,array<int,mixed>> 求值后的行数组
     */
    private static function evaluateRows(array $rows, string $sheetName, ?array &$formulas = null): array
    {
        $sheetName = Cell::sanitizeSheetName($sheetName);
        $values = [];
        $formulaMap = [];
        $maxCol = 0;
        foreach (array_values($rows) as $rowIndex => $row) {
            $cells = is_array($row) ? array_values($row) : [$row];
            $maxCol = max($maxCol, count($cells));
            foreach ($cells as $colIndex => $value) {
                $ref = Cell::indexToColumn((int) $colIndex).($rowIndex + 1);
                if (is_string($value) && str_starts_with($value, '=')) {
                    $expression = substr($value, 1);
                    if (Security::formulaRisk($expression) === null
                        && preg_match(Formula::SPECIAL_FORMULA_PATTERN, $expression) !== 1) {
                        $formulaMap[$ref] = $expression;
                        continue;
                    }
                }
                // 超长数字与超精度文本保持精确字符串，避免公式求值前先被浮点截断
                $values[$rowIndex][$colIndex] = is_string($value)
                    ? (OfficeUtil::parseNumberText($value) ?? $value)
                    : $value;
            }
        }
        if ($formulaMap === []) {
            return $rows;
        }
        $engine = new Formula([$sheetName => $values], [$sheetName => $formulaMap]);
        $engine->evaluateAll();
        $result = [];
        foreach (array_values($rows) as $rowIndex => $row) {
            $cells = is_array($row) ? array_values($row) : [$row];
            $line = [];
            for ($colIndex = 0; $colIndex < $maxCol; $colIndex++) {
                $ref = Cell::indexToColumn($colIndex).($rowIndex + 1);
                if (isset($formulaMap[$ref])) {
                    $computed = $engine->value($sheetName, $ref);
                    if ($formulas !== null) {
                        $formulas[$ref] = $formulaMap[$ref];
                    }
                    $line[$colIndex] = $computed !== null && ! Formula::isError($computed)
                        ? (is_bool($computed) ? ($computed ? 1 : 0) : $computed)
                        : ($cells[$colIndex] ?? null);
                } else {
                    $line[$colIndex] = $cells[$colIndex] ?? null;
                }
            }
            $result[$rowIndex] = $line;
        }

        return $result;
    }

    /**
     * 编码单个 CSV 字段（按 RFC 4180 转义）
     *
     * @param  string  $text  文本内容
     * @param  string  $delimiter  分隔符
     * @param  string  $enclosure  包围符
     * @return string 字符串结果
     */
    private static function encodeField(string $text, string $delimiter, string $enclosure): string
    {
        if (str_contains($text, $delimiter) || str_contains($text, $enclosure)
            || str_contains($text, "\r") || str_contains($text, "\n")) {
            return $enclosure.str_replace($enclosure, $enclosure.$enclosure, $text).$enclosure;
        }

        return $text;
    }
}
