<?php

/**
 * ============================================================================
 * Word 样式与格式工具
 * ============================================================================
 *
 * 集中生成 WordprocessingML 的字符属性（w:rPr）与段落属性（w:pPr）片段，
 * 以及默认样式表 / 编号表 / 设置 / 字体表部件。所有子元素严格按
 * ECMA-376 CT_RPr / CT_PPr 的 schema 顺序输出，确保 Microsoft Office 与
 * WPS 均能严格解析（元素顺序错误会导致 Word 报「文件已损坏」）。
 *
 * @package     zxf\Utils\Office\Word
 */

declare(strict_types=1);

namespace zxf\Utils\Office\Word;

/**
 * Word 样式构建器
 */
final class Style
{
    /** @var string 常用中文字体（正文） */
    public const FONT_SONG = '宋体';

    /** @var string 黑体 */
    public const FONT_HEI = '黑体';

    /** @var string 微软雅黑 */
    public const FONT_YAHEI = '微软雅黑';

    /** @var string 等线（Office 2016+ 默认中文） */
    public const FONT_DENGXIAN = '等线';

    /** @var string 西文默认 */
    public const FONT_LATIN = 'Calibri';

    /** @var array<string,string> 命名颜色（OOXML 十六进制） */
    public const COLORS = [
        'black' => '000000',
        'white' => 'FFFFFF',
        'red' => 'FF0000',
        'green' => '00B050',
        'blue' => '0070C0',
        'yellow' => 'FFFF00',
        'orange' => 'FFC000',
        'gray' => '808080',
        'light_gray' => 'D9D9D9',
        'dark_blue' => '1F4E79',
        'teal' => '2E9BC0',
    ];

    /** @var array<int,array<string,mixed>> 内置标题预设（level => props），字号为磅 */
    public const HEADINGS = [
        1 => ['font_size' => 22, 'bold' => true, 'color' => '1F4E79', 'spacing_before' => 240, 'spacing_after' => 120, 'line_multiple' => 1.15],
        2 => ['font_size' => 16, 'bold' => true, 'color' => '2E74B5', 'spacing_before' => 200, 'spacing_after' => 100, 'line_multiple' => 1.15],
        3 => ['font_size' => 14, 'bold' => true, 'color' => '1F4E79', 'spacing_before' => 160, 'spacing_after' => 80, 'line_multiple' => 1.15],
        4 => ['font_size' => 12, 'bold' => true, 'color' => '404040', 'spacing_before' => 120, 'spacing_after' => 60],
        5 => ['font_size' => 11, 'bold' => true, 'italic' => true, 'color' => '404040'],
        6 => ['font_size' => 10, 'bold' => true, 'color' => '595959'],
    ];

