<?php

/**
 * ============================================================================
 * 公文排版样式预设（参照 GB/T 9704-2012《党政机关公文格式》）
 * ============================================================================
 *
 * 所有方法返回可直接传给 Word\Export 的样式数组，亦可作为 OfficialDocument
 * 内部默认样式使用。中文字号按国家标准换算为磅值：
 * 初号 42 / 小初 36 / 一号 26 / 小一 24 / 二号 22 / 小二 18 /
 * 三号 16 / 小三 15 / 四号 14 / 小四 12 / 五号 10.5 / 小五 9。
 *
 * @package     zxf\Utils\Office\Word
 */

declare(strict_types=1);

namespace zxf\Utils\Office\Word;

/**
 * 公文样式预设与填空片段工厂
 */
final class OfficialStyle
{
    /** @var string 标题常用字体（方正小标宋简体，缺失时由 Office 回退宋体） */
    public const FONT_TITLE = '方正小标宋简体';

    /** @var string 正文常用字体（仿宋_GB2312） */
    public const FONT_BODY = '仿宋_GB2312';

    /** @var string 一级标题字体（黑体） */
    public const FONT_HEADING_1 = '黑体';

    /** @var string 二级标题字体（楷体_GB2312） */
    public const FONT_HEADING_2 = '楷体_GB2312';

    /** @var string 页码与版记字体（宋体） */
    public const FONT_SONG = '宋体';

    /** @var string 红头标准色 */
    public const COLOR_RED = 'FF0000';

    /** @var string 正文标准色 */
    public const COLOR_BLACK = '000000';

    /** @var array<string,float> 中文字号 => 磅值 */
    public const FONT_SIZES = [
        '初号' => 42.0, '小初' => 36.0,
        '一号' => 26.0, '小一' => 24.0,
        '二号' => 22.0, '小二' => 18.0,
        '三号' => 16.0, '小三' => 15.0,
        '四号' => 14.0, '小四' => 12.0,
        '五号' => 10.5, '小五' => 9.0,
        '六号' => 7.5,
    ];

    /** @var array<string,mixed> GB/T 9704-2012 推荐版心：A4，上 37mm、下 35mm、左 28mm、右 26mm */
    public const PAGE = [
        'size' => 'A4',
        'orientation' => 'portrait',
        'margins' => [
            'top' => 2098, 'right' => 1474, 'bottom' => 1984, 'left' => 1587,
            'header' => 851, 'footer' => 992, 'gutter' => 0,
        ],
    ];

    /**
     * 按中文字号取磅值；未命中按原值返回
     */
    public static function fontSize(string|float|int $size): float
    {
        if (is_string($size) && isset(self::FONT_SIZES[$size])) {
            return self::FONT_SIZES[$size];
        }

        return (float) $size;
    }

    /**
     * 国标页面设置（可覆盖部分键）
     *
     * @param  array<string,mixed>  $override
     * @return array<string,mixed>
     */
    public static function page(array $override = []): array
    {
        $page = self::PAGE;
        $margins = $page['margins'];
        if (isset($override['margins']) && is_array($override['margins'])) {
            foreach ($override['margins'] as $key => $value) {
                if (! array_key_exists($key, $margins)) {
                    continue;
                }
                $twips = Utils::lengthToTwips($value);
                if ($twips !== null) {
                    $margins[$key] = max(0, min(31680, $twips));
                }
            }
            unset($override['margins']);
        }

        return array_merge($page, ['margins' => $margins], $override);
    }

    /**
     * 发文机关标志（红头）：二号小标宋、红色、居中、加粗
     */
    public static function redHeader(array $override = []): array
    {
        return array_merge([
            'font' => self::FONT_TITLE,
            'font_east_asia' => self::FONT_TITLE,
            'font_size' => self::fontSize('二号'),
            'bold' => true,
            'color' => self::COLOR_RED,
            'align' => 'center',
            'line_exact' => 34,
            'space_before' => 0,
            'space_after' => 120,
        ], $override);
    }

    /**
     * 发文字号：三号仿宋、居中
     */
    public static function docNumber(array $override = []): array
    {
        return array_merge([
            'font' => self::FONT_BODY,
            'font_east_asia' => self::FONT_BODY,
            'font_size' => self::fontSize('三号'),
            'align' => 'center',
            'line_exact' => 28.5,
            'space_before' => 0,
            'space_after' => 60,
        ], $override);
    }

    /**
     * 签发人（上行文）：三号仿宋，与发文字号同行右侧
     */
    public static function signer(array $override = []): array
    {
        return array_merge([
            'font' => self::FONT_BODY,
            'font_east_asia' => self::FONT_BODY,
            'font_size' => self::fontSize('三号'),
            'align' => 'right',
            'line_exact' => 28.5,
        ], $override);
    }

