<?php

/**
 * ============================================================================
 * Word 文档单位换算与通用工具
 * ============================================================================
 *
 * 集中处理 WordprocessingML / DrawingML 的各类度量单位换算与字符串清洗，
 * 供 Import / Export / Word 门面复用。所有单位换算严格遵循 ECMA-376 与
 * 真实 Office / WPS 样本中的取值约定：
 * - 字号 w:sz：半磅（half-point），12pt => 24
 * - 页面尺寸/边距/表格列宽 w:pgSz/w:pgMar/w:tcW：缇（twip / dxa，1/20 pt，1/1440 英寸）
 * - 段落间距 w:spacing before/after：缇（twip）
 * - 行距 w:spacing line：lineRule=auto 时为 1/240 行；exact/atLeast 时为缇
 * - 图片尺寸 wp:extent cx/cy：EMU（English Metric Units，1 英寸 = 914400）
 *
 * @package     zxf\Utils\Office\Word
 */

declare(strict_types=1);

namespace zxf\Utils\Office\Word;

use zxf\Utils\Office\OfficeUtil;

/**
 * Word 单位换算与工具
 */
final class Utils
{
    /** @var int 1 英寸对应的缇数（1440 twips = 1 inch） */
    public const TWIPS_PER_INCH = 1440;

    /** @var int 1 英寸对应的磅数 */
    public const POINTS_PER_INCH = 72;

    /** @var int 1 磅对应的缇数（1pt = 20 twips） */
    public const TWIPS_PER_POINT = 20;

    /** @var int 1 英寸对应的 EMU */
    public const EMU_PER_INCH = 914400;

    /** @var int 1 厘米对应的 EMU */
    public const EMU_PER_CM = 360000;

    /** @var int 1 毫米对应的 EMU */
    public const EMU_PER_MM = 36000;

    /** @var int 1 磅对应的 EMU */
    public const EMU_PER_POINT = 12700;

    /** @var int 屏幕默认 DPI（96dpi 下 1px = 9525 EMU） */
    public const DEFAULT_DPI = 96;

    /** @var int 1px（96dpi）对应的 EMU */
    public const EMU_PER_PX = 9525;

    /** @var int lineRule=auto 时 line 属性的分母（240 = 单倍行距） */
    public const LINE_AUTO_BASE = 240;

    /** @var int A4 纸宽度（缇） */
    public const A4_WIDTH = 11906;

    /** @var int A4 纸高度（缇） */
    public const A4_HEIGHT = 16838;

    /** @var int Letter 纸宽度（缇） */
    public const LETTER_WIDTH = 12240;

    /** @var int Letter 纸高度（缇） */
    public const LETTER_HEIGHT = 15840;

    /** @var array<string,array{0:int,1:int}> 常用纸张（缇，纵向 宽×高） */
    public const PAGE_SIZES = [
        'A3' => [16838, 23811],
        'A4' => [11906, 16838],
        'A5' => [8391, 11906],
        'B5' => [10006, 14173],
        'Letter' => [12240, 15840],
        'Legal' => [12240, 20160],
        // Tabloid（ledger）：11 × 17 英寸 = 15840 × 24480 缇
        'Tabloid' => [15840, 24480],
    ];

    /**
     * 磅转缇（用于页面尺寸、边距、表格列宽、段前段后）
     *
     * @param  float|int  $points  磅值
     * @return int 整数结果（字节数/索引/数量）
     */
    public static function pointsToTwips(float|int $points): int
    {
        return (int) round($points * self::TWIPS_PER_POINT);
    }

    /**
     * 缇转磅
     *
     * @param  int|float  $twips  缇值
     * @return float 浮点数结果
     */
    public static function twipsToPoints(int|float $twips): float
    {
        return $twips / self::TWIPS_PER_POINT;
    }

    /**
     * 毫米转缇
     *
     * @param  float|int  $millimeters  毫米值
     * @return int 整数结果（字节数/索引/数量）
     */
    public static function mmToTwips(float|int $millimeters): int
    {
        return (int) round($millimeters / 25.4 * self::TWIPS_PER_INCH);
    }

    /**
     * 厘米转缇
     *
     * @param  float|int  $centimeters  厘米值
     * @return int 整数结果（字节数/索引/数量）
     */
    public static function cmToTwips(float|int $centimeters): int
    {
        return (int) round($centimeters / 2.54 * self::TWIPS_PER_INCH);
    }

    /**
     * 英寸转缇
     *
     * @param  float|int  $inches  英寸值
     * @return int 整数结果（字节数/索引/数量）
     */
    public static function inchToTwips(float|int $inches): int
    {
        return (int) round($inches * self::TWIPS_PER_INCH);
    }