    /**
     * 依据 run 样式数组生成 w:rPr 片段（不含外层标签时无内容返回空串）
     *
     * 支持键：
     * - font / font_east_asia / font_ascii / font_hAnsi：字体名
     * - size / font_size：字号（磅，内部转半磅）
     * - color：颜色（命名/十六进制/#，或 'auto'）
     * - highlight：高亮色
     * - bold / italic / underline / strike / double_strike：布尔
     * - underline 支持 'single'/'double'/'dotted'/'wavy' 等值
     * - vertAlign：'superscript' / 'subscript'
     * - caps / smallCaps / shadow / emboss：布尔
     * - spacing：字距（缇）
     * - scale：字符缩放（百分比）
     * - rtl：右到左
     *
     * @param  array<string,mixed>  $style
     * @return string 字符串结果
     */
    public static function runProperties(array $style): string
    {
        $inner = '';

        // rFonts（顺序：rFonts 最先）
        $fonts = [];
        $ascii = $style['font_ascii'] ?? $style['font'] ?? null;
        $hAnsi = $style['font_hAnsi'] ?? $style['font'] ?? null;
        $eastAsia = $style['font_east_asia'] ?? $style['font'] ?? null;
        $cs = $style['font_cs'] ?? null;
        if ($ascii !== null) {
            $fonts[] = 'w:ascii="'.Utils::escapeXml((string) $ascii).'"';
            $fonts[] = 'w:hAnsi="'.Utils::escapeXml((string) ($hAnsi ?? $ascii)).'"';
        } elseif ($hAnsi !== null) {
            $fonts[] = 'w:hAnsi="'.Utils::escapeXml((string) $hAnsi).'"';
        }
        if ($eastAsia !== null) {
            $fonts[] = 'w:eastAsia="'.Utils::escapeXml((string) $eastAsia).'"';
        }
        if ($cs !== null) {
            $fonts[] = 'w:cs="'.Utils::escapeXml((string) $cs).'"';
        }
        if ($fonts !== []) {
            $inner .= '<w:rFonts '.implode(' ', $fonts).'/>';
        }

        if (! empty($style['bold'])) {
            $inner .= '<w:b/><w:bCs/>';
        } elseif (($style['bold'] ?? null) === false && isset($style['bold'])) {
            $inner .= '<w:b w:val="0"/><w:bCs w:val="0"/>';
        }
        if (! empty($style['italic'])) {
            $inner .= '<w:i/><w:iCs/>';
        } elseif (($style['italic'] ?? null) === false && isset($style['italic'])) {
            $inner .= '<w:i w:val="0"/><w:iCs w:val="0"/>';
        }
        if (! empty($style['caps'])) {
            $inner .= '<w:caps/>';
        }
        if (! empty($style['small_caps'])) {
            $inner .= '<w:smallCaps/>';
        }
        if (! empty($style['strike'])) {
            $inner .= '<w:strike/>';
        }
        if (! empty($style['double_strike'])) {
            $inner .= '<w:dstrike/>';
        }
        // CT_RPr 顺序：outline → shadow → emboss → imprint → noProof → snapToGrid → vanish → webHidden
        if (! empty($style['outline_text']) || ! empty($style['outline'])) {
            $inner .= '<w:outline/>';
        }
        if (! empty($style['shadow'])) {
            $inner .= '<w:shadow/>';
        }
        if (! empty($style['emboss'])) {
            $inner .= '<w:emboss/>';
        }
        if (! empty($style['imprint'])) {
            $inner .= '<w:imprint/>';
        }
        if (! empty($style['no_proof']) || ! empty($style['noProof'])) {
            $inner .= '<w:noProof/>';
        }
        if (! empty($style['snap_to_grid'])) {
            $inner .= '<w:snapToGrid/>';
        }
        if (! empty($style['vanish'])) {
            $inner .= '<w:vanish/>';
        }
        if (! empty($style['web_hidden'])) {
            $inner .= '<w:webHidden/>';
        }

        $color = self::resolveColor($style['color'] ?? null);
        if ($color !== null) {
            $inner .= '<w:color w:val="'.$color.'"/>';
        }

        if (isset($style['spacing']) && $style['spacing'] !== '') {
            $twips = Utils::lengthToTwips($style['spacing']);
            if ($twips !== null) {
                $inner .= '<w:spacing w:val="'.max(-31680, min(31680, $twips)).'"/>';
            }
        }
        if (isset($style['w']) && is_numeric($style['w'])) {
            $inner .= '<w:w w:val="'.max(0, min(600, (int) $style['w'])).'"/>';
        }
        if (isset($style['kern']) && is_numeric($style['kern'])) {
            $inner .= '<w:kern w:val="'.max(0, min(100, (int) $style['kern'])).'"/>';
        }
        if (isset($style['position']) && $style['position'] !== '') {
            $twips = Utils::lengthToTwips($style['position']);
            if ($twips !== null) {
                $inner .= '<w:position w:val="'.$twips.'"/>';
            }
        }

        $sizePoints = $style['size'] ?? $style['font_size'] ?? null;
        if ($sizePoints !== null && $sizePoints !== '') {
            $half = Utils::pointsToHalfPoint((float) $sizePoints);
            $inner .= '<w:sz w:val="'.$half.'"/><w:szCs w:val="'.$half.'"/>';
        }

        // highlight 使用 OOXML 枚举名（yellow/green/...），不接受十六进制
        $highlight = strtolower(trim((string) ($style['highlight'] ?? '')));
        $highlightAllowed = ['yellow', 'green', 'cyan', 'magenta', 'blue', 'red',
            'darkyellow', 'darkgreen', 'darkcyan', 'darkmagenta', 'darkblue', 'darkred',
            'darkgray', 'lightgray', 'black', 'none'];
        if ($highlight !== '' && in_array($highlight, $highlightAllowed, true)) {
            $inner .= '<w:highlight w:val="'.$highlight.'"/>';
        }

        $underline = $style['underline'] ?? null;
        $underlineAllowed = ['single', 'words', 'double', 'thick', 'dotted', 'dottedheavy', 'dash',
            'dashheavy', 'dashlong', 'dashlongheavy', 'dotdash', 'dotdashheavy', 'dotdotdash',
            'dotdotdashheavy', 'wavy', 'wavyheavy', 'wavydouble', 'singleaccounting', 'doubleaccounting'];
        if ($underline === true) {
            $inner .= '<w:u w:val="single"/>';
        } elseif (is_string($underline)) {
            $underlineKey = strtolower(trim($underline));
            if (in_array($underlineKey, $underlineAllowed, true)) {
                $inner .= '<w:u w:val="'.$underlineKey.'"/>';
            }
        }

        // CT_RPr 顺序：u → effect → bdr → shd → fitText → vertAlign → rtl → cs → em → lang → eastAsianLayout
        $effect = strtolower(trim((string) ($style['effect'] ?? '')));
        if (in_array($effect, ['none', 'shadow', 'outline', 'emboss', 'imprint'], true)) {
            $inner .= '<w:effect w:val="'.$effect.'"/>';
        }
        if (! empty($style['character_borders']) && is_array($style['character_borders'])) {
            $inner .= '<w:bdr>'.self::buildBorders($style['character_borders']).'</w:bdr>';
        }
        if (! empty($style['character_shading'])) {
            $shd = $style['character_shading'];
            $fill = self::resolveColor(is_array($shd) ? ($shd['fill'] ?? null) : $shd);
            if ($fill !== null) {
                $val = is_array($shd) ? strtolower(trim((string) ($shd['val'] ?? 'clear'))) : 'clear';
                if (! in_array($val, ['clear', 'pct5', 'pct10', 'pct12', 'pct15', 'pct20', 'pct25', 'pct30', 'pct35',
                    'pct37', 'pct40', 'pct45', 'pct50', 'pct55', 'pct60', 'pct62', 'pct65', 'pct70',
                    'pct75', 'pct80', 'pct85', 'pct87', 'pct90', 'pct95', 'solid'], true)) {
                    $val = 'clear';
                }
                $inner .= '<w:shd w:val="'.$val.'" w:color="auto" w:fill="'.$fill.'"/>';
            }
        }
        if (isset($style['fit_text']) && is_numeric($style['fit_text'])) {
            $inner .= '<w:fitText w:val="'.max(1, min(31680, (int) $style['fit_text'])).'"/>';
        }

        $vertAlign = $style['vert_align'] ?? $style['vertAlign'] ?? null;
        if (in_array($vertAlign, ['superscript', 'subscript', 'baseline'], true)) {
            $inner .= '<w:vertAlign w:val="'.$vertAlign.'"/>';
        }

        if (! empty($style['rtl'])) {
            $inner .= '<w:rtl/>';
        }
        if (! empty($style['cs'])) {
            $inner .= '<w:cs/>';
        }
        $emphasis = strtolower(trim((string) ($style['emphasis'] ?? '')));
        if (in_array($emphasis, ['dot', 'circle', 'comma', 'caret', 'underdot'], true)) {
            $inner .= '<w:em w:val="'.$emphasis.'"/>';
        }
        if (! empty($style['lang']) && is_array($style['lang'])) {
            $langAttrs = [];
            foreach (['val' => 'val', 'east_asia' => 'eastAsia', 'bidi' => 'bidi'] as $key => $attr) {
                if (isset($style['lang'][$key]) && $style['lang'][$key] !== '') {
                    $langAttrs[] = 'w:'.$attr.'="'.Utils::escapeXml((string) $style['lang'][$key]).'"';
                }
            }
            if ($langAttrs !== []) {
                $inner .= '<w:lang '.implode(' ', $langAttrs).'/>';
            }
        } elseif (! empty($style['lang']) && is_string($style['lang'])) {
            $inner .= '<w:lang w:val="'.Utils::escapeXml($style['lang']).'"/>';
        }
        if (! empty($style['east_asian_layout']) && is_array($style['east_asian_layout'])) {
            $layout = $style['east_asian_layout'];
            $attrs = [];
            foreach (['combine' => 'combine', 'fit_text' => 'fitText', 'vert' => 'vert', 'vert_combine' => 'vertCombine'] as $key => $attr) {
                if (isset($layout[$key]) && $layout[$key] !== '') {
                    $attrs[] = 'w:'.$attr.'="'.Utils::escapeXml((string) $layout[$key]).'"';
                }
            }
            if ($attrs !== []) {
                $inner .= '<w:eastAsianLayout '.implode(' ', $attrs).'/>';
            }
        }

        if ($inner === '') {
            return '';
        }

        return '<w:rPr>'.$inner.'</w:rPr>';
    }

