# Word 文档样式、段落排版与页面设置完整参考

> 本文档完整枚举 `zxf\Utils\Office\Word` 中与**样式、段落、页面**相关的全部类、方法、参数、选项、能力、边界规则与示例。覆盖样式构建器（`Style`）、单位换算与页面尺寸（`Utils`）、链式构建器（`Export`）、一行式门面（`Word`）与解析（`Import`）。

---

## 一、能力总览

| 能力域 | 支持内容 |
|---|---|
| 字符样式 | 中西文字体、字号、加粗、斜体、大写、小型大写、删除线/双删除线、下划线 18 种、轮廓/阴影/浮雕/压印、隐藏文字、字距、字符缩放、字距调整、基线偏移、上下标、高亮、字符底纹、字符边框、着重号、语言、东亚排版、RTL |
| 段落样式 | 段落样式 ID、对齐、大纲级别、行距（倍数/固定/最小）、段前段后（磅/缇/行数）、四种缩进（首行/悬挂/左/右，支持 `2em`/`2字符`）、制表位、段落边框与底纹、孤行控制、与下段同页、段中不分页、段前分页、中文避头尾/标点溢出/自动间距/网格对齐、竖排文字、文字对齐 |
| 页面设置 | 纸张（A4/A3/A5/Letter/Legal/Tabloid/B5 或自定义 `[宽,高]` 缇）、纵横方向、7 项页边距（含页眉/页脚/装订线）、分栏 1..8 与栏间距、起始页码、页码格式、页面边框、页面垂直对齐、分节类型、首页不同、奇偶页不同 |
| 页眉页脚 | 默认/首页/偶数页三套独立页眉页脚，文本 + 页码域 + 日期域 + 节页数域 + 样式 |
| 文档设置 | 默认缩放 `zoom`、打开时更新域 `update_fields`、默认制表位、兼容模式、文档属性、字体表、编号表 |
| 块级排版 | 标题 1-6、段落、富文本 runs、超链接、书签、图片、附件、表格、列表、引用、分隔线、目录、批注、水印、封面、分页符、分节符 |

---

## 二、样式构建器 `Style`

### 2.1 常量

| 常量 | 值 | 说明 |
|---|---|---|
| `FONT_SONG` / `FONT_HEI` / `FONT_YAHEI` / `FONT_DENGXIAN` / `FONT_LATIN` | `宋体` / `黑体` / `微软雅黑` / `等线` / `Calibri` | 常用中英文字体 |
| `COLORS` | `black`/`white`/`red`/`green`/`blue`/`yellow`/`orange`/`gray`/`light_gray`/`dark_blue`/`teal` | 命名颜色映射 |
| `HEADINGS` | 层级 1..6 预设数组 | 字号、加粗、颜色、段前段后、行距 |

### 2.2 方法

| 方法 | 参数 | 返回值 | 说明 |
|---|---|---|---|
| `runProperties(array $style): string` | 字符样式数组 | `<w:rPr>...</w:rPr>` 或 `''` | 严格按 `CT_RPr` XSD 顺序生成 |
| `paragraphProperties(array $style): string` | 段落样式数组 | `<w:pPr>...</w:pPr>` 或 `''` | 严格按 `CT_PPr` XSD 顺序生成 |
| `buildBorders(array $borders): string` | 边框数组 | 边框子元素序列 | 供段落/字符/表格/页面边框复用 |
| `resolveColor(mixed $color): ?string` | 命名色/十六进制/`#RRGGBB`/`auto` | 6 位十六进制或 `auto`，非法 `null` | 统一颜色解析 |
| `resolveAlignment(mixed $align): ?string` | 对齐别名 | `left`/`center`/`right`/`both`/`distribute` 或 `null` | `justify` 映射为 `both` |
| `defaultStylesXml(array $options = []): string` | `base_font`/`base_font_east_asia`/`base_size` | `word/styles.xml` | 正文、标题 1-6、超链接、表格样式基类 |
| `defaultSettingsXml(array $options = []): string` | `zoom`/`update_fields`/`even_odd_headers` | `word/settings.xml` | 缩放、默认制表位、奇偶页、更新域、兼容设置 |
| `fontTableXml(array $fontNames): string` | 字体名列表 | `word/fontTable.xml` | 声明文档所用字体 |
| `numberingXml(): string` | 无 | `word/numbering.xml` | 内置编号定义 |

### 2.3 `runProperties()` 全部支持键

