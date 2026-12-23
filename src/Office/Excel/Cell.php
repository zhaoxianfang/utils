<?php

/**
 * ============================================================================
 * Excel 单元格坐标、区域与通用转义工具
 * ============================================================================
 *
 * 统一供 Import / Export / Csv 复用，消除重复的坐标解析与字符串清洗逻辑。
 * 所有行列索引均为 0 起始，row_number / col_letter / ref 为 1 起始的 Excel 表示。
 *
 * @package     zxf\Utils\Office\Excel
 */

declare(strict_types=1);

namespace zxf\Utils\Office\Excel;

use Generator;
use zxf\Utils\Office\OfficeUtil;

/**
 * 单元格坐标与区域工具
 */
final class Cell
{
    /** @var int Excel 单表最大行数 */
    public const MAX_ROWS = 1048576;

    /** @var int Excel 单表最大列数（XFD） */
    public const MAX_COLUMNS = 16384;

    /** @var string 单元格坐标正则 */
    private const REF_PATTERN = '/^([A-Za-z]{1,3})([1-9]\d{0,6})$/';

    /**
     * Excel 列字母转 0 起始列索引（A=0, Z=25, AA=26, XFD=16383）
     *
     * @param  string  $column  列字母或列索引
     * @return int 合法返回 >= 0，非法返回 -1
     */
    public static function columnToIndex(string $column): int
    {
        $column = strtoupper(trim($column));
        if (preg_match('/^[A-Z]{1,3}$/', $column) !== 1) {
            return -1;
        }
        $index = 0;
        foreach (str_split($column) as $char) {
            $index = $index * 26 + (ord($char) - 64);
        }
        $index--;

        return $index < self::MAX_COLUMNS ? $index : -1;
    }

    /**
     * 0 起始列索引转 Excel 列字母
     *
     * @param  int  $index  索引
     * @return string 字符串结果
     */
    public static function indexToColumn(int $index): string
    {
        if ($index < 0 || $index >= self::MAX_COLUMNS) {
            return '';
        }
        $letters = '';
        $current = $index + 1;
        while ($current > 0) {
            $current--;
            $letters = chr(65 + ($current % 26)).$letters;
            $current = intdiv($current, 26);
        }

        return $letters;
    }

    /**
     * 解析单元格坐标（如 B7）
     *
     * @param  string  $ref  单元格或区域引用
     * @return array{ref:string,row:int,col:int,row_number:int,col_letter:string}|null
     */
    public static function parseRef(string $ref): ?array
    {
        $ref = strtoupper(trim($ref));
        if (preg_match(self::REF_PATTERN, $ref, $matches) !== 1) {
            return null;
        }
        $columnIndex = self::columnToIndex($matches[1]);
        $rowNumber = (int) $matches[2];
        if ($columnIndex < 0 || $rowNumber < 1 || $rowNumber > self::MAX_ROWS) {
            return null;
        }

        return [
            'ref' => $matches[1].$rowNumber,
            'row' => $rowNumber - 1,
            'col' => $columnIndex,
            'row_number' => $rowNumber,
            'col_letter' => $matches[1],
        ];
    }

    /**
     * 判断是否为合法单元格坐标
     *
     * @param  string  $ref  单元格或区域引用
     * @return bool 成功返回 true，失败返回 false
     */
    public static function isValidRef(string $ref): bool
    {
        return self::parseRef($ref) !== null;
    }

    /**
     * 解析单元格区域（如 A1:C3、C3:A1、A1）
     *
     * 坐标顺序颠倒时自动规范化，返回 0 起始行列边界与宽高。
     *
     * @param  string  $range  区域引用（如 A1:C3）
     * @return array{ref:string,start_row:int,end_row:int,start_col:int,end_col:int,width:int,height:int}|null
     */
    public static function parseRange(string $range): ?array
    {
        $range = strtoupper(trim($range));
        if ($range === '') {
            return null;
        }
        $parts = explode(':', $range);
        if (count($parts) === 1) {
            $single = self::parseRef($parts[0]);
            if ($single === null) {
                return null;
            }

            return [
                'ref' => $single['ref'],
                'start_row' => $single['row'],
                'end_row' => $single['row'],
                'start_col' => $single['col'],
                'end_col' => $single['col'],
                'width' => 1,
                'height' => 1,
            ];
        }
        if (count($parts) !== 2) {
            return null;
        }
        $start = self::parseRef($parts[0]);
        $end = self::parseRef($parts[1]);
        if ($start === null || $end === null) {
            return null;
        }
        $startRow = min($start['row'], $end['row']);
        $endRow = max($start['row'], $end['row']);
        $startCol = min($start['col'], $end['col']);
        $endCol = max($start['col'], $end['col']);
        $startLetter = self::indexToColumn($startCol);
        $endLetter = self::indexToColumn($endCol);

        return [
            'ref' => $startLetter.($startRow + 1).':'.$endLetter.($endRow + 1),
            'start_row' => $startRow,
            'end_row' => $endRow,
            'start_col' => $startCol,
            'end_col' => $endCol,
            'width' => $endCol - $startCol + 1,
            'height' => $endRow - $startRow + 1,
        ];
    }