    /**
     * 依据段落样式数组生成 w:pPr 片段
     *
     * 支持键：
     * - style / pStyle：段落样式 ID
     * - align / jc：left/center/right/both/distribute/justify
     * - outline_level：0-8 大纲级别
     * - line_spacing：倍数（如 1.5）；当给定 line_spacing 且未指定 line_exact 时按 auto
     * - line_multiple / line：同上
     * - line_exact：固定行距（磅）
     * - line_at_least：最小行距（磅）
     * - space_before / spacing_before、space_after / spacing_after：段前段后（磅或缇）
     * - indent_first：首行缩进；indent_left：左缩进；indent_right：右缩进；indent_hanging：悬挂缩进
     * - keep_with_next / keepNext、keep_lines / keepLines、page_break_before
     * - widow_control：布尔
     * - borders：段落边框数组（top/bottom/left/right）
     * - shading：段落底纹 ['fill'=>'RRGGBB']
     * - tabs：制表位数组
     * - contextual_spacing、mirror_indent、suppress_line_numbers
     * - kinsoku / word_wrap / overflow_punct / top_line_punct / auto_space_de /
     *   auto_space_dn / bidi / adjust_right_ind / snap_to_grid / text_direction：中文与竖排布局控制
     *
     * @param  array<string,mixed>  $style
     * @return string 字符串结果
     */
    public static function paragraphProperties(array $style): string
    {
        $inner = '';

        $pStyleRaw = $style['pStyle'] ?? $style['style'] ?? null;
        $pStyle = is_scalar($pStyleRaw) ? trim((string) $pStyleRaw) : '';
        if (preg_match('/^[A-Za-z0-9_\-]{1,64}$/', $pStyle) === 1) {
            $inner .= '<w:pStyle w:val="'.$pStyle.'"/>';
        }
        if (! empty($style['keep_with_next']) || ! empty($style['keepNext'])) {
            $inner .= '<w:keepNext/>';
        }
        if (! empty($style['keep_lines']) || ! empty($style['keepLines'])) {
            $inner .= '<w:keepLines/>';
        }
        if (! empty($style['page_break_before'])) {
            $inner .= '<w:pageBreakBefore/>';
        }
        if (isset($style['widow_control'])) {
            $inner .= '<w:widowControl w:val="'.(! empty($style['widow_control']) ? '1' : '0').'"/>';
        }
        if (! empty($style['numbering']) && is_array($style['numbering'])) {
            $numbering = $style['numbering'];
            $level = max(0, min(8, (int) ($numbering['level'] ?? 0)));
            $numId = max(0, min(999, (int) ($numbering['num_id'] ?? $numbering['numId'] ?? 1)));
            $inner .= '<w:numPr><w:ilvl w:val="'.$level.'"/><w:numId w:val="'.$numId.'"/></w:numPr>';
        }
        // suppressLineNumbers 位于 numPr 之后、pBdr 之前（CT_PPr 顺序）
        if (! empty($style['suppress_line_numbers'])) {
            $inner .= '<w:suppressLineNumbers/>';
        }

        if (! empty($style['borders']) && is_array($style['borders'])) {
            $inner .= '<w:pBdr>'.self::buildBorders($style['borders']).'</w:pBdr>';
        }
        if (! empty($style['shading']) && is_array($style['shading'])) {
            $fill = self::resolveColor($style['shading']['fill'] ?? $style['shading'] ?? null);
            if ($fill !== null) {
                $inner .= '<w:shd w:val="clear" w:color="auto" w:fill="'.$fill.'"/>';
            }
        }

        if (! empty($style['tabs']) && is_array($style['tabs'])) {
            $tabAlignments = ['left', 'center', 'right', 'decimal', 'bar', 'clear'];
            $tabLeaders = ['none', 'dot', 'hyphen', 'underscore', 'heavy', 'middleDot'];
            $tabCount = 0;
            foreach ($style['tabs'] as $tab) {
                if (! is_array($tab) || $tabCount++ >= 64) {
                    continue;
                }
                $pos = max(0, Utils::lengthToTwips($tab['position'] ?? 0) ?? 0);
                $val = strtolower(trim((string) ($tab['alignment'] ?? $tab['val'] ?? 'left')));
                $leader = strtolower(trim((string) ($tab['leader'] ?? 'none')));
                $inner .= '<w:tab w:val="'.(in_array($val, $tabAlignments, true) ? $val : 'left')
                    .'" w:leader="'.(in_array($leader, $tabLeaders, true) ? $leader : 'none')
                    .'" w:pos="'.$pos.'"/>';
            }
        }
        // 中文排版与整体布局控制：严格按 CT_PPr 序列位于 tabs 之后、spacing 之前
        if (! empty($style['suppress_auto_hyphens'])) {
            $inner .= '<w:suppressAutoHyphens/>';
        }
        if (! empty($style['kinsoku'])) {
            $inner .= '<w:kinsoku w:val="'.(! empty($style['kinsoku']) && $style['kinsoku'] !== false ? '1' : '0').'"/>';
        }
        if (isset($style['word_wrap'])) {
            $inner .= '<w:wordWrap w:val="'.(! empty($style['word_wrap']) ? '1' : '0').'"/>';
        }
        if (isset($style['overflow_punct'])) {
            $inner .= '<w:overflowPunct w:val="'.(! empty($style['overflow_punct']) ? '1' : '0').'"/>';
        }
        if (isset($style['top_line_punct'])) {
            $inner .= '<w:topLinePunct w:val="'.(! empty($style['top_line_punct']) ? '1' : '0').'"/>';
        }
        if (isset($style['auto_space_de'])) {
            $inner .= '<w:autoSpaceDE w:val="'.(! empty($style['auto_space_de']) ? '1' : '0').'"/>';
        }
        if (isset($style['auto_space_dn'])) {
            $inner .= '<w:autoSpaceDN w:val="'.(! empty($style['auto_space_dn']) ? '1' : '0').'"/>';
        }
        if (! empty($style['bidi'])) {
            $inner .= '<w:bidi/>';
        }
        if (isset($style['adjust_right_ind'])) {
            $inner .= '<w:adjustRightInd w:val="'.(! empty($style['adjust_right_ind']) ? '1' : '0').'"/>';
        }
        if (isset($style['snap_to_grid'])) {
            $inner .= '<w:snapToGrid w:val="'.(! empty($style['snap_to_grid']) ? '1' : '0').'"/>';
        }

        // spacing 合并 before/after/line
        $spacingAttrs = [];
        $before = $style['space_before'] ?? $style['spacing_before'] ?? null;
        $after = $style['space_after'] ?? $style['spacing_after'] ?? null;
        if ($before !== null && $before !== '') {
            $twips = Utils::lengthToTwips($before);
            if ($twips !== null) {
                $spacingAttrs[] = 'w:before="'.$twips.'"';
            }
        }
        if ($after !== null && $after !== '') {
            $twips = Utils::lengthToTwips($after);
            if ($twips !== null) {
                $spacingAttrs[] = 'w:after="'.$twips.'"';
            }
        }
        if (isset($style['before_lines'])) {
            $spacingAttrs[] = 'w:beforeLines="'.max(0, min(31680, (int) round(((float) $style['before_lines']) * 100))).'"';
        }
        if (isset($style['after_lines'])) {
            $spacingAttrs[] = 'w:afterLines="'.max(0, min(31680, (int) round(((float) $style['after_lines']) * 100))).'"';
        }
        if (isset($style['line_at_least'])) {
            $spacingAttrs[] = 'w:line="'.Utils::pointsToTwips((float) $style['line_at_least']).'"';
            $spacingAttrs[] = 'w:lineRule="atLeast"';
        } elseif (isset($style['line_exact'])) {
            $spacingAttrs[] = 'w:line="'.Utils::pointsToTwips((float) $style['line_exact']).'"';
            $spacingAttrs[] = 'w:lineRule="exact"';
        } elseif (isset($style['line_spacing']) || isset($style['line_multiple'])) {
            $multiple = (float) ($style['line_multiple'] ?? $style['line_spacing']);
            if (! is_finite($multiple) || $multiple <= 0) {
                $multiple = 1.0;
            }
            $spacingAttrs[] = 'w:line="'.max(1, min(31680, (int) round($multiple * Utils::LINE_AUTO_BASE))).'"';
            $spacingAttrs[] = 'w:lineRule="auto"';
        }
        if ($spacingAttrs !== []) {
            $inner .= '<w:spacing '.implode(' ', $spacingAttrs).'/>';
        }

        // 缩进：普通值按缇解析；「2em」/「2字符」自动转为字符缩进属性（中文排版常用）
        $indAttrs = [];
        $charPattern = '/^(\d+(?:\.\d+)?)\s*(em|字符|chars?)$/iu';
        $twipsIndents = ['left' => 'indent_left', 'start' => 'indent_start', 'right' => 'indent_right'];
        foreach ($twipsIndents as $attr => $key) {
            if (isset($style[$key]) && $style[$key] !== '' && $style[$key] !== 0) {
                $twips = Utils::lengthToTwips($style[$key]);
                if ($twips !== null) {
                    $indAttrs[] = 'w:'.$attr.'="'.$twips.'"';
                }
            }
        }
        foreach ([['firstLine', 'firstLineChars', 'indent_first'], ['hanging', 'hangingChars', 'indent_hanging']] as [$twipsAttr, $charsAttr, $key]) {
            if (! isset($style[$key]) || $style[$key] === '' || $style[$key] === 0) {
                continue;
            }
            $raw = $style[$key];
            if (is_string($raw) && preg_match($charPattern, trim($raw), $matches) === 1) {
                $indAttrs[] = 'w:'.$charsAttr.'="'.max(0, min(31680, (int) round(((float) $matches[1]) * 100))).'"';
            } else {
                $twips = Utils::lengthToTwips($raw);
                if ($twips !== null) {
                    $indAttrs[] = 'w:'.$twipsAttr.'="'.$twips.'"';
                }
            }
        }
        foreach (['leftChars' => 'indent_left_chars', 'firstLineChars' => 'indent_first_chars', 'hangingChars' => 'indent_hanging_chars'] as $attr => $key) {
            if (isset($style[$key]) && $style[$key] !== '' && $style[$key] !== 0) {
                $indAttrs[] = 'w:'.$attr.'="'.max(0, min(31680, (int) round(((float) $style[$key]) * 100))).'"';
            }
        }
        if ($indAttrs !== []) {
            // 去重：同一属性只保留最后一次赋值（显式 *_chars 键优先于 em 换算值）
            $uniqueAttrs = [];
            foreach ($indAttrs as $attrString) {
                $attrName = explode('=', $attrString)[0];
                $uniqueAttrs[$attrName] = $attrString;
            }
            $inner .= '<w:ind '.implode(' ', $uniqueAttrs).'/>';
        }
        if (! empty($style['contextual_spacing'])) {
            $inner .= '<w:contextualSpacing/>';
        }
        // mirrorIndents 位于 ind/contextualSpacing 之后、jc 之前（CT_PPr 顺序）
        if (! empty($style['mirror_indent'])) {
            $inner .= '<w:mirrorIndents/>';
        }

        $jc = self::resolveAlignment($style['align'] ?? $style['jc'] ?? null);
        if ($jc !== null) {
            $inner .= '<w:jc w:val="'.$jc.'"/>';
        }
        if (isset($style['text_direction']) && in_array($style['text_direction'], ['lrTb', 'tbRl', 'btLr', 'lrTbV', 'tbRlV', 'tbLrV'], true)) {
            $inner .= '<w:textDirection w:val="'.$style['text_direction'].'"/>';
        }
        if (isset($style['text_alignment']) && in_array($style['text_alignment'], ['top', 'center', 'bottom', 'baseline'], true)) {
            $inner .= '<w:textAlignment w:val="'.$style['text_alignment'].'"/>';
        }
        if (isset($style['outline_level']) && $style['outline_level'] >= 0 && $style['outline_level'] <= 8) {
            $inner .= '<w:outlineLvl w:val="'.(int) $style['outline_level'].'"/>';
        }

        if ($inner === '') {
            return '';
        }

        return '<w:pPr>'.$inner.'</w:pPr>';
    }