| 分组 | 键 | 取值与约束 |
|---|---|---|
| 字体 | `font` / `font_ascii` / `font_hAnsi` / `font_east_asia` / `font_cs` | 字体名，按 `rFonts` 顺序输出并 XML 转义 |
| 字号 | `size` / `font_size` | 磅值，内部转半磅并钳制 `1..1638` 磅（NAN/INF 回退 10.5pt） |
| 颜色 | `color` | `Style::COLORS` 命名色、6 位 RGB、`#RRGGBB`、`auto` |
| 高亮 | `highlight` | `yellow` / `green` / `cyan` / `magenta` / `blue` / `red` / `dark*` / `lightgray` / `black` / `none` |
| 字形开关 | `bold` / `italic` | `true` 开启，`false` 显式关闭，`<w:b w:val="0"/>` |
| 字形开关 | `caps` / `small_caps` / `strike` / `double_strike` | 布尔 |
| 字形开关 | `outline_text` / `outline` / `shadow` / `emboss` / `imprint` | 布尔 |
| 字形开关 | `no_proof` / `noProof` / `snap_to_grid` / `vanish` / `web_hidden` | 布尔 |
| 下划线 | `underline` | `true` 或 `single`/`words`/`double`/`thick`/`dotted`/`dottedheavy`/`dash`/`dashheavy`/`dashlong`/`dashlongheavy`/`dotdash`/`dotdashheavy`/`dotdotdash`/`dotdotdashheavy`/`wavy`/`wavyheavy`/`wavydouble`/`singleAccounting`/`doubleAccounting`（大小写不敏感，非法丢弃） |
| 效果 | `effect` | `none`/`shadow`/`outline`/`emboss`/`imprint` |
| 字距 | `spacing` | 长度（缇或 `'2pt'`/`'1cm'`），钳制 `±31680` 缇 |
| 缩放 | `w` | 百分比 `0..600` |
| 字距调整 | `kern` | `0..100` 半磅 |
| 位置 | `position` | 长度（缇或带单位），钳制 `±31680` 缇 |
| 边框 | `character_borders` | 同 `buildBorders()` |
| 底纹 | `character_shading` | `['fill'=>'FFF2CC','val'=>'clear']` 或色值字符串；`val` 白名单 `clear`/`pct5`..`pct95`/`solid` |
| 压缩 | `fit_text` | 缇值 `1..31680` |
| 上下标 | `vert_align` / `vertAlign` | `superscript` / `subscript` / `baseline` |
| 文字方向 | `rtl` / `cs` | 布尔 |
| 着重号 | `emphasis` | `dot` / `circle` / `comma` / `caret` / `underdot` |
| 语言 | `lang` | 字符串或 `['val'=>'zh-CN','east_asia'=>'zh-CN','bidi'=>'ar-SA']` |
| 东亚排版 | `east_asian_layout` | `['combine'=>'...','fit_text'=>'...','vert'=>'...','vert_combine'=>'...']` |

### 2.4 `paragraphProperties()` 全部支持键

| 分组 | 键 | 取值与约束 |
|---|---|---|
| 样式 | `style` / `pStyle` | 样式 ID，匹配 `[A-Za-z0-9_\-]{1,64}` |
| 分页控制 | `keep_with_next` / `keepNext`、`keep_lines` / `keepLines`、`page_break_before` | 布尔 |
| 孤行 | `widow_control` | 布尔，显式输出 `w:val="1"/"0"` |
| 编号 | `numbering` | `['level'=>0..8, 'num_id'=>0..999]`（`numId` 别名） |
| 行号 | `suppress_line_numbers` | 布尔 |
| 边框 | `borders` | `buildBorders()` 规格，如 `['top'=>['val'=>'single','sz'=>6,'color'=>'1F4E79']]` |
| 底纹 | `shading` | `['fill'=>'F2F6FC']` 或色值，输出 `w:shd` |
| 制表位 | `tabs` | 最多 64 项 `['position'=>'4cm','alignment'=>'left','leader'=>'dot']`；`alignment` 白名单 `left/center/right/decimal/bar/clear`，`leader` 白名单 `none/dot/hyphen/underscore/heavy/middleDot`，位置 `0..31680` 缇 |
| 中文排版 | `suppress_auto_hyphens`、`kinsoku`、`word_wrap`、`overflow_punct`、`top_line_punct`、`auto_space_de`、`auto_space_dn`、`bidi`、`adjust_right_ind`、`snap_to_grid` | 布尔，按 `CT_PPr` 顺序输出 |
| 段间距 | `space_before` / `spacing_before`、`space_after` / `spacing_after` | 磅或带单位长度，钳制 `±31680` 缇 |
| 行数间距 | `before_lines` / `after_lines` | 行数 ×100，钳制 `0..31680` |
| 行距 | `line_at_least` / `line_exact` | 磅值，`lineRule="atLeast"/"exact"` |
| 行距倍数 | `line_spacing` / `line_multiple` / `line` | 倍数（如 `1.5`），`lineRule="auto"`，钳制至 `31680` 缇；NAN/非正数回退 1.0 |
| 缩进 | `indent_left` / `indent_start` / `indent_right` | 长度或带单位，钳制 `±31680` 缇 |
| 缩进 | `indent_first` / `indent_hanging` | 支持 `'2em'`/`'2字符'` 自动转字符缩进，或长度转缇 |
| 字符缩进 | `indent_left_chars` / `indent_first_chars` / `indent_hanging_chars` | 字符数 ×100，钳制 `0..31680` |
| 上下文 | `contextual_spacing`、`mirror_indent` | 布尔 |
| 对齐 | `align` / `jc` | `left`/`center`/`right`/`both`/`justify`/`distribute` |
| 竖排 | `text_direction` | `lrTb`/`tbRl`/`btLr`/`lrTbV`/`tbRlV`/`tbLrV` |
| 文字对齐 | `text_alignment` | `top`/`center`/`bottom`/`baseline` |
| 大纲 | `outline_level` | `0..8` |

