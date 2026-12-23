<?php

/**
 * ============================================================================
 * Office 模块共享基础工具（Word / Excel 共用，互不依赖）
 * ============================================================================
 *
 * 只收录 Word 与 Excel 都需要、且实现完全一致的通用字符串/数值处理，
 * 避免两侧各自复制一份产生不一致。Word 专属单位换算留在 Word\Utils，
 * Excel 专属坐标解析留在 Excel\Cell。
 *
 * @package     zxf\Utils\Office
 */

declare(strict_types=1);

namespace zxf\Utils\Office;

/**
 * Office 共享基础工具
 */
final class OfficeUtil
{
    /**
     * XML 1.0 文本转义：剔除非法控制字符与孤立 UTF-16 代理项后再转义
     *
     * @param  string  $value  原始文本
     * @return string 可直接放入 XML 元素文本或属性值的安全文本
     */
    public static function escapeXml(string $value): string
    {
        // 先剔除 ASCII 非法控制字符（字节级，不受非法 UTF-8 影响）
        $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value) ?? $value;
        // ENT_SUBSTITUTE 会把非法 UTF-8 序列（含孤立 UTF-16 代理项）替换为 U+FFFD，
        // 保证后续 /u 正则不会因非法字节返回 null，也避免写出非法 XML 字节流
        $value = htmlspecialchars($value, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        // 所有 XML 1.0 禁止的 Unicode 非字符首字节必为 EF/F0..F4；ASCII 与常用中文（E4..E9）
        // 可直接跳过该 Unicode 正则，大表/长文导出时显著降低 CPU 开销
        if (strpbrk($value, "\xEF\xF0\xF1\xF2\xF3\xF4") === false) {
            return $value;
        }
        // 再剔除 XML 1.0 禁止的 Unicode 非字符：U+FDD0..U+FDEF、U+FFFE/U+FFFF、
        // 以及 16 个平面末两位 U+nFFFE/U+nFFFF（它们会导致 Word/Excel 报"文件已损坏"）
        $nonCharacters = '/[\x{FDD0}-\x{FDEF}\x{FFFE}\x{FFFF}'
            .'\x{1FFFE}\x{1FFFF}\x{2FFFE}\x{2FFFF}\x{3FFFE}\x{3FFFF}'
            .'\x{4FFFE}\x{4FFFF}\x{5FFFE}\x{5FFFF}\x{6FFFE}\x{6FFFF}'
            .'\x{7FFFE}\x{7FFFF}\x{8FFFE}\x{8FFFF}\x{9FFFE}\x{9FFFF}'
            .'\x{10FFFE}\x{10FFFF}]/u';

        return preg_replace($nonCharacters, '', $value) ?? $value;
    }

    /**
     * 清洗下载/落盘文件名，杜绝路径穿越与危险控制字符
     *
     * 处理顺序：去首尾空白与控制字符 → 把路径分隔符和 Windows 保留字符替换为下划线
     * → 去首尾点号与空格 → 截断到 120 个 UTF-8 字符。
     *
     * @param  string  $name  原始文件名（可含路径）
     * @return string 清洗后的安全文件名；全部非法时返回空字符串
     */
    public static function sanitizeFileName(string $name): string
    {
        $name = preg_replace('/[\x00-\x1F\x7F]/', '', trim($name)) ?? '';
        $name = str_replace(['/', '\\', '"', ';', ':', '*', '?', '<', '>', '|'], '_', $name);
        $name = trim($name, '. ');

        return $name !== '' ? mb_substr($name, 0, 120, 'UTF-8') : '';
    }

    /**
     * 将整数或浮点数无损格式化为 OOXML 可接受的字符串
     *
     * 直接使用 (string)$float 会受 php.ini precision 影响截断有效数字；
     * json_encode 使用 serialize_precision（默认 -1，最短往返表示）可完整保真。
     * NaN / INF 归一为 '0'，避免写出非法 XML 数值。
     *
     * @param  int|float  $value  待格式化数值
     * @return string 无损数值字符串
     */
    public static function formatNumber(int|float $value): string
    {
        if (is_int($value)) {
            return (string) $value;
        }
        if (is_nan($value) || is_infinite($value)) {
            return '0';
        }
        $encoded = json_encode($value);

        return $encoded === false ? (string) $value : $encoded;
    }