    /**
     * 红色分隔线样式（供 addHorizontalRule 使用）
     */
    public static function redLine(array $override = []): array
    {
        return array_merge([
            'color' => self::COLOR_RED,
            'style' => 'single',
            'size' => 18, // 2.25 磅
            'space' => 1,
            'space_before' => 120,
            'space_after' => 360,
        ], $override);
    }

    /**
     * 公文标题：二号小标宋、居中、回行词意完整
     */
    public static function title(array $override = []): array
    {
        return array_merge([
            'font' => self::FONT_TITLE,
            'font_east_asia' => self::FONT_TITLE,
            'font_size' => self::fontSize('二号'),
            'bold' => false,
            'align' => 'center',
            'line_exact' => 32,
            'space_before' => 240,
            'space_after' => 240,
            'keep_with_next' => true,
        ], $override);
    }

    /**
     * 副标题 / 文种说明：三号楷体、居中
     */
    public static function subtitle(array $override = []): array
    {
        return array_merge([
            'font' => self::FONT_HEADING_2,
            'font_east_asia' => self::FONT_HEADING_2,
            'font_size' => self::fontSize('三号'),
            'align' => 'center',
            'line_exact' => 28.5,
            'space_before' => 0,
            'space_after' => 200,
        ], $override);
    }

    /**
     * 主送机关：三号仿宋、顶格
     */
    public static function addressee(array $override = []): array
    {
        return array_merge([
            'font' => self::FONT_BODY,
            'font_east_asia' => self::FONT_BODY,
            'font_size' => self::fontSize('三号'),
            'align' => 'left',
            'line_exact' => 28.5,
            'space_after' => 0,
        ], $override);
    }

    /**
     * 正文：三号仿宋、首行缩进 2 字符、固定行距 28.5 磅、两端对齐
     */
    public static function body(array $override = []): array
    {
        return array_merge([
            'font' => self::FONT_BODY,
            'font_east_asia' => self::FONT_BODY,
            'font_size' => self::fontSize('三号'),
            'align' => 'both',
            'indent_first' => '2em',
            'line_exact' => 28.5,
            'space_before' => 0,
            'space_after' => 0,
        ], $override);
    }

    /**
     * 公文层级标题：1 黑体「一、」、2 楷体「（一）」、3 仿宋加粗「1.」、4 仿宋「（1）」
     */
    public static function heading(int $level = 1, array $override = []): array
    {
        $level = max(1, min(4, $level));
        $presets = [
            1 => ['font' => self::FONT_HEADING_1, 'font_east_asia' => self::FONT_HEADING_1, 'bold' => false],
            2 => ['font' => self::FONT_HEADING_2, 'font_east_asia' => self::FONT_HEADING_2, 'bold' => true],
            3 => ['font' => self::FONT_BODY, 'font_east_asia' => self::FONT_BODY, 'bold' => true],
            4 => ['font' => self::FONT_BODY, 'font_east_asia' => self::FONT_BODY, 'bold' => false],
        ];

        return array_merge(self::body(), $presets[$level], [
            'keep_with_next' => true,
            'space_before' => 60,
        ], $override);
    }

    /**
     * 附件说明：三号仿宋、首行缩进 2 字符
     */
    public static function attachmentNote(array $override = []): array
    {
        return array_merge(self::body(), ['space_before' => 140], $override);
    }

    /**
     * 发文机关署名 / 成文日期：三号仿宋、右对齐（末尾保留 2~4 字空位供用印）
     */
    public static function signature(array $override = []): array
    {
        return array_merge([
            'font' => self::FONT_BODY,
            'font_east_asia' => self::FONT_BODY,
            'font_size' => self::fontSize('三号'),
            'align' => 'right',
            'indent_right' => '2em',
            'line_exact' => 28.5,
            'space_before' => 120,
            'space_after' => 0,
        ], $override);
    }

    /**
     * 附注：「（联系人：…）」左空二字，小四号仿宋
     */
    public static function annotation(array $override = []): array
    {
        return array_merge([
            'font' => self::FONT_BODY,
            'font_east_asia' => self::FONT_BODY,
            'font_size' => self::fontSize('小四'),
            'align' => 'left',
            'indent_left' => '2em',
            'line_exact' => 24,
            'space_before' => 120,
        ], $override);
    }

    /**
     * 版记内容（抄送 / 印发机关 / 印发日期）：四号仿宋
     */
    public static function distribution(array $override = []): array
    {
        return array_merge([
            'font' => self::FONT_BODY,
            'font_east_asia' => self::FONT_BODY,
            'font_size' => self::fontSize('四号'),
            'align' => 'left',
            'line_exact' => 22,
            'space_before' => 40,
            'space_after' => 40,
        ], $override);
    }

