<?php

/**
 * ============================================================================
 * Excel 常用样式预设与数字格式常量
 * ============================================================================
 *
 * 提供开箱即用的样式数组，直接传给 Export 的 styles / numberFormats 选项，
 * 避免在每个业务文件里重复拼装边框、对齐与配色。
 *
 * @package     zxf\Utils\Office\Excel
 */

declare(strict_types=1);

namespace zxf\Utils\Office\Excel;

/**
 * 样式预设集合
 */
final class Style
{
    /** @var string 常规数字 */
    public const FORMAT_GENERAL = 'General';

    /** @var string 整数（千分位） */
    public const FORMAT_INTEGER = '#,##0';

    /** @var string 两位小数（千分位） */
    public const FORMAT_DECIMAL = '#,##0.00';

    /** @var string 人民币金额（千分位、两位小数） */
    public const FORMAT_CURRENCY = '"¥"#,##0.00';

    /** @var string 美元金额 */
    public const FORMAT_USD = '"$"#,##0.00';

    /** @var string 百分比（两位小数） */
    public const FORMAT_PERCENT = '0.00%';

    /** @var string 百分比（整数） */
    public const FORMAT_PERCENT_INT = '0%';

    /** @var string 日期 */
    public const FORMAT_DATE = 'yyyy-mm-dd';

    /** @var string 日期时间 */
    public const FORMAT_DATETIME = 'yyyy-mm-dd hh:mm:ss';

    /** @var string 时间 */
    public const FORMAT_TIME = 'hh:mm:ss';

    /** @var string 文本（强制按文本解释，防公式注入） */
    public const FORMAT_TEXT = '@';

    /** @var string 科学计数法 */
    public const FORMAT_SCIENTIFIC = '0.00E+00';

    /** @var string 会计金额（负数红字括号） */
    public const FORMAT_ACCOUNTING = '"¥"#,##0.00;[Red]("¥"#,##0.00);"-"';

    /** @var string 美元会计金额 */
    public const FORMAT_ACCOUNTING_USD = '"$"#,##0.00;[Red]("$"#,##0.00);"-"';

    /** @var string 整数（负数红字） */
    public const FORMAT_INTEGER_RED_NEG = '#,##0;[Red]-#,##0';

    /** @var string 两位小数（负数红字） */
    public const FORMAT_DECIMAL_RED_NEG = '#,##0.00;[Red]-#,##0.00';

    /** @var string 百分比（负数红字） */
    public const FORMAT_PERCENT_RED_NEG = '0.00%;[Red]-0.00%';

    /** @var string 千位缩写（如 12,345 → 12千） */
    public const FORMAT_THOUSANDS = '#,##0,"千"';

    /** @var string 分数 */
    public const FORMAT_FRACTION = '# ?/?';

    /** @var string 累计时长（超过 24 小时不归零） */
    public const FORMAT_ELAPSED_TIME = '[h]:mm:ss';

    /** @var string 紧凑日期 yymmdd（适合编号/批次） */
    public const FORMAT_DATE_COMPACT = 'yymmdd';

    /** @var string 年月 */
    public const FORMAT_DATE_YM = 'yyyy-mm';

    /** @var string 中文日期（2026年12月23日） */
    public const FORMAT_DATE_CN = 'yyyy"年"m"月"d"日"';

    /** @var string 季度标签（如 2026年第4季度） */
    public const FORMAT_QUARTER = 'yyyy"年第"q"季度"';

    /** @var string 带星期日期 */
    public const FORMAT_DATE_WEEKDAY = 'yyyy-mm-dd dddd';

    /** @var string 欧元金额 */
    public const FORMAT_EUR = '"€"#,##0.00';

    /** @var string 港币金额 */
    public const FORMAT_HKD = '"HK$"#,##0.00';

    /** @var string 英镑金额 */
    public const FORMAT_GBP = '"£"#,##0.00';

    /** @var string 人民币金额（负数红字减号） */
    public const FORMAT_CURRENCY_RED = '"¥"#,##0.00;[Red]-"¥"#,##0.00';

    /** @var string 会计标准格式（对齐占位符 + 负数红字括号 + 零值短横） */
    public const FORMAT_ACCOUNTING_ALIGN = '_(* #,##0.00_);_(* (#,##0.00);_(* "-"_);_(@_)';

    /** @var string 差异额（正负号） */
    public const FORMAT_CHANGE = '+#,##0.00;-#,##0.00;0.00';

    /** @var string 差异率（正负号百分比） */
    public const FORMAT_CHANGE_PERCENT = '+0.00%;-0.00%;0.00%';

    /** @var string 百分比（负数红字括号 + 零值短横） */
    public const FORMAT_PERCENT_ACCOUNTING = '0.00%;[Red](0.00%);"-"';

    /** @var string 千元缩写（保留一位小数） */
    public const FORMAT_THOUSANDS_DECIMAL = '#,##0.0,"千"';