    /**
     * 安全识别并解析数值文本（整数、浮点数、科学计数法、超长数字、超长数字字符串与空数据）
     *
     * 规则：
     * - null / 空串 / 纯空白 → null，绝不把空数据误判为 0
     * - 非十进制数值文本（十六进制、千分位、中文数字、带单位文本）→ 原样返回字符串
     * - 64 位整数范围内的整数 → int，完整保留精度
     * - 超出 int 范围的整数、有效数字超过 17 位或超出双精度范围的数值 → 原样返回精确字符串，
     *   避免 9007199254740993 / 6222021234567890123 等超长编号被转成 float 后丢失末位
     * - 其余合法数值 → float，输出由 formatNumber() 按最短往返格式保真
     *
     * @param  ?string  $raw  原始数值文本
     * @param  bool  $preserveOversized  是否保留超精度/超范围的原始精确字符串（默认 true）
     * @param  bool  $normalizeFloat  是否按 Excel 15 位有效数字归一化浮点尾差（默认 false，保持完整精度）
     * @return int|float|string|null 解析结果
     */
    public static function parseNumberText(?string $raw, bool $preserveOversized = true, bool $normalizeFloat = false): int|float|string|null
    {
        if ($raw === null) {
            return null;
        }
        $text = trim($raw);
        if ($text === '') {
            return null;
        }
        if (preg_match('/^([+-]?)(\d+(?:\.\d*)?|\.\d+)(?:[eE]([+-]?\d+))?$/D', $text, $matched) !== 1) {
            return $raw;
        }

        $sign = $matched[1];
        $mantissa = $matched[2];
        $exponent = isset($matched[3]) && $matched[3] !== '' ? (int) $matched[3] : 0;

        // 纯整数：先按十进制字符串与 64 位上下界比较，命中则返回精确 int，超界则保持字符串
        if (! str_contains($mantissa, '.') && $exponent === 0) {
            $digits = ltrim($mantissa, '0');
            if ($digits === '') {
                return 0;
            }
            // 前导零编号（如 0013800123456789 / 000123）具有编码语义，必须保留原文
            if (strlen($mantissa) > 1 && $mantissa[0] === '0') {
                return $preserveOversized ? $text : (int) $text;
            }
            $limit = $sign === '-' ? '9223372036854775808' : '9223372036854775807';
            $inRange = strlen($digits) < strlen($limit)
                || (strlen($digits) === strlen($limit) && strcmp($digits, $limit) <= 0);
            if ($inRange) {
                return (int) $text;
            }

            return $preserveOversized ? $text : (float) $text;
        }

        // 小数 / 科学计数法：统计有效数字，超过 IEEE 754 双精度最短往返能力（17 位）时保持精确字符串
        [$intPart, $fracPart] = array_pad(explode('.', $mantissa, 2), 2, '');
        $significant = rtrim(ltrim($intPart.$fracPart, '0'), '0');
        if ($preserveOversized && strlen($significant) > 17) {
            return $text;
        }
        $float = (float) $text;
        if (! is_finite($float) || ($float === 0.0 && $significant !== '')) {
            return $preserveOversized ? $text : 0.0;
        }

        return $normalizeFloat ? self::normalizeFloat($float) : $float;
    }

    /**
     * 按 Excel 15 位有效数字归一化公式计算产生的浮点尾差
     *
     * 仅用于公式计算结果（如 0.1+0.2=0.30000000000000004 → 0.3），
     * 不影响单元格原始高精度的逐位保真序列化。
     *
     * @param  float  $value  公式计算得到的浮点数
     * @return float 消除二进制尾差后的结果
     */
    public static function normalizeFloat(float $value): float
    {
        if (! is_finite($value) || $value == 0.0) {
            return $value;
        }
        $normalized = (float) str_replace(',', '.', sprintf('%.15G', $value));

        return is_finite($normalized) ? $normalized : $value;
    }