    /**
     * 版记分隔线样式（黑色细单线）
     */
    public static function distributionLine(array $override = []): array
    {
        return array_merge([
            'color' => self::COLOR_BLACK,
            'style' => 'single',
            'size' => 8,
            'space' => 1,
            'space_before' => 60,
            'space_after' => 60,
        ], $override);
    }

    /**
     * 公文页脚：四号宋体、居中、形如「— 1 —」
     */
    public static function pageNumberFooter(array $override = []): array
    {
        return array_merge([
            'page_number' => true,
            'page_number_prefix' => '— ',
            'page_number_suffix' => ' —',
            'align' => 'center',
            'font' => self::FONT_SONG,
            'font_east_asia' => self::FONT_SONG,
            'font_size' => self::fontSize('四号'),
        ], $override);
    }

    /**
     * 公文表格默认选项（四号仿宋、黑色细框、表头浅灰底）
     */
    public static function table(array $override = []): array
    {
        return array_merge([
            'header' => true,
            'align' => 'center',
            'font_size' => self::fontSize('四号'),
            'font' => self::FONT_BODY,
            'header_bg' => 'F2F2F2',
            'header_bold' => true,
            'borders' => ['top' => 'single', 'left' => 'single', 'bottom' => 'single',
                'right' => 'single', 'insideH' => 'single', 'insideV' => 'single'],
            'cell_borders' => ['top' => ['val' => 'single', 'size' => 4, 'color' => '000000'],
                'left' => ['val' => 'single', 'size' => 4, 'color' => '000000'],
                'bottom' => ['val' => 'single', 'size' => 4, 'color' => '000000'],
                'right' => ['val' => 'single', 'size' => 4, 'color' => '000000']],
            'valign' => 'center',
        ], $override);
    }

    /**
     * 联合发文红头：多发文机关名称并列，小标宋红色居中
     */
    public static function redHeaderJoint(array $override = []): array
    {
        return array_merge(self::redHeader([
            'font_size' => self::fontSize('小一'),
            'line_exact' => 36,
            'space_after' => 80,
        ]), $override);
    }

    /**
     * 信函式红头：发文机关全称，红色粗分隔线，发文字号居右
     */
    public static function letterhead(array $override = []): array
    {
        return array_merge([
            'font' => self::FONT_TITLE,
            'font_east_asia' => self::FONT_TITLE,
            'font_size' => self::fontSize('一号'),
            'bold' => true,
            'color' => self::COLOR_RED,
            'align' => 'center',
            'line_exact' => 40,
            'space_before' => 0,
            'space_after' => 60,
        ], $override);
    }

    /**
     * 信函式红线（上粗下细双线效果以单粗线近似，兼容 Word/WPS）
     */
    public static function letterheadLine(array $override = []): array
    {
        return array_merge(self::redLine([
            'size' => 24,
            'space_before' => 60,
            'space_after' => 280,
        ]), $override);
    }

    /**
     * 命令（令）红头：机关名称 + 令号
     */
    public static function orderHeader(array $override = []): array
    {
        return array_merge(self::redHeader([
            'font_size' => self::fontSize('小初'),
            'line_exact' => 50,
            'space_after' => 180,
        ]), $override);
    }

    /**
     * 商业模板主标题：黑体小初、居中、可选品牌色
     */
    public static function commercialTitle(array $override = []): array
    {
        return array_merge([
            'font' => self::FONT_HEADING_1,
            'font_east_asia' => self::FONT_HEADING_1,
            'font_size' => self::fontSize('小初'),
            'bold' => true,
            'align' => 'center',
            'line_exact' => 40,
            'space_before' => 0,
            'space_after' => 160,
            'keep_with_next' => true,
        ], $override);
    }

    /**
     * 商业模板副标题 / 编号行：宋体小四、居中或右对齐
     */
    public static function commercialSubtitle(array $override = []): array
    {
        return array_merge([
            'font' => self::FONT_SONG,
            'font_east_asia' => self::FONT_SONG,
            'font_size' => self::fontSize('小四'),
            'align' => 'center',
            'space_before' => 0,
            'space_after' => 120,
        ], $override);
    }

    /**
     * 商业模板正文：宋体小四、1.5 倍行距、两端对齐
     */
    public static function commercialBody(array $override = []): array
    {
        return array_merge([
            'font' => self::FONT_SONG,
            'font_east_asia' => self::FONT_SONG,
            'font_size' => self::fontSize('小四'),
            'align' => 'both',
            'line_multiple' => 1.5,
            'space_before' => 0,
            'space_after' => 60,
        ], $override);
    }