### 2.5 `buildBorders()` 全部支持键

键顺序固定 `top, left, bottom, right, insideH, insideV`；值为 `false`/`'none'` 表示无边框，字符串视为 `val` 简写，或数组：

| 键 | 取值 |
|---|---|
| `val` | `none`/`nil`/`single`/`thick`/`double`/`dotted`/`dashed`/`dotDash`/`dotDotDash`/`triple`/`thinThickSmallGap`/`thickThinSmallGap`/`thinThickMediumGap`/`thickThinMediumGap`/`thinThickLargeGap`/`thickThinLargeGap`/`singleWavy`/`doubleWavy`/`dashSmallGap`/`dashDotStroked`/`threeDEmboss`/`threeDEngrave`/`outset`/`inset`（非法回退 `single`） |
| `size` / `sz` | 1/8 磅单位，钳制 `0..96` |
| `space` | 间距磅，钳制 `0..31` |
| `color` | 命名色/十六进制，默认 `000000` |

---

## 三、单位换算与页面尺寸 `Utils`

常量：`TWIPS_PER_INCH=1440`、`POINTS_PER_INCH=72`、`TWIPS_PER_POINT=20`、`EMU_PER_INCH=914400`、`EMU_PER_CM=360000`、`EMU_PER_MM=36000`、`EMU_PER_POINT=12700`、`DEFAULT_DPI=96`、`EMU_PER_PX=9525`、`LINE_AUTO_BASE=240`、`A4_WIDTH=11906`、`A4_HEIGHT=16838`、`LETTER_WIDTH=12240`、`LETTER_HEIGHT=15840`、`PAGE_SIZES`。

| 方法 | 说明 |
|---|---|
| `pointsToTwips()` / `twipsToPoints()` | 磅 ↔ 缇 |
| `mmToTwips()` / `cmToTwips()` / `inchToTwips()` | 毫米/厘米/英寸 → 缇 |
| `pointsToHalfPoint()` / `halfPointToPoints()` | 磅 ↔ 半磅（钳制 `1..1638` 磅） |
| `pxToEmu()` / `emuToPx()` / `cmToEmu()` / `mmToEmu()` / `inchToEmu()` / `emuToCm()` | 图片与长度单位换算 |
| `lengthToEmu(string\|int\|float $length): ?int` | 带单位长度转 EMU |
| `lengthToTwips(string\|int\|float $length): ?int` | 带单位长度（`pt`/`cm`/`mm`/`in`/`px`/`twips`/`dxa` 或裸数字）转缇，钳制 `±31680`，`INF` 返回 `null` |
| `normalizeColor()` / `rgbToHex()` | 颜色规范化 |
| `escapeXml()` / `sanitizeFileName()` / `formatNumber()` | XML 安全与文件名清洗 |
| `resolvePageSize(string\|array $size, bool $landscape = false): ?array` | 纸张名或 `[宽, 高]` 缇解析，横向自动交换宽高 |

---

## 四、页面与段落构建器 `Export`

### 4.1 页面与文档设置方法