    /** @var string 百万缩写（保留两位小数） */
    public const FORMAT_MILLION = '#,##0.00,,"百万"';

    /** @var string 分数报价 1/16（美债/美股指数的传统报价） */
    public const FORMAT_FRACTION_16 = '# ??/16';

    /** @var string 分数报价 1/32 */
    public const FORMAT_FRACTION_32 = '# ??/32';

    /** @var string 基点 bp（利率变动） */
    public const FORMAT_BASIS_POINT = '0" bp"';

    /** @var string 默认表头填充色（深蓝） */
    public const COLOR_HEADER_BG = '4472C4';

    /** @var string 默认标题填充色（藏蓝） */
    public const COLOR_TITLE_BG = '1F4E78';

    /** @var string 默认斑马纹填充色（浅蓝） */
    public const COLOR_ZEBRA_BG = 'D9E1F2';

    /** @var string 默认汇总行填充色（浅灰） */
    public const COLOR_TOTAL_BG = 'EDEDED';

    /**
     * 表头样式（加粗、白字、深蓝底、居中、自动换行、细边框）
     *
     * @return array<string,mixed>
     */
    public static function header(): array
    {
        return [
            'bold' => true,
            'color' => 'FFFFFF',
            'fill' => self::COLOR_HEADER_BG,
            'align' => 'center',
            'valign' => 'center',
            'wrap' => true,
            'border' => true,
        ];
    }

    /**
     * 大标题样式（14 号加粗、白字、藏蓝底、居中）
     *
     * @return array<string,mixed>
     */
    public static function title(): array
    {
        return [
            'bold' => true,
            'font_size' => 14,
            'color' => 'FFFFFF',
            'fill' => self::COLOR_TITLE_BG,
            'align' => 'center',
            'valign' => 'center',
        ];
    }

    /**
     * 汇总行样式（加粗、浅灰底、细边框）
     *
     * @return array<string,mixed>
     */
    public static function total(): array
    {
        return [
            'bold' => true,
            'fill' => self::COLOR_TOTAL_BG,
            'border' => true,
        ];
    }

    /**
     * 斑马纹行样式（浅蓝底、细边框）
     *
     * @return array<string,mixed>
     */
    public static function zebra(): array
    {
        return [
            'fill' => self::COLOR_ZEBRA_BG,
            'border' => true,
        ];
    }

    /**
     * 细边框单元格样式
     *
     * @return array<string,mixed>
     */
    public static function bordered(): array
    {
        return ['border' => true, 'valign' => 'center'];
    }

    /**
     * 金额样式
     *
     * @param  bool  $usd  参数 usd；默认 false
     * @return array<string,mixed>
     */
    public static function currency(bool $usd = false): array
    {
        return [
            'format' => $usd ? self::FORMAT_USD : self::FORMAT_CURRENCY,
            'align' => 'right',
        ];
    }

    /**
     * 百分比样式
     *
     * @return array<string,mixed>
     */
    public static function percent(): array
    {
        return ['format' => self::FORMAT_PERCENT, 'align' => 'right'];
    }

    /**
     * 日期样式
     *
     * @return array<string,mixed>
     */
    public static function date(): array
    {
        return ['format' => self::FORMAT_DATE, 'align' => 'center'];
    }

    /**
     * 日期时间样式
     *
     * @return array<string,mixed>
     */
    public static function dateTime(): array
    {
        return ['format' => self::FORMAT_DATETIME, 'align' => 'center'];
    }

    /**
     * 强制文本样式（使以 = + - @ 开头的内容不被解释为公式）
     *
     * @return array<string,mixed>
     */
    public static function text(): array
    {
        return ['format' => self::FORMAT_TEXT];
    }

    /**
     * 自定义小数位数字样式（支持千分位与负数红字）
     *
     * @param  int  $decimals  小数位数（0..8）
     * @param  bool  $thousands  是否启用千分位
     * @param  bool  $negativeRed  负数是否红字显示
     * @return array<string,mixed>
     */
    public static function fixed(int $decimals = 2, bool $thousands = true, bool $negativeRed = false): array
    {
        $decimals = max(0, min(8, $decimals));
        $integer = $thousands ? '#,##0' : '0';
        $fraction = $decimals > 0 ? '.'.str_repeat('0', $decimals) : '';
        $positive = $integer.$fraction;

        return [
            'format' => $negativeRed ? $positive.';[Red]-'.$positive : $positive,
            'align' => 'right',
        ];
    }

    /**
     * 会计金额样式（负数红字括号）
     *
     * @param  bool  $usd  是否使用美元
     * @return array<string,mixed>
     */
    public static function accounting(bool $usd = false): array
    {
        return ['format' => $usd ? self::FORMAT_ACCOUNTING_USD : self::FORMAT_ACCOUNTING, 'align' => 'right'];
    }