    /**
     * 磅转半磅（字号 w:sz）
     *
     * @param  float|int  $points  字号磅值
     * @return int 半磅整数值，Office/WPS 支持 0.5pt 步进，故四舍五入到最近整数
     */
    public static function pointsToHalfPoint(float|int $points): int
    {
        // 钳制在 Word 合法半磅范围（1..1638 磅）并过滤 NAN/INF，杜绝异常数值破坏文档
        if (is_float($points) && ! is_finite($points)) {
            return 21; // 10.5pt 默认正文
        }

        return (int) max(1, min(3276, round($points * 2)));
    }

    /**
     * 半磅转磅
     *
     * @param  int|float  $halfPoints  半磅值
     * @return float 浮点数结果
     */
    public static function halfPointToPoints(int|float $halfPoints): float
    {
        return $halfPoints / 2;
    }

    /**
     * 像素转 EMU（默认按 96dpi）
     *
     * @param  float|int  $pixels  像素值
     * @param  int  $dpi  目标 DPI
     * @return int 整数结果（字节数/索引/数量）
     */
    public static function pxToEmu(float|int $pixels, int $dpi = self::DEFAULT_DPI): int
    {
        return (int) round($pixels / $dpi * self::EMU_PER_INCH);
    }

    /**
     * EMU 转像素（默认按 96dpi）
     *
     * @param  int|float  $emu  EMU 值
     * @param  int  $dpi  DPI 分辨率；默认 self::DEFAULT_DPI
     * @return float 浮点数结果
     */
    public static function emuToPx(int|float $emu, int $dpi = self::DEFAULT_DPI): float
    {
        return $emu / self::EMU_PER_INCH * $dpi;
    }

    /**
     * 厘米转 EMU
     *
     * @param  float|int  $centimeters  厘米值
     * @return int 整数结果（字节数/索引/数量）
     */
    public static function cmToEmu(float|int $centimeters): int
    {
        return (int) round($centimeters * self::EMU_PER_CM);
    }

    /**
     * 毫米转 EMU
     *
     * @param  float|int  $millimeters  毫米值
     * @return int 整数结果（字节数/索引/数量）
     */
    public static function mmToEmu(float|int $millimeters): int
    {
        return (int) round($millimeters * self::EMU_PER_MM);
    }

    /**
     * 英寸转 EMU
     *
     * @param  float|int  $inches  英寸值
     * @return int 整数结果（字节数/索引/数量）
     */
    public static function inchToEmu(float|int $inches): int
    {
        return (int) round($inches * self::EMU_PER_INCH);
    }

    /**
     * EMU 转厘米
     *
     * @param  int|float  $emu  EMU 值
     * @return float 浮点数结果
     */
    public static function emuToCm(int|float $emu): float
    {
        return $emu / self::EMU_PER_CM;
    }

    /**
     * 将「长度描述」统一解析为 EMU，供图片尺寸使用
     *
     * 支持写法：
     * - int/float：按像素（96dpi）处理，如 640 => 640px
     * - '640px' / '5cm' / '50mm' / '2in' / '72pt' / '914400emu'：带单位后缀
     * - 纯数字字符串按像素处理
     *
     * @param  string|int|float  $length  长度值（数字或带单位字符串）
     * @return int EMU 值，无法解析返回 null 交由调用方处理
     */
    public static function lengthToEmu(string|int|float $length): ?int
    {
        if (is_int($length) || is_float($length)) {
            return $length <= 0 ? null : self::pxToEmu($length);
        }
        $value = trim($length);
        if ($value === '') {
            return null;
        }
        if (preg_match('/^(-?\d+(?:\.\d+)?)\s*([a-zA-Z]*)$/', $value, $matches) !== 1) {
            return null;
        }
        $number = (float) $matches[1];
        if ($number <= 0) {
            return null;
        }
        $unit = strtolower($matches[2] ?: 'px');

        return match ($unit) {
            'px' => self::pxToEmu($number),
            'emu' => (int) round($number),
            'cm' => self::cmToEmu($number),
            'mm' => self::mmToEmu($number),
            'in', 'inch', '"' => self::inchToEmu($number),
            'pt' => (int) round($number * self::EMU_PER_POINT),
            default => null,
        };
    }

