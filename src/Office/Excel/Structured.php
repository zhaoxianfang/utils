<?php

/**
 * ============================================================================
 * Excel 结构化二维数组解析器
 * ============================================================================
 *
 * 在 Import::read() 原始工作簿结构之上，直接输出业务友好的「sheet序号 / row_序号 /
 * 单元格坐标或自定义列名」三级结构，并支持把单元格图片落盘路径回填到对应单元格。
 *
 * 纯 PHP 实现，不依赖任何第三方组件。
 *
 * @package     zxf\Utils\Office\Excel
 */

declare(strict_types=1);

namespace zxf\Utils\Office\Excel;

/**
 * 结构化二维数组解析器
 *
 * 典型用法：
 * ```php
 * // 1) 原样坐标键：sheet1 => ['title' => '表1', 'rows' => ['row_1' => ['A1' => '...']]]
 * $data = Structured::fromFile('/path/report.xlsx', [
 *     'image_path' => '/path/uploads/excel',
 * ]);
 *
 * // 2) 自定义列名：按 sheet 顺序传入每表列映射（1 起始列序号或列字母）
 * $data = Structured::fromFile('/path/report.xlsx', [
 *     'image_path' => '/path/uploads/excel',
 *     'image_namer' => fn (string $sheet, int $row, int $col, string $letter, string $ext) => $col.'.'.$ext,
 *     'columns' => [
 *         [1 => 'index', 2 => 'name', 3 => 'avatar', 4 => 'gender', 5 => 'age',
 *          6 => 'height', 7 => 'body_weight', 8 => 'vital_capacity', 9 => 'result'],
 *     ],
 * ]);
 * ```
 */
final class Structured
{
    /** @var array<int,string> 仅属于结构化解析、不传递给底层读取器的选项键 */
    private const FORMAT_OPTIONS = [
        'columns', 'image_url_prefix', 'sheet_prefix', 'row_prefix',
        'title_key', 'skip_empty_rows', 'keep_null_cells', 'cell_key_mode',
    ];

    /**
     * 直接把上传/导入的表格文件解析为结构化二维数组
     *
     * @param  string  $filePath  表格文件路径（.xlsx / .xlsm / .csv）
     * @param  array<string,mixed>  $options  读取与结构化选项
     * 可选参数 $options 枚举（类型 / 默认值 / 含义）：
     *   - `columns`（array，默认 []）：自定义列名配置，按工作表顺序给出每表列映射；
     *     内层键为 1 起始列序号（1 => A 列）或列字母（'A' => A 列），值为自定义列名；
     *     外层支持按顺序的列表（对应第 1、2… 张表）、'sheet1' / 'sheet_1' 形式或工作表标题作为键
     *   - `image_path`（string|null，默认 null）：单元格图片保存目录，设置后自动启用
     *     replace_image_value，把图片路径写入对应单元格
     *   - `image_namer`（callable|null，默认 null）：自定义图片文件名回调
     *   - `image_url_prefix`（string，默认 ''）：图片落盘路径转换为对外访问 URL 的前缀
     *   - `sheet_prefix`（string，默认 'sheet'）：工作表键前缀，默认输出 sheet1 / sheet2
     *   - `row_prefix`（string，默认 'row_'）：行键前缀
     *   - `title_key`（string，默认 'title'）：工作表标题键名
     *   - `skip_empty_rows`（bool，默认 false）：是否跳过整行无值的行
     *   - `keep_null_cells`（bool，默认 false）：是否保留空单元格的 null 值
     *   - `cell_key_mode`（string，默认 'auto'）：auto 表示有列名映射时使用列名、否则用单元格坐标；
     *     coord 强制使用坐标键；name 强制使用列名（未配置列名的列回退到坐标）
     *   - 其余选项同 Excel::read() / Import::read()，如 evaluate_formulas、row_range、security 等
     * @return array<string,array<string,mixed>> sheet1 => ['title' => ..., 'rows' => [...]]
     */
    public static function fromFile(string $filePath, array $options = []): array
    {
        $readOptions = $options;
        $formatOptions = [];
        foreach (self::FORMAT_OPTIONS as $key) {
            if (array_key_exists($key, $options)) {
                $formatOptions[$key] = $options[$key];
                unset($readOptions[$key]);
            }
        }

        // 配置了图片落盘目录时，默认把图片路径回填到对应单元格；调用方可显式关闭
        $imagePath = isset($readOptions['image_path']) ? (string) $readOptions['image_path'] : '';
        if ($imagePath !== '' && ! array_key_exists('replace_image_value', $readOptions)) {
            $readOptions['replace_image_value'] = true;
        }
        // 结构化结果默认不携带图片二进制，避免大表内存翻倍
        if (! array_key_exists('include_image_data', $readOptions)) {
            $readOptions['include_image_data'] = false;
        }
        if ($imagePath !== '') {
            $formatOptions['image_path'] = $imagePath;
        }

        $sheets = Excel::read($filePath, $readOptions);

        return self::format($sheets, $formatOptions['columns'] ?? [], $formatOptions);
    }