| 方法 | 参数 | 说明 |
|---|---|---|
| `setPage(string\|array $size = 'A4', string $orientation = 'portrait', array $margins = [], int $columns = 1, string\|int $column_space = 720)` | 纸张/方向/页边距/分栏/栏间距 | 页边距 7 键：`top`/`right`/`bottom`/`left`/`header`/`footer`/`gutter`；支持 `'2cm'`/`'12pt'`；分栏钳制 `1..8`，边距与栏间距钳制 `0..31680` 缇 |
| `setZoom(int $percent)` | `10..400` | 文档默认缩放百分比 |
| `setUpdateFields(bool $update)` | 布尔 | 打开文档时提示刷新域 |
| `setPageBorders(array $borders)` | `buildBorders()` 规格，`[]` 取消 | 页面边框 `w:pgBorders` |
| `setPageVerticalAlign(string $align)` | `top`/`center`/`bottom` | 页面内容垂直对齐 `w:vAlign` |
| `setPageStart(?int $start)` | 页码起始值或 `null` | `w:pgNumType w:start` |
| `setPageNumberFormat(?string $format)` | `decimal`/`upperRoman`/`lowerRoman`/`upperLetter`/`lowerLetter`/`chineseCounting`/`chineseCountingThousand`/`chineseLegal`/`cardinal`/`ordinal`/`null` | 页码格式，非法抛 `InvalidArgumentException` |
| `addSectionBreak(array $override = [])` | 可覆写 `size`/`orientation`/`margins`/`columns`/`column_space`/`start_page`/`number_format`/`type`/`borders`/`vertical_align` | 插入分节符并切换后续页面设置；`type` 支持 `nextPage`/`continuous`/`evenPage`/`oddPage` |
| `setProperties(array $properties)` | `title`/`subject`/`creator`/`keywords`/`description`/`last_modified_by`/`category`/`company`/`manager`/`language`/`created`/`modified` | 核心文档属性 |
| `setBaseStyle(array $style)` | `runProperties()` 键 | 默认正文样式 |
| `setHeader(array\|string\|null $header, string $type = 'default')` | `text`/`page_number`/`date`/`style`；`type` = `default`/`first`/`even` | 设置页眉，`first` 自动开启 `titlePg`，`even` 自动开启奇偶页不同 |
| `setFooter(array\|string\|null $footer, string $type = 'default')` | 同上 | 设置页脚 |
| `setWatermark(array\|string\|null $watermark)` | 字符串或 `text`/`color`/`opacity`/`size`/`rotation` | VML 文字水印 |
| `setCover(array $cover)` | `title`/`subtitle`/`meta`/`date`/`color`/`bottom_lines` | 封面页 |
| `setLimits(int $maxBlocks = 0, int $maxImages = 0, int $maxBytes = 0)` | 块数/图片数/字节上限 | 资源防护（默认 20000 块 / 200 图 / 100MB） |

### 4.2 段落与块级方法

| 方法 | 参数 | 说明 |
|---|---|---|
| `addHeading(string $text, int $level = 1, array $style = [])` | 文本、级别 1..6、附加样式 | 套用内建 Heading 样式并写显式格式 |
| `addParagraph(string\|array $content, array $options = [])` | 纯文本或 runs 数组 + `paragraphProperties()` 键 | 字符串 `\n` 转软回车、`\t` 转制表符；runs 支持标量、`['text'=>..., 'bold'=>true, ...]`、`['type'=>'link','text'=>'官网','url'=>'https://…']`、`['type'=>'image','path'=>...]`、`['type'=>'br']`/`['type'=>'tab']`/`['type'=>'page_break']` |
| `addImage(string\|array $image, array $options = [])` | 路径或 `['path'\|'data','width','height','mode','align','alt','behind']` | 支持 `inline`/`anchor`、宽高数字 px 或 `'5cm'`/`'2in'`/`'144pt'` |
| `addAttachment()` / `addTable()` / `addList()` / `addPageBreak()` / `addComment()` / `addHorizontalRule()` / `addQuote()` / `addToc()` / `addBookmark()` / `addBlock()` | 对应块参数 | 其余块级能力 |
| `binary()` / `save(string $filePath)` / `savedPath()` / `response()` / `download()` | 输出 | 生成二进制、0444 只读落盘、下载响应 |
| `Word::builder()` / `Word::binary()` / `Word::write()` / `Word::download()` / `Word::response()` | 门面 | 静态入口 |

### 4.3 一行式 `applyOptions()` 全局选项