    /**
     * 将「长度描述」统一解析为缇，供边距/列宽/段间距使用
     *
     * 支持写法：数字（按缇）、'12pt'、'2cm'、'10mm'、'1in'、'240'（裸数字按缇）。
     *
     * @param  string|int|float  $length  长度值（数字或带单位字符串）
     * @return int|null 无法解析返回 null
     */
    public static function lengthToTwips(string|int|float $length): ?int
    {
        if (is_float($length) && ! is_finite($length)) {
            return null;
        }
        $value = is_string($length) ? trim($length) : null;
        if ($value === '') {
            return null;
        }
        if ($value !== null) {
            if (preg_match('/^(-?\d+(?:\.\d+)?)\s*([a-zA-Z]*)$/', $value, $matches) !== 1) {
                return null;
            }
            $number = (float) $matches[1];
            $unit = strtolower($matches[2]);
            $twips = match ($unit) {
                '', 'twips', 'dxa' => (int) round($number),
                'pt' => self::pointsToTwips($number),
                'cm' => self::cmToTwips($number),
                'mm' => self::mmToTwips($number),
                'in', 'inch', '"' => self::inchToTwips($number),
                'px' => self::pointsToTwips($number * 72 / self::DEFAULT_DPI),
                default => null,
            };
        } else {
            $twips = (int) round($length);
        }
        if ($twips === null) {
            return null;
        }

        // 单处长度钳制在 ±22 英寸（±31680 twips），避免数值溢出造成 Word 修复提示
        return max(-31680, min(31680, $twips));
    }

    /**
     * 规范化颜色值为 OOXML 期望的 6 位十六进制（不带 #），非法时返回 null
     *
     * 支持：'#RGB'、'#RRGGBB'、'RGB'、'RRGGBB'、'auto'（保留 auto）。
     *
     * @param  string  $color  颜色值（6 位十六进制 RGB，不带 #）
     * @return ?string ?string 类型结果
     */
    public static function normalizeColor(string $color): ?string
    {
        $color = strtolower(trim($color));
        if ($color === 'auto' || $color === 'transparent') {
            return 'auto';
        }
        $color = ltrim($color, '#');
        if (preg_match('/^[0-9a-f]{3}$/', $color) === 1) {
            $color = $color[0].$color[0].$color[1].$color[1].$color[2].$color[2];
        }
        if (preg_match('/^[0-9a-f]{6}$/', $color) === 1) {
            return strtoupper($color);
        }

        return null;
    }

    /**
     * 十进制 RGB（0-255）转 OOXML 颜色
     *
     * @param  int  $red  参数 red
     * @param  int  $green  参数 green
     * @param  int  $blue  参数 blue
     * @return string 字符串结果
     */
    public static function rgbToHex(int $red, int $green, int $blue): string
    {
        $red = max(0, min(255, $red));
        $green = max(0, min(255, $green));
        $blue = max(0, min(255, $blue));

        return strtoupper(sprintf('%02X%02X%02X', $red, $green, $blue));
    }

    /**
     * XML 1.0 文本转义，剔除非法控制字符与孤立 UTF-16 代理项
     *
     * 与 Excel 类库同款实现，保证写入的 XML 可被 Office/WPS 严格解析。
     *
     * @param  string  $value  值
     * @return string 字符串结果
     */
    public static function escapeXml(string $value): string
    {
        return OfficeUtil::escapeXml($value);
    }

    /**
     * 清洗下载/落盘文件名（移除路径分隔符、控制字符与危险符号）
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
     * 避免 (string)$float 受 ini precision 截断，json_encode 使用
     * serialize_precision 最短往返表示可完整保真。
     *
     * @param  int|float  $value  值
     * @return string 字符串结果
     */
    public static function formatNumber(int|float $value): string
    {
        return OfficeUtil::formatNumber($value);
    }

    /**
     * 解析纸张名称或 [宽,高] 数组为 [缇宽, 缇高]
     *
     * @param  string|array{0:int|float,1:int|float}  $size  纸张名（A4/Letter…）或 [宽,高] 缇值
     * @param  bool  $landscape  是否横向
     * @return array{0:int,1:int}|null
     */
    public static function resolvePageSize(string|array $size, bool $landscape = false): ?array
    {
        if (is_array($size)) {
            $rawWidth = $size[0] ?? null;
            $rawHeight = $size[1] ?? null;
            if (! is_numeric($rawWidth) || ! is_numeric($rawHeight)) {
                return null;
            }
            $width = (int) $rawWidth;
            $height = (int) $rawHeight;
        } else {
            $preset = null;
            foreach (self::PAGE_SIZES as $name => $dims) {
                if (strcasecmp($name, $size) === 0) {
                    $preset = $dims;
                    break;
                }
            }
            if ($preset === null) {
                return null;
            }
            [$width, $height] = $preset;
        }
        if ($width <= 0 || $height <= 0) {
            return null;
        }

        return $landscape ? [$height, $width] : [$width, $height];
    }
}