    /**
     * 判断是否为合法单元格区域
     *
     * @param  string  $range  区域引用（如 A1:C3）
     * @return bool 成功返回 true，失败返回 false
     */
    public static function isValidRange(string $range): bool
    {
        return self::parseRange($range) !== null;
    }

    /**
     * 规范化区域表示（A1:C3 / C3:A1 统一为 A1:C3）
     *
     * @param  string  $range  区域引用（如 A1:C3）
     * @return ?string ?string 类型结果
     */
    public static function normalizeRange(string $range): ?string
    {
        return self::parseRange($range)['ref'] ?? null;
    }

    /**
     * 解析行范围（如 "1:3" 或 "5"），返回 0 起始行边界
     *
     * @param  string  $range  区域引用（如 A1:C3）
     * @return array{0:int,1:int}|null
     */
    public static function parseRowRange(string $range): ?array
    {
        $parts = explode(':', trim($range));
        if (count($parts) > 2) {
            return null;
        }
        $rows = [];
        foreach ($parts as $part) {
            if (preg_match('/^[1-9]\d{0,6}$/', trim($part)) !== 1) {
                return null;
            }
            $number = (int) trim($part);
            if ($number < 1 || $number > self::MAX_ROWS) {
                return null;
            }
            $rows[] = $number - 1;
        }

        return [min($rows), max($rows)];
    }

    /**
     * 解析列范围（如 "A:C" 或 "D"），返回 0 起始列边界
     *
     * @param  string  $range  区域引用（如 A1:C3）
     * @return array{0:int,1:int}|null
     */
    public static function parseColumnRange(string $range): ?array
    {
        $parts = explode(':', strtoupper(trim($range)));
        if (count($parts) > 2) {
            return null;
        }
        $columns = [];
        foreach ($parts as $part) {
            $index = self::columnToIndex(trim($part));
            if ($index < 0) {
                return null;
            }
            $columns[] = $index;
        }

        return [min($columns), max($columns)];
    }

    /**
     * 遍历区域内的所有单元格（生成器，避免大区域一次性数组化）
     *
     * @param  string  $range  区域引用（如 A1:C3）
     * @return Generator<int,array{row:int,col:int,row_number:int,col_letter:string,ref:string}>
     */
    public static function rangeCells(string $range): Generator
    {
        $bounds = self::parseRange($range);
        if ($bounds === null) {
            return;
        }
        for ($rowIndex = $bounds['start_row']; $rowIndex <= $bounds['end_row']; $rowIndex++) {
            for ($columnIndex = $bounds['start_col']; $columnIndex <= $bounds['end_col']; $columnIndex++) {
                $colLetter = self::indexToColumn($columnIndex);
                yield [
                    'row' => $rowIndex,
                    'col' => $columnIndex,
                    'row_number' => $rowIndex + 1,
                    'col_letter' => $colLetter,
                    'ref' => $colLetter.($rowIndex + 1),
                ];
            }
        }
    }

    /**
     * 判断坐标是否落在区域内
     *
     * @param  int  $rowIndex  行索引（0 起始）
     * @param  int  $columnIndex  列索引（0 起始）
     * @param  string  $range  区域引用（如 A1:C3）
     * @return bool 成功返回 true，失败返回 false
     */
    public static function coordInRange(int $rowIndex, int $columnIndex, string $range): bool
    {
        $bounds = self::parseRange($range);
        if ($bounds === null) {
            return false;
        }

        return $rowIndex >= $bounds['start_row'] && $rowIndex <= $bounds['end_row']
            && $columnIndex >= $bounds['start_col'] && $columnIndex <= $bounds['end_col'];
    }

    /**
     * 清洗工作表名称（Excel/WPS 限制 31 字符且禁用 \ / ? * [ ] :）
     *
     * @param  string  $name  名称
     * @return string 字符串结果
     */
    public static function sanitizeSheetName(string $name): string
    {
        $name = preg_replace('/[\x00-\x1F\x7F]/', '', trim($name)) ?? '';
        $name = str_replace(['\\', '/', '?', '*', '[', ']', ':'], '_', $name);
        $name = mb_substr($name, 0, 31, 'UTF-8');

        return $name !== '' ? $name : 'Sheet';
    }

    /**
     * XML 1.0 文本转义，剔除非法控制字符与孤立 UTF-16 代理项
     *
     * @param  string  $value  值
     * @return string 字符串结果
     */
    public static function escapeXml(string $value): string
    {
        return OfficeUtil::escapeXml($value);
    }

    /**
     * 清洗下载文件名（移除路径分隔符、控制字符与 HTTP 头危险字符）
     *
     * @param  string  $name  名称
     * @return string 字符串结果
     */
    public static function sanitizeFileName(string $name): string
    {
        return OfficeUtil::sanitizeFileName($name);
    }

    /**
     * 将数字无损格式化为 OOXML 可接受的字符串
     *
     * PHP 的 (string)$float 受 ini precision 限制会截断有效数字，
     * json_encode 使用 serialize_precision（默认 -1，最短往返表示）可完整保真。
     *
     * @param  int|float  $value  值
     * @return string 字符串结果
     */
    public static function formatNumber(int|float $value): string
    {
        return OfficeUtil::formatNumber($value);
    }
}