    /**
     * 商业模板小标题：黑体四号、可选底色强调
     */
    public static function commercialHeading(array $override = []): array
    {
        return array_merge(self::commercialBody([
            'font' => self::FONT_HEADING_1,
            'font_east_asia' => self::FONT_HEADING_1,
            'font_size' => self::fontSize('四号'),
            'bold' => true,
            'align' => 'left',
            'space_before' => 180,
            'space_after' => 80,
            'keep_with_next' => true,
        ]), $override);
    }

    /**
     * 商业模板字段标签：黑体小四、不缩进
     */
    public static function commercialLabel(array $override = []): array
    {
        return array_merge(self::commercialBody([
            'font' => self::FONT_HEADING_1,
            'font_east_asia' => self::FONT_HEADING_1,
            'bold' => true,
            'align' => 'left',
            'indent_first' => 0,
        ]), $override);
    }

    /**
     * 商业模板合计 / 强调行：黑体小四、右对齐、上边框
     */
    public static function commercialTotal(array $override = []): array
    {
        return array_merge(self::commercialBody([
            'font' => self::FONT_HEADING_1,
            'font_east_asia' => self::FONT_HEADING_1,
            'bold' => true,
            'align' => 'right',
            'indent_first' => 0,
            'space_before' => 120,
        ]), $override);
    }

    /**
     * 商业模板表格：宋体五号、边框齐备、表头深底白字
     */
    public static function commercialTable(array $override = []): array
    {
        return array_merge([
            'header' => true,
            'align' => 'center',
            'font_size' => self::fontSize('五号'),
            'font' => self::FONT_SONG,
            'header_bg' => 'E8EEF7',
            'header_color' => '1F3864',
            'header_bold' => true,
            'borders' => ['top' => 'single', 'left' => 'single', 'bottom' => 'single',
                'right' => 'single', 'insideH' => 'single', 'insideV' => 'single'],
            'cell_borders' => ['top' => ['val' => 'single', 'size' => 4, 'color' => '8EA9DB'],
                'left' => ['val' => 'single', 'size' => 4, 'color' => '8EA9DB'],
                'bottom' => ['val' => 'single', 'size' => 4, 'color' => '8EA9DB'],
                'right' => ['val' => 'single', 'size' => 4, 'color' => '8EA9DB']],
            'valign' => 'center',
        ], $override);
    }

    /**
     * 商业模板盖章落款：宋体小四、右对齐
     */
    public static function commercialSignature(array $override = []): array
    {
        return array_merge(self::commercialBody([
            'align' => 'right',
            'indent_first' => 0,
            'space_before' => 160,
        ]), $override);
    }

    /**
     * 封面主标题：小初小标宋、居中、大段前后留白
     */
    public static function coverTitle(array $override = []): array
    {
        return array_merge([
            'font' => self::FONT_TITLE,
            'font_east_asia' => self::FONT_TITLE,
            'font_size' => self::fontSize('初号'),
            'bold' => true,
            'align' => 'center',
            'line_exact' => 60,
            'space_before' => 2400,
            'space_after' => 480,
        ], $override);
    }

    /**
     * 封面副标题：二号楷体、居中
     */
    public static function coverSubtitle(array $override = []): array
    {
        return array_merge([
            'font' => self::FONT_HEADING_2,
            'font_east_asia' => self::FONT_HEADING_2,
            'font_size' => self::fontSize('二号'),
            'align' => 'center',
            'line_exact' => 36,
            'space_before' => 0,
            'space_after' => 360,
        ], $override);
    }

    /**
     * 构造填空下划线 / 手写留白 run 片段
     *
     * @param  int  $chars  空格字符数（1..80）
     * @param  string  $mode  underline=下划线空格、space=手写空白、dotted=虚线空格
     * @param  array<string,mixed>  $override  附加字符样式（字号/颜色等）
     * @return array<string,mixed>
     */
    public static function blankRun(int $chars = 12, string $mode = 'underline', array $override = []): array
    {
        $count = max(1, min(80, $chars));
        $mode = in_array($mode, ['underline', 'space', 'dotted'], true) ? $mode : 'underline';
        $run = ['text' => str_repeat(' ', $count)];
        if ($mode === 'underline') {
            $run['underline'] = 'single';
        } elseif ($mode === 'dotted') {
            $run['underline'] = 'dotted';
        }

        return array_merge([
            'font' => self::FONT_BODY,
            'font_east_asia' => self::FONT_BODY,
            'font_size' => self::fontSize('三号'),
        ], $run, $override);
    }
}