    /**
     * 生成边框子元素序列（供 pBdr / tcBorders / tblBorders 复用）
     *
     * @param  array<string,mixed>  $borders  键：top/bottom/left/right/insideH/insideV，值为样式数组或简写
     * @return string 字符串结果
     */
    public static function buildBorders(array $borders): string
    {
        $order = ['top', 'left', 'bottom', 'right', 'insideH', 'insideV'];
        $xml = '';
        foreach ($order as $side) {
            if (! array_key_exists($side, $borders)) {
                continue;
            }
            $spec = $borders[$side];
            if ($spec === false || $spec === 'none') {
                $xml .= '<w:'.$side.' w:val="none" w:sz="0" w:space="0" w:color="auto"/>';

                continue;
            }
            if (is_string($spec)) {
                $spec = ['val' => $spec];
            }
            if (! is_array($spec)) {
                continue;
            }
            $val = strtolower(trim((string) ($spec['val'] ?? 'single')));
            $allowed = ['none', 'nil', 'single', 'thick', 'double', 'dotted', 'dashed', 'dotDash',
                'dotDotDash', 'triple', 'thinThickSmallGap', 'thickThinSmallGap',
                'thinThickMediumGap', 'thickThinMediumGap', 'thinThickLargeGap', 'thickThinLargeGap',
                'singleWavy', 'doubleWavy', 'dashSmallGap', 'dashDotStroked', 'threeDEmboss', 'threeDEngrave', 'outset', 'inset'];
            if (! in_array($val, $allowed, true)) {
                $val = 'single';
            }
            $sz = max(0, min(96, (int) ($spec['size'] ?? $spec['sz'] ?? 4)));
            $space = max(0, min(31, (int) ($spec['space'] ?? 0)));
            $color = self::resolveColor($spec['color'] ?? '000000') ?? '000000';
            $xml .= '<w:'.$side.' w:val="'.$val.'" w:sz="'.$sz.'" w:space="'.$space.'" w:color="'.$color.'"/>';
        }

        return $xml;
    }