    /**
     * 累计时长样式（如 35:20:00）
     *
     * @return array<string,mixed>
     */
    public static function elapsedTime(): array
    {
        return ['format' => self::FORMAT_ELAPSED_TIME, 'align' => 'center'];
    }

    /**
     * 自定义货币金额样式（支持正数/负数红字括号/零值短横）
     *
     * @param  string  $symbol  货币符号（如 ¥、$、€、HK$）
     * @param  int  $decimals  小数位数（0..6）
     * @param  bool  $negativeRed  负数是否红字
     * @param  bool  $parentheses  负数是否使用会计括号
     * @return array<string,mixed>
     */
    public static function money(string $symbol = '¥', int $decimals = 2, bool $negativeRed = true, bool $parentheses = true): array
    {
        $decimals = max(0, min(6, $decimals));
        $fraction = $decimals > 0 ? '.'.str_repeat('0', $decimals) : '';
        $negative = $parentheses ? '('.$symbol.'#,##0'.$fraction.')' : '-'.$symbol.'#,##0'.$fraction;
        $format = '"'.$symbol.'"#,##0'.$fraction.';'
            .($negativeRed ? '[Red]' : '').$negative.';"-"';

        return ['format' => $format, 'align' => 'right'];
    }

    /**
     * 差异额 / 差异率样式（正数带 +、负数带 -，按中文财务习惯红涨绿跌可选）
     *
     * @param  bool  $percent  true 为百分比差异率，false 为金额差异额
     * @param  bool  $colorMark  是否启用红正绿负着色
     * @return array<string,mixed>
     */
    public static function change(bool $percent = false, bool $colorMark = false): array
    {
        $positive = $percent ? '+0.00%' : '+#,##0.00';
        $negative = $percent ? '-0.00%' : '-#,##0.00';
        $zero = $percent ? '0.00%' : '0.00';
        $format = $positive.';'.($colorMark ? '[Green]'.$negative : $negative).';'.$zero;

        return ['format' => $format, 'align' => 'right'];
    }

    /**
     * 汇总行样式（加粗、浅灰底、上细下双边框，适配利润表/资产负债表合计行）
     *
     * @return array<string,mixed>
     */
    public static function totalRow(): array
    {
        return [
            'bold' => true,
            'fill' => self::COLOR_TOTAL_BG,
            'border' => [
                'top' => ['style' => 'thin', 'color' => '808080'],
                'bottom' => ['style' => 'double', 'color' => '808080'],
            ],
        ];
    }

    /**
     * 可编辑输入区样式（浅黄底、蓝字、细边框，与公式区视觉区分）
     *
     * @return array<string,mixed>
     */
    public static function inputCell(): array
    {
        return [
            'fill' => 'FFF2CC',
            'color' => '0000FF',
            'border' => true,
            'align' => 'right',
        ];
    }

    /**
     * 公式计算区样式（浅灰蓝底、黑字、细边框）
     *
     * @return array<string,mixed>
     */
    public static function formulaCell(): array
    {
        return [
            'fill' => 'F2F5FA',
            'border' => true,
            'align' => 'right',
        ];
    }

    /**
     * 按区域批量生成斑马纹样式映射
     *
     * 例：Style::zebraRows('A', 'F', 2, 20, 2, 0)
     * 为第 3、5、7... 行（相对起始行偏移 1、3、5...）生成浅蓝底样式。
     *
     * @param  string  $startColumn  起始列字母
     * @param  string  $endColumn    结束列字母
     * @param  int  $startRow  起始行号（1 起始）
     * @param  int  $rowCount  数据行数
     * @param  int  $stripeEvery  每隔几行着色（默认 2）
     * @param  int  $stripeOffset  着色偏移（0 = 偶数行着色）
     * @param  int  $maxStyles  最多生成的样式条目数，防止误用造成巨型数组
     * @return array<string,array<string,mixed>>
     */
    public static function zebraRows(
        string $startColumn,
        string $endColumn,
        int $startRow,
        int $rowCount,
        int $stripeEvery = 2,
        int $stripeOffset = 0,
        int $maxStyles = 2000
    ): array {
        $startColIndex = Cell::columnToIndex($startColumn);
        $endColIndex = Cell::columnToIndex($endColumn);
        if ($startColIndex < 0 || $endColIndex < $startColIndex || $startRow < 1 || $rowCount < 1 || $stripeEvery < 1) {
            return [];
        }
        $startLetter = Cell::indexToColumn($startColIndex);
        $endLetter = Cell::indexToColumn($endColIndex);
        $styles = [];
        $stripe = self::zebra();
        for ($offset = 0; $offset < $rowCount && count($styles) < $maxStyles; $offset++) {
            if (($offset + 1) % $stripeEvery !== $stripeOffset % $stripeEvery) {
                continue;
            }
            $rowNumber = $startRow + $offset;
            $styles[$startLetter.$rowNumber.':'.$endLetter.$rowNumber] = $stripe;
        }

        return $styles;
    }
}