    /**
     * 把单元格值格式化为清爽可读的展示文本（消除浮点尾差，保留超长数字精确字符串）
     *
     * 与 formatNumber() 的区别：formatNumber() 追求二进制无损往返，
     * 本方法面向页面展示，按 Excel 15 位有效数字消除 0.30000000000000004 这类尾差。
     *
     * @param  mixed  $value  单元格值
     * @return string 展示文本；null 与空数据返回空串
     */
    public static function formatDisplayNumber(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }
        if (is_int($value)) {
            return (string) $value;
        }
        if (is_float($value)) {
            return self::formatNumber(self::normalizeFloat($value));
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * 纯内存解析常见图片像素尺寸，不写临时文件、不依赖 GD
     *
     * 支持 PNG / JPEG / GIF / BMP / WEBP；无法识别时返回 null，由调用方回退显式尺寸。
     *
     * @param  string  $binary  图片二进制内容
     * @return array{0:int,1:int}|null [宽, 高] 或 null
     */
    public static function imageSize(string $binary): ?array
    {
        $length = strlen($binary);
        if ($length < 12) {
            return null;
        }
        // PNG：IHDR 块固定位于偏移 16，宽高各 4 字节大端（读 8 字节须至少 24 字节输入）
        if ($length >= 24 && str_starts_with($binary, "\x89PNG\r\n\x1A\n") && substr($binary, 12, 4) === 'IHDR') {
            $size = unpack('Nwidth/Nheight', substr($binary, 16, 8));

            return $size !== false && $size['width'] > 0 && $size['height'] > 0
                ? [(int) $size['width'], (int) $size['height']] : null;
        }
        // GIF：文件头后 4 字节为小端宽高
        if ($length >= 10 && (str_starts_with($binary, 'GIF87a') || str_starts_with($binary, 'GIF89a'))) {
            $size = unpack('vwidth/vheight', substr($binary, 6, 4));

            return $size !== false && $size['width'] > 0 && $size['height'] > 0
                ? [(int) $size['width'], (int) $size['height']] : null;
        }
        // BMP：OS/2 12 字节 DIB 头宽高各 2 字节；Windows 40+ 字节 DIB 头宽高各 4 字节（高度可为负表示自上而下）
        if ($length >= 26 && str_starts_with($binary, 'BM')) {
            $dib = unpack('V', substr($binary, 14, 4));
            if ($dib !== false && $dib[1] === 12) {
                $size = unpack('vwidth/vheight', substr($binary, 18, 4));
                $width = $size !== false ? (int) $size['width'] : 0;
                $rawHeight = $size !== false ? (int) $size['height'] : 0;
                $height = $rawHeight > 0x7FFF ? 0x10000 - $rawHeight : $rawHeight;
            } else {
                $size = unpack('Vwidth/Vheight', substr($binary, 18, 8));
                $width = $size !== false ? (int) $size['width'] : 0;
                $rawHeight = $size !== false ? (int) $size['height'] : 0;
                $height = $rawHeight > 0x7FFFFFFF ? 0x100000000 - $rawHeight : $rawHeight;
            }

            return $width > 0 && $height > 0 ? [$width, $height] : null;
        }
        // WEBP：RIFF 容器，按 VP8X / VP8L / VP8 三种块分别解析
        if (substr($binary, 0, 4) === 'RIFF' && substr($binary, 8, 4) === 'WEBP') {
            $chunk = substr($binary, 12, 4);
            if ($chunk === 'VP8X' && $length >= 30) {
                $w = unpack('C3', substr($binary, 24, 3));
                $h = unpack('C3', substr($binary, 27, 3));
                if ($w !== false && $h !== false) {
                    $width = $w[1] | ($w[2] << 8) | ($w[3] << 16);
                    $height = $h[1] | ($h[2] << 8) | ($h[3] << 16);

                    return [$width + 1, $height + 1];
                }
            }
            if ($chunk === 'VP8L' && $length >= 25) {
                $bits = unpack('V', substr($binary, 21, 4));
                if ($bits !== false) {
                    $packed = (int) $bits[1];

                    return [($packed & 0x3FFF) + 1, (($packed >> 14) & 0x3FFF) + 1];
                }
            }
            if ($chunk === 'VP8 ' && $length >= 30) {
                $size = unpack('vwidth/vheight', substr($binary, 26, 4));
                if ($size !== false) {
                    $width = $size['width'] & 0x3FFF;
                    $height = $size['height'] & 0x3FFF;

                    return $width > 0 && $height > 0 ? [$width, $height] : null;
                }
            }

            return null;
        }
        // JPEG：顺序扫描段，命中 SOF0~SOF15（排除 DHT/JPG/DAC）时读取宽高
        if (substr($binary, 0, 2) === "\xFF\xD8") {
            $offset = 2;
            while ($offset + 9 < $length) {
                if ($binary[$offset] !== "\xFF") {
                    $offset++;

                    continue;
                }
                while ($offset < $length && $binary[$offset] === "\xFF") {
                    $offset++;
                }
                if ($offset >= $length) {
                    break;
                }
                $marker = ord($binary[$offset++]);
                if ($marker === 0xD8 || $marker === 0x01 || ($marker >= 0xD0 && $marker <= 0xD7)) {
                    continue;
                }
                if ($marker === 0xD9 || $marker === 0xDA) {
                    break;
                }
                $segLen = unpack('n', substr($binary, $offset, 2));
                if ($segLen === false || $segLen[1] < 2) {
                    break;
                }
                if ($marker >= 0xC0 && $marker <= 0xCF && ! in_array($marker, [0xC4, 0xC8, 0xCC], true)) {
                    if ($offset + 7 > $length) {
                        break;
                    }
                    $size = unpack('nheight/nwidth', substr($binary, $offset + 3, 4));
                    if ($size !== false && $size['width'] > 0 && $size['height'] > 0) {
                        return [(int) $size['width'], (int) $size['height']];
                    }

                    break;
                }
                $offset += $segLen[1];
            }
        }

        return null;
    }
}