    /**
     * 解析颜色（命名 / 十六进制 / #），非法返回 null
     *
     * @param  mixed  $color  颜色值（6 位十六进制 RGB，不带 #）
     * @return ?string ?string 类型结果
     */
    public static function resolveColor(mixed $color): ?string
    {
        if ($color === null || $color === '') {
            return null;
        }
        if (is_string($color) && isset(self::COLORS[$color])) {
            return self::COLORS[$color];
        }

        return Utils::normalizeColor((string) $color);
    }

    /**
     * 归一化对齐取值
     *
     * @param  mixed  $align  对齐方式
     * @return ?string ?string 类型结果
     */
    public static function resolveAlignment(mixed $align): ?string
    {
        if ($align === null || $align === '') {
            return null;
        }
        $align = strtolower((string) $align);
        $map = [
            'left' => 'left', 'l' => 'left',
            'center' => 'center', 'centre' => 'center', 'c' => 'center', 'middle' => 'center',
            'right' => 'right', 'r' => 'right',
            'justify' => 'both', 'both' => 'both', 'j' => 'both',
            'distributed' => 'distribute', 'distribute' => 'distribute',
        ];

        return $map[$align] ?? null;
    }

    /**
     * 构建默认 word/styles.xml（含正文、标题 1-6、超链接、表格样式基类）
     *
     * @param  array<string,mixed>  $options  可含 base_font、base_font_east_asia、base_size（磅）
     * @return string 字符串结果
     */
    public static function defaultStylesXml(array $options = []): string
    {
        $baseFont = Utils::escapeXml((string) ($options['base_font'] ?? self::FONT_LATIN));
        $baseEast = Utils::escapeXml((string) ($options['base_font_east_asia'] ?? self::FONT_SONG));
        $baseHalf = Utils::pointsToHalfPoint((float) ($options['base_size'] ?? 10.5));

        $styles = '';
        // Normal
        $styles .= '<w:style w:type="paragraph" w:default="1" w:styleId="Normal">'
            .'<w:name w:val="Normal"/><w:qFormat/>'
            .'<w:rPr><w:rFonts w:ascii="'.$baseFont.'" w:hAnsi="'.$baseFont.'" w:eastAsia="'.$baseEast.'"/>'
            .'<w:sz w:val="'.$baseHalf.'"/><w:szCs w:val="'.$baseHalf.'"/></w:rPr></w:style>';

        // Heading 1-6
        foreach (self::HEADINGS as $level => $preset) {
            $rpr = self::runProperties($preset);
            $ppr = self::paragraphProperties([
                'keep_with_next' => true,
                'space_before' => $preset['spacing_before'] ?? null,
                'space_after' => $preset['spacing_after'] ?? null,
                'line_multiple' => $preset['line_multiple'] ?? null,
                'outline_level' => $level - 1,
            ]);
            $styles .= '<w:style w:type="paragraph" w:styleId="Heading'.$level.'">'
                .'<w:name w:val="heading '.$level.'"/><w:basedOn w:val="Normal"/><w:next w:val="Normal"/><w:qFormat/>'
                .($ppr !== '' ? $ppr : '')
                .($rpr !== '' ? $rpr : '')
                .'</w:style>';
        }

        // Hyperlink 字符样式
        $styles .= '<w:style w:type="character" w:styleId="Hyperlink">'
            .'<w:name w:val="Hyperlink"/><w:rPr><w:color w:val="0563C1"/><w:u w:val="single"/></w:rPr></w:style>';

        // 列表段落
        $styles .= '<w:style w:type="paragraph" w:styleId="ListParagraph">'
            .'<w:name w:val="List Paragraph"/><w:basedOn w:val="Normal"/>'
            .'<w:pPr><w:ind w:left="720"/></w:pPr></w:style>';

        // TableNormal（表格默认样式基类）
        $styles .= '<w:style w:type="table" w:default="1" w:styleId="TableNormal">'
            .'<w:name w:val="Normal Table"/><w:tblPr><w:tblInd w:w="0" w:type="dxa"/>'
            .'<w:tblCellMar><w:top w:w="0" w:type="dxa"/><w:left w:w="108" w:type="dxa"/>'
            .'<w:bottom w:w="0" w:type="dxa"/><w:right w:w="108" w:type="dxa"/></w:tblCellMar></w:tblPr></w:style>';

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<w:styles xmlns:mc="http://schemas.openxmlformats.org/markup-compatibility/2006" '
            .'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" '
            .'xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main" '
            .'xmlns:w14="http://schemas.microsoft.com/office/word/2010/wordml" '
            .'mc:Ignorable="w14">'.$styles.'</w:styles>';
    }