| 选项 | 说明 |
|---|---|
| `page` | `size`/`orientation`/`margins`/`columns`/`column_space`/`start_page`/`number_format`/`borders`/`vertical_align` |
| `zoom` / `update_fields` | 缩放与打开时更新域 |
| `properties` / `base_style` | 文档属性与正文默认样式 |
| `header` / `footer` / `header_first` / `footer_first` / `header_even` / `footer_even` | 三套页眉页脚 |
| `watermark` / `cover` / `limits` | 水印、封面、资源上限 |

---

## 五、解析能力 `Import`

`Word::read()` / `Word::text()` / `Word::tables()` / `Word::meta()` / `Word::images()` / `Word::builder()` / `Word::reader()` / `Word::canRead()` / `Word::isWord()` / `Word::inspect()` / `Word::vendor()`。

导入结果包含段落文本与样式、表格、图片、批注、超链接、附件、页眉页脚、页面设置与元数据；正文解析保持纯净，不混入样式标记。安全约束沿用 OOXML 校验器（ZIP 炸弹、路径穿越、XXE、危险域实体混淆与拆分绕过防护）。

---

## 六、安全与边界规则

1. 所有枚举属性（下划线、效果、着重号、段落样式 ID、对齐、制表位、边框、页面垂直对齐、页码格式）均采用白名单校验，非法值丢弃或拒绝，杜绝属性注入与 Word 修复提示。
2. 所有长度与数值钳制在 OOXML 合法区间：`±31680` 缇（±22 英寸）、字号 `1..1638` 磅、边框 `0..96` 与 `0..31`、分栏 `1..8`、缩放 `10..400`、列表层级 `0..8`、制表位最多 64 项。
3. `CT_RPr` 与 `CT_PPr` 按 XSD 顺序输出，页眉页脚引用、分节类型、`pgSz`/`pgMar`/`pgBorders`/`pgNumType`/`cols`/`vAlign`/`titlePg`/`docGrid` 按 `CT_SectPr` 顺序输出。
4. 导出的服务器落盘文件统一经 `FileGuard::writeReadOnly()` 以 `0444` 只读原子写入，并注册 `FileCleaner` 自动清理。

---

## 七、完整综合示例

```php
use zxf\Utils\Office\Word\Style;
use zxf\Utils\Office\Word\Word;

$binary = Word::builder()
    ->setPage('A4', 'portrait', [
        'top' => '2.5cm', 'bottom' => '2.5cm', 'left' => '3cm', 'right' => '2.6cm',
        'header' => '1.5cm', 'footer' => '1.5cm',
    ], 1)
    ->setZoom(120)
    ->setUpdateFields(true)
    ->setPageBorders(['top' => ['val' => 'single', 'sz' => 8, 'color' => '1F4E79']])
    ->setPageVerticalAlign('top')
    ->setBaseStyle(['font_east_asia' => Style::FONT_SONG, 'font' => Style::FONT_LATIN, 'size' => 10.5])
    ->setHeader(['text' => '2026 年度项目报告', 'style' => ['align' => 'center', 'color' => '808080', 'size' => 9]])
    ->setFooter(['text' => '第 ', 'page_number' => 'X/Y', 'style' => ['align' => 'center']])
    ->addHeading('一、项目概述', 1)
    ->addParagraph([
        ['text' => '本年度', 'bold' => true, 'color' => '1F4E79'],
        ['text' => '已完成全部交付，', 'italic' => true],
        ['type' => 'link', 'text' => '查看明细', 'url' => 'https://example.com/report'],
    ], [
        'align' => 'both',
        'indent_first' => '2字符',
        'line_spacing' => 1.5,
        'space_before' => '6pt',
        'space_after' => '6pt',
        'kinsoku' => true,
        'snap_to_grid' => false,
        'borders' => ['bottom' => ['val' => 'dotted', 'sz' => 4, 'color' => 'D9D9D9']],
        'shading' => ['fill' => 'F7FAFF'],
        'tabs' => [['position' => '8cm', 'alignment' => 'right', 'leader' => 'dot']],
    ])
    ->addQuote('规范排版是专业文档的基础。', ['align' => 'center', 'shading' => ['fill' => 'F2F2F2']])
    ->addPageBreak()
    ->setPageNumberFormat('upperRoman')
    ->addParagraph('附录：前置说明（罗马页码节）')
    ->addSectionBreak(['size' => 'A4', 'orientation' => 'landscape', 'columns' => 2, 'start_page' => 1, 'number_format' => 'decimal'])
    ->addParagraph('附录正文：横向双栏排版')
    ->binary();

file_put_contents('/tmp/项目报告.docx', $binary);
```