    /**
     * 把 Excel::read() 的结果格式化为结构化二维数组
     *
     * @param  array<string,array<string,mixed>>  $sheets  以工作表名为键的读取结果
     * @param  array<int|string,mixed>  $columns  自定义列名配置
     * @param  array<string,mixed>  $options  格式化选项（同 fromFile 的结构化选项）
     * @return array<string,array<string,mixed>> 结构化结果
     */
    public static function format(array $sheets, array $columns = [], array $options = []): array
    {
        $options['columns'] = $columns;
        $columnSets = self::normalizeColumns($columns);
        $sheetPrefix = isset($options['sheet_prefix']) && is_string($options['sheet_prefix']) && $options['sheet_prefix'] !== ''
            ? $options['sheet_prefix'] : 'sheet';
        $rowPrefix = isset($options['row_prefix']) && is_string($options['row_prefix']) && $options['row_prefix'] !== ''
            ? $options['row_prefix'] : 'row_';
        $titleKey = isset($options['title_key']) && is_string($options['title_key']) && $options['title_key'] !== ''
            ? $options['title_key'] : 'title';
        $skipEmptyRows = (bool) ($options['skip_empty_rows'] ?? false);
        $keepNullCells = (bool) ($options['keep_null_cells'] ?? false);
        $cellKeyMode = (string) ($options['cell_key_mode'] ?? 'auto');
        $imagePath = isset($options['image_path']) ? rtrim((string) $options['image_path'], '/\\') : '';
        $imageUrlPrefix = isset($options['image_url_prefix']) ? (string) $options['image_url_prefix'] : '';
        if ($imageUrlPrefix !== '') {
            $imageUrlPrefix = rtrim($imageUrlPrefix, '/\\').'/';
        }

        $result = [];
        $position = 0;
        foreach ($sheets as $sheetName => $sheet) {
            $currentPosition = $position;
            $position++;
            if (! is_array($sheet)) {
                continue;
            }
            $title = isset($sheet['name']) && (string) $sheet['name'] !== ''
                ? (string) $sheet['name'] : (string) $sheetName;
            $columnMap = $columnSets[$currentPosition]
                ?? $columnSets['sheet'.($currentPosition + 1)]
                ?? $columnSets['sheet_'.($currentPosition + 1)]
                ?? $columnSets[$title]
                ?? [];
            $useNames = $cellKeyMode !== 'coord' && $columnMap !== [];
            $rows = isset($sheet['rows']) && is_array($sheet['rows']) ? $sheet['rows'] : [];
            // 仅以真实行数组长度为准，避免外部传入畸形的 max_row 触发百万次空循环
            $maxRow = count($rows);

            $sheetKey = $sheetPrefix.($currentPosition + 1);
            $structuredRows = [];
            for ($rowIndex = 0; $rowIndex < $maxRow; $rowIndex++) {
                $row = isset($rows[$rowIndex]) && is_array($rows[$rowIndex]) ? $rows[$rowIndex] : [];
                $item = [];
                foreach ($row as $colIndex => $value) {
                    $colIndex = (int) $colIndex;
                    if ($value === null && ! $keepNullCells) {
                        continue;
                    }
                    if ($useNames && isset($columnMap[$colIndex])) {
                        $key = $columnMap[$colIndex];
                    } elseif ($cellKeyMode === 'name') {
                        continue;
                    } else {
                        $key = Cell::indexToColumn($colIndex).($rowIndex + 1);
                    }
                    if (is_string($value) && $imageUrlPrefix !== '' && $imagePath !== '') {
                        $normalizedPath = rtrim(str_replace('\\', '/', $imagePath), '/');
                        $normalizedValue = str_replace('\\', '/', $value);
                        // 要求目录边界一致，避免 /uploads/excel2/a.png 误命中 /uploads/excel 前缀
                        if ($normalizedValue === $normalizedPath
                            || str_starts_with($normalizedValue, $normalizedPath.'/')) {
                            $value = $imageUrlPrefix.ltrim(substr($normalizedValue, strlen($normalizedPath)), '/');
                        }
                    }
                    $item[$key] = $value;
                }
                if ($skipEmptyRows && $item === []) {
                    continue;
                }
                $structuredRows[$rowPrefix.($rowIndex + 1)] = $item;
            }

            $result[$sheetKey] = [$titleKey => $title, 'rows' => $structuredRows];
        }

        return $result;
    }

    /**
     * 规范化多表列名配置
     *
     * @param  array<int|string,mixed>  $columns  原始配置
     * @return array<int|string,array<int,string>> 工作表定位键 => [0 起始列索引 => 列名]
     */
    private static function normalizeColumns(array $columns): array
    {
        if ($columns === []) {
            return [];
        }
        $result = [];
        if (array_is_list($columns)) {
            foreach ($columns as $position => $map) {
                if (is_array($map)) {
                    $result[(int) $position] = self::normalizeColumnMap($map);
                }
            }

            return $result;
        }
        foreach ($columns as $key => $map) {
            if (! is_array($map)) {
                continue;
            }
            $normalized = self::normalizeColumnMap($map);
            if (is_int($key)) {
                $result[$key] = $normalized;
            } else {
                $result[(string) $key] = $normalized;
            }
        }

        return $result;
    }

    /**
     * 规范化单表列名配置：1 起始列序号或列字母统一为 0 起始索引
     *
     * @param  array<int|string,mixed>  $map  单表映射
     * @return array<int,string> 0 起始列索引 => 列名
     */
    private static function normalizeColumnMap(array $map): array
    {
        $result = [];
        foreach ($map as $key => $name) {
            if (! is_string($name) && ! is_int($name)) {
                continue;
            }
            $name = trim((string) $name);
            if ($name === '') {
                continue;
            }
            if (is_int($key)) {
                $colIndex = $key >= 1 ? $key - 1 : $key;
            } else {
                $letter = strtoupper(trim((string) $key));
                if (preg_match('/^[A-Z]{1,3}$/', $letter) === 1) {
                    $colIndex = Cell::columnToIndex($letter);
                } elseif (ctype_digit($letter)) {
                    $numeric = (int) $letter;
                    $colIndex = $numeric >= 1 ? $numeric - 1 : $numeric;
                } else {
                    $colIndex = -1;
                }
            }
            if ($colIndex >= 0 && $colIndex < Cell::MAX_COLUMNS) {
                $result[$colIndex] = $name;
            }
        }

        return $result;
    }
}