    /**
     * 构建 word/settings.xml
     *
     * 兼容策略：compat 仅声明 compatibilityMode=15 等基础项；docGrid 采用
     * Office 标准 linePitch=360（不使用 WPS 中文网格 type="lines"），
     * 保证两厂商按同一网格计算 lineRule="auto" 行距。
     *
     * @param  array{update_fields?:bool,zoom?:int,even_odd_headers?:bool}  $options  update_fields=true 写 w:updateFields（TOC 打开自动更新）；
     *         even_odd_headers=true 写 w:evenAndOddHeaders（奇偶页页眉页脚不同）
     * @return string 字符串结果
     */
    public static function defaultSettingsXml(array $options = []): string
    {
        $zoomPercent = max(10, min(400, (int) ($options['zoom'] ?? 100)));
        $updateFields = ! empty($options['update_fields']) ? '<w:updateFields w:val="true"/>' : '';
        // CT_Settings 序列：defaultTabStop → evenAndOddHeaders → characterSpacingControl → updateFields → compat
        $evenOddHeaders = ! empty($options['even_odd_headers']) ? '<w:evenAndOddHeaders/>' : '';
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<w:settings xmlns:mc="http://schemas.openxmlformats.org/markup-compatibility/2006" '
            .'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" '
            .'xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main" '
            .'xmlns:w14="http://schemas.microsoft.com/office/word/2010/wordml" '
            .'mc:Ignorable="w14">'
            .'<w:zoom w:percent="'.$zoomPercent.'"/>'
            .'<w:defaultTabStop w:val="420"/>'
            .$evenOddHeaders
            .'<w:characterSpacingControl w:val="compressPunctuation"/>'
            .$updateFields
            .'<w:compat>'
            .'<w:compatSetting w:name="compatibilityMode" w:uri="http://schemas.microsoft.com/office/word" w:val="15"/>'
            .'<w:compatSetting w:name="overrideTableStyleFontSizeAndJustification" w:uri="http://schemas.microsoft.com/office/word" w:val="1"/>'
            .'<w:compatSetting w:name="enableOpenTypeFeatures" w:uri="http://schemas.microsoft.com/office/word" w:val="1"/>'
            .'<w:compatSetting w:name="doNotFlipMirrorIndents" w:uri="http://schemas.microsoft.com/office/word" w:val="1"/>'
            .'<w:compatSetting w:name="differentiateMultirowTableHeaders" w:uri="http://schemas.microsoft.com/office/word" w:val="1"/>'
            .'</w:compat>'
            .'</w:settings>';
    }

    /**
     * 构建 word/fontTable.xml，声明文档所用字体
     *
     * @param  array<int,string>  $fontNames
     * @return string 字符串结果
     */
    public static function fontTableXml(array $fontNames): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<w:fonts xmlns:mc="http://schemas.openxmlformats.org/markup-compatibility/2006" '
            .'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" '
            .'xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main" '
            .'xmlns:w14="http://schemas.microsoft.com/office/word/2010/wordml" mc:Ignorable="w14">';
        $panoseDefault = '02000000000000000000';
        foreach (array_values(array_unique($fontNames)) as $fontName) {
            $escaped = Utils::escapeXml($fontName);
            $isEastAsian = preg_match('/[\x{4e00}-\x{9fff}\x{3000}-\x{30ff}]/u', $fontName) === 1;
            // w:charset 为 ST_UcharHexNumber（1-2 位十六进制）：00=ANSI，86=GB2312 代码页
            $charset = $isEastAsian ? '86' : '00';
            $xml .= '<w:font w:name="'.$escaped.'">'
                .'<w:panose1 w:val="'.($isEastAsian ? '02010600030101010101' : $panoseDefault).'"/>'
                .'<w:charset w:val="'.$charset.'"/>'
                .'<w:family w:val="'.($isEastAsian ? 'auto' : 'roman').'"/>'
                .'<w:pitch w:val="'.($isEastAsian ? 'default' : 'variable').'"/>'
                .'<w:sig w:usb0="00000003" w:usb1="00000000" w:usb2="00000000" w:usb3="00000000" '
                .'w:csb0="00000001" w:csb1="00000000"/></w:font>';
        }
        $xml .= '</w:fonts>';

        return $xml;
    }

    /**
     * 构建 word/numbering.xml：定义项目符号与十进制编号多级列表
     *
     * 输出两个 abstractNum（项目符号 ● / 十进制 1.），并映射 numId 1（有序）与 numId 2（无序），
     * 各 9 个级别，供列表段落引用。
     *
     * @return string 字符串结果
     */
    public static function numberingXml(): string
    {
        $bulletLevels = '';
        for ($level = 0; $level < 9; $level++) {
            $indent = 720 + $level * 360;
            // 使用 Unicode 通用符号（●○■），避免 Symbol 字体在 WPS 下渲染差异
            $glyph = ['●', '○', '■', '●', '○', '■', '●', '○', '■'][$level];
            $bulletLevels .= '<w:lvl w:ilvl="'.$level.'">'
                .'<w:start w:val="1"/><w:numFmt w:val="bullet"/><w:lvlText w:val="'.$glyph.'"/>'
                .'<w:lvlJc w:val="left"/><w:pPr><w:ind w:left="'.$indent.'" w:hanging="360"/></w:pPr>'
                .'</w:lvl>';
        }

        $decimalLevels = '';
        for ($level = 0; $level < 9; $level++) {
            $indent = 720 + $level * 360;
            $fmt = ['%1.', '%1.%2.', '(%3)', '%1)', 'a)', 'i)', '(a)', '(i)', '1.'][min($level, 8)];
            $numFmt = $level % 2 === 0 ? 'decimal' : 'lowerLetter';
            $decimalLevels .= '<w:lvl w:ilvl="'.$level.'">'
                .'<w:start w:val="1"/><w:numFmt w:val="'.$numFmt.'"/><w:lvlText w:val="'.$fmt.'"/>'
                .'<w:lvlJc w:val="left"/><w:pPr><w:ind w:left="'.$indent.'" w:hanging="360"/></w:pPr>'
                .'</w:lvl>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<w:numbering xmlns:mc="http://schemas.openxmlformats.org/markup-compatibility/2006" '
            .'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" '
            .'xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main" '
            .'xmlns:w14="http://schemas.microsoft.com/office/word/2010/wordml" mc:Ignorable="w14">'
            .'<w:abstractNum w:abstractNumId="1"><w:nsid w:val="01001A2B"/>'
            .'<w:multiLevelType w:val="hybridMultilevel"/><w:tmpl w:val="01001A2B"/>'.$bulletLevels.'</w:abstractNum>'
            .'<w:abstractNum w:abstractNumId="2"><w:nsid w:val="02002C3D"/>'
            .'<w:multiLevelType w:val="hybridMultilevel"/><w:tmpl w:val="02002C3D"/>'.$decimalLevels.'</w:abstractNum>'
            .'<w:num w:numId="1"><w:abstractNumId w:val="2"/></w:num>'
            .'<w:num w:numId="2"><w:abstractNumId w:val="1"/></w:num>'
            .'</w:numbering>';
    }
}
