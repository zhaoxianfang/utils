# Excel 单元格生成与处理完整参考

> 本文档完整枚举 `zxf\Utils\Office\Excel` 中与**单元格**相关的全部类、方法、参数、选项、能力、边界规则与示例。覆盖生成（`Export`）、解析（`Import`）、结构化二维数组（`Structured`）、坐标工具（`Cell`）、样式预设（`Style`）、CSV 单元格（`Csv`）与安全求值（`Formula`）。

---

## 一、能力总览

| 能力域 | 支持内容 |
|---|---|
| 数据类型 | 整数、浮点数、超长数字精确字符串、前导零编号、`DateTimeInterface`、布尔、错误值、公式、普通文本、内联富文本、单元格图片、OLE 附件 |
| 坐标与区域 | `A1` 坐标解析/校验、区域 `A1:C3` 规范化、行列范围 `1:3`/`A:C`、生成器遍历、坐标包含判定、工作表名称清洗 |
| 字体样式 | 字体名、字号、加粗、斜体、删除线、下划线（含双下划线/会计下划线）、轮廓、阴影、上下标、字体颜色 |
| 填充与边框 | 纯色填充与 5 种图案填充、四边独立边框、8 种线型、边框颜色 |
| 对齐与文本 | 水平/垂直对齐、自动换行、缩进、旋转、缩小适应、引号前缀、两端对齐末行、阅读顺序 |
| 数字格式 | 内置格式 ID 自动复用、自定义 `numFmt` 代码、14 个预设常量、3 个预设方法 |
| 单元格保护 | `locked` / `hidden` |
| 单元格交互 | 超链接、批注（文本/作者/尺寸）、数据验证、条件格式、合并单元格、冻结窗格、自动筛选 |
| 富文本 | 多段 `<r>` 内联富文本，每段独立字体/字号/粗斜体/下划线/上下标/颜色；导入端按纯文本完整读回 |
| 单元格图片 | Microsoft 365 `richValue`「置入单元格」与 WPS `DISPIMG` 双模式；导入三通道解析并支持路径回填 |
| 解析结果 | 0 起始稠密二维数组、公式原文与计算缓存值、样式/批注/超链接/校验/图片/附件元数据、结构化的 `sheet1/row_1/A1` 三级数组 |

---

## 二、坐标与区域工具 `Cell`

所有行列索引 **0 起始**；`row_number` / `col_letter` / `ref` 为 **1 起始**的 Excel 表示。常量：`MAX_ROWS = 1048576`、`MAX_COLUMNS = 16384`（XFD）。

| 方法 | 参数 | 返回值 | 说明 |
|---|---|---|---|
| `columnToIndex(string $column): int` | 列字母 `A`/`XFD` | `0..16383` 或 `-1` | 大小写不敏感，越界返回 `-1` |
| `indexToColumn(int $index): string` | 0 起始列索引 | 列字母或 `''` | 越界返回空串 |
| `parseRef(string $ref): ?array` | 如 `B7` | `['ref','row','col','row_number','col_letter']` 或 `null` | 校验坐标合法性 |
| `isValidRef(string $ref): bool` | 如 `B7` | `bool` | `parseRef() !== null` |
| `parseRange(string $range): ?array` | 如 `A1:C3`、`C3:A1`、`A1` | `['ref','start_row','end_row','start_col','end_col','width','height']` 或 `null` | 坐标颠倒自动规范化 |
| `isValidRange(string $range): bool` | 如 `A1:C3` | `bool` | 区域合法性判断 |
| `normalizeRange(string $range): ?string` | 如 `C3:A1` | `'A1:C3'` 或 `null` | 统一区域表示 |
| `parseRowRange(string $range): ?array` | `1:3` 或 `5` | `[startRow, endRow]`（0 起始） | 行范围解析 |
| `parseColumnRange(string $range): ?array` | `A:C` 或 `D` | `[startCol, endCol]`（0 起始） | 列范围解析 |
| `rangeCells(string $range): Generator` | 如 `A1:C3` | `Generator<int,array>` | 惰性生成器，避免大区域一次性数组化 |
| `coordInRange(int $row, int $col, string $range): bool` | 0 起始行列 + 区域 | `bool` | 判断坐标是否落在区域内 |
| `sanitizeSheetName(string $name): string` | 工作表名称 | 安全名称 | 剔除控制字符、替换 `\/ ? * [ ] :`、截断 31 字符、空名回退 `Sheet` |
| `escapeXml(string $value): string` | 任意文本 | 安全 XML 文本 | 委托 `OfficeUtil::escapeXml()`，剔除 XML 1.0 非法字符与非字符 |
| `sanitizeFileName(string $name): string` | 文件名 | 安全文件名 | 委托 `OfficeUtil::sanitizeFileName()` |
| `formatNumber(int\|float $value): string` | 数值 | 无损字符串 | 委托 `OfficeUtil::formatNumber()`，不受 `precision` 影响 |

示例：

```php
use zxf\Utils\Office\Excel\Cell;

Cell::columnToIndex('C');          // 2
Cell::indexToColumn(16383);        // 'XFD'
Cell::parseRef('b7');              // ['ref'=>'B7','row'=>6,'col'=>1,'row_number'=>7,'col_letter'=>'B']
Cell::normalizeRange('C3:A1');     // 'A1:C3'
Cell::coordInRange(1, 2, 'A1:C3'); // true
foreach (Cell::rangeCells('A1:B2') as $cell) {
    echo $cell['ref'];             // A1, B1, A2, B2
}
```

---

## 三、样式预设 `Style`

### 3.1 数字格式常量

| 常量 | 值 | 含义 |
|---|---|---|
| `FORMAT_GENERAL` | `General` | 常规 |
| `FORMAT_INTEGER` | `#,##0` | 千分位整数 |
| `FORMAT_DECIMAL` | `#,##0.00` | 千分位两位小数 |
| `FORMAT_CURRENCY` | `"¥"#,##0.00` | 人民币金额 |
| `FORMAT_USD` | `"$"#,##0.00` | 美元金额 |
| `FORMAT_ACCOUNTING` | `"¥"#,##0.00;[Red]("¥"#,##0.00);"-"` | 人民币会计格式（负数红字括号） |
| `FORMAT_ACCOUNTING_USD` | `"$"#,##0.00;[Red]("$"#,##0.00);"-"` | 美元会计格式 |
| `FORMAT_INTEGER_RED_NEG` | `#,##0;[Red]-#,##0` | 整数负数红字 |
| `FORMAT_DECIMAL_RED_NEG` | `#,##0.00;[Red]-#,##0.00` | 两位小数负数红字 |
| `FORMAT_PERCENT_RED_NEG` | `0.00%;[Red]-0.00%` | 百分比负数红字 |
| `FORMAT_PERCENT` | `0.00%` | 百分比两位小数 |
| `FORMAT_PERCENT_INT` | `0%` | 百分比整数 |
| `FORMAT_DATE` | `yyyy-mm-dd` | 日期 |
| `FORMAT_DATETIME` | `yyyy-mm-dd hh:mm:ss` | 日期时间 |
| `FORMAT_TIME` | `hh:mm:ss` | 时间 |
| `FORMAT_DATE_COMPACT` | `yymmdd` | 紧凑日期 |
| `FORMAT_DATE_YM` | `yyyy-mm` | 年月 |
| `FORMAT_ELAPSED_TIME` | `[h]:mm:ss` | 累计时长（超 24 小时不归零） |
| `FORMAT_THOUSANDS` | `#,##0,"千"` | 千位缩写 |
| `FORMAT_FRACTION` | `# ?/?` | 分数 |
| `FORMAT_TEXT` | `@` | 强制文本（防公式注入） |
| `FORMAT_SCIENTIFIC` | `0.00E+00` | 科学计数法 |

配色常量：`COLOR_HEADER_BG = '4472C4'`、`COLOR_TITLE_BG = '1F4E78'`、`COLOR_ZEBRA_BG = 'D9E1F2'`、`COLOR_TOTAL_BG = 'EDEDED'`。

### 3.2 样式方法

| 方法 | 参数 | 返回 | 说明 |
|---|---|---|---|
| `header()` | 无 | `array` | 加粗白字深蓝底、居中、自动换行、细边框 |
| `title()` | 无 | `array` | 14 号加粗白字藏蓝底、居中 |
| `total()` | 无 | `array` | 加粗、浅灰底、细边框 |
| `zebra()` | 无 | `array` | 浅蓝底、细边框 |
| `bordered()` | 无 | `array` | 细边框、垂直居中 |
| `currency(bool $usd = false)` | 美元开关 | `array` | 金额右对齐 |
| `accounting(bool $usd = false)` | 美元开关 | `array` | 会计金额右对齐 |
| `percent()` | 无 | `array` | `0.00%` 右对齐 |
| `date()` | 无 | `array` | `yyyy-mm-dd` 居中 |
| `dateTime()` | 无 | `array` | `yyyy-mm-dd hh:mm:ss` 居中 |
| `elapsedTime()` | 无 | `array` | `[h]:mm:ss` 居中 |
| `fixed(int $decimals = 2, bool $thousands = true, bool $negativeRed = false)` | 小数位 0..8、千分位、负数红字 | `array` | 自定义小数格式 + 右对齐 |
| `text()` | 无 | `array` | 强制文本格式 |
| `zebraRows(string $startColumn, string $endColumn, int $startRow, int $rowCount, int $stripeEvery = 2, int $stripeOffset = 0, int $maxStyles = 2000)` | 起止列、起始行、行数、步长/偏移、安全上限 | `array<string,array>` | 按行批量生成斑马纹区域样式映射 |

---

## 四、单元格生成 `Export`

### 4.1 入口方法

| 方法 | 说明 |
|---|---|
| `Export::make(): static` | 创建链式构建器 |
| `Export::saveAs(string $path, array $sheets, array $options = []): string` | 一行式保存并返回路径 |
| `Export::downloadAs(string $fileName, array $sheets, array $options = []): void` | 一行式浏览器下载 |
| `Export::binary(array $sheets, array $options = []): string` | 一行式返回 xlsx 二进制（零临时文件） |
| `Export::fromArray(array $sheets, array $options = []): static` | 数组声明转实例 |
| `addSheet(string $name, array $rows, array $options = []): static` | 新增工作表（`sheet()` 为别名） |
| `merge(string ...$refs): static` | 向当前工作表追加合并区域 |
| `setWidths(array $widths): static` | 设置当前工作表列宽 |
| `addImage(string $cell, string $path, ?int $width = null, ?int $height = null): static` | 按路径添加单元格图片 |
| `addImageData(string $cell, string $data, ?int $width = null, ?int $height = null): static` | 按二进制直接添加单元格图片 |
| `addAttachment(string $cell, string\|array $attachment, array $options = []): static` | 添加单元格 OLE 附件 |
| `setFileName()` / `setCreator()` / `setImageMode()` / `setProperties()` / `setDefinedNames()` / `setCalcMode()` / `setEvaluateFormulas()` / `setFormulas()` / `setLimits()` | 工作簿级配置 |
| `output(): string` / `save(string $path): string` / `download(?string $fileName = null): void` | 生成/落盘/下载 |
| `flaggedFormulas(): array` | 返回被放行的中危外带公式告警清单 |

> `addImageData()` 作用于**当前最后添加的工作表**，如需给前一张表插图，须在 `addSheet()` 下一张表之前调用。

### 4.2 单元格相关工作表选项完整枚举

| 选项 | 类型 / 默认 | 单元格层作用 |
|---|---|---|
| `header` | `bool` / `false` | 首行自动加粗 |
| `styles` | `array` / `[]` | 按单元格坐标或区域叠加样式（见 4.3） |
| `numberFormats` | `array` / `[]` | 按区域设置数字格式，如 `['C2:C10' => '#,##0.00']` |
| `cellTypes` | `array` / `[]` | 按坐标显式指定单元格类型（见 4.4） |
| `rich_text` | `array` / `[]` | 按坐标指定多段内联富文本（见 4.5） |
| `formulas` | `array` / `[]` | 按坐标指定公式映射（见 4.6），自动写入 `<f>` 与 `<v>` 缓存值 |
| `formulas` | `bool` / `false` | 工作簿/工作表级开关：开启后以 `=` 开头的文本自动写为公式（与数组形态互斥，推荐用 `setFormulas(true)` 设置开关） |
| `comments` | `array` / `[]` | 单元格批注，支持纯文本或数组（见 4.7） |
| `hyperlinks` | `array` / `[]` | 超链接映射 `['A2' => 'https://example.com']` 或含 `target`/`tooltip`/`display` 的数组 |
| `data_validations` / `dataValidations` | `array` / `[]` | 数据验证规则 `['range'=>'B2:B10','type'=>'list','formula1'=>'"是,否"']` |
| `conditional_formats` / `conditionalFormats` | `array` / `[]` | 条件格式规则列表（`range`/`type`/`operator`/`formula`/`dxf`） |
| `merges` | `array` / `[]` | 合并单元格区域数组 |
| `images` | `array` / `[]` | 图片列表，每项含 `cell` 与 `path`/`data` |
| `attachments` | `array` / `[]` | 附件列表，每项含 `cell` 与 `path`/`data`/`name` |
| `image_mode` | `string` / `excel` | `excel`（Microsoft 365 richValue）或 `wps`（DISPIMG） |
| `widths` | `array\|string` / `[]` | 列宽映射，支持 `'auto'` 整表或单列自适应 |
| `row_heights` / `rowHeights` | `array` / `[]` | 行高映射（行号或区域 => 磅值） |
| `hiddenRows` / `hiddenCols` | `array\|string` / `[]` | 隐藏行/列范围 |
| `rowStyles` | `array` / `[]` | 按行设置样式 |
| `outline` | `array` / `[]` | 行分组大纲级别 |
| `freeze` | `string` / `''` | 冻结窗格坐标，如 `A2` |
| `autofilter` | `string\|bool` / `false` | 自动筛选区域 |
| `tab_color` | `string\|null` / `null` | 工作表标签颜色 |
| `show_grid_lines` | `bool` / `true` | 是否显示网格线 |
| `protection` | `array\|bool` / `false` | 工作表保护配置 |
| `page_setup` / `print_options` | `array` / `[]` | 页面与打印设置 |
| `defaultRowHeight` / `defaultColWidth` | `float` / `15` / 无 | 默认行高与列宽 |

### 4.3 `styles` 支持的全部样式键

按坐标（`'C2'`）或区域（`'A1:F20'`、`'1:3'`、`'A:C'`）指定，可叠加；解析后的等价 XF 自动去重。

| 分组 | 键 | 取值与约束 |
|---|---|---|
| 字体 | `font` | 字体名，截断至 255 字符 |
| 字体 | `font_size` | 磅值，钳制 `1..409`，非法/非有限回退 `11` |
| 字体 | `bold` / `italic` / `strike` | 布尔 |
| 字体 | `underline` | `true` 或 `single` / `double` / `singleAccounting` / `doubleAccounting` |
| 字体 | `font_outline` / `font_shadow` | 布尔 |
| 字体 | `vert_align` / `vertAlign` | `superscript` / `subscript` / `baseline` |
| 字体 | `color` | 6 位 RGB 或 8 位 ARGB（可带 `#`），非法回退 `FF000000` |
| 填充 | `fill` | 6 位 RGB 或 8 位 ARGB |
| 填充 | `fill_pattern` | `solid` / `gray125` / `lightGray` / `darkGray` / `lightHorizontal` / `lightVertical` |
| 边框 | `border` | `true` 四边细边框 |
| 边框 | `border_style` | `thin` / `medium` / `thick` / `dotted` / `dashed` / `double` / `hair` / `mediumDashed` |
| 边框 | `border_color` | 边框色 |
| 边框 | `border_sides` | `['left'=>['style'=>'thin','color'=>'FF0000'], 'right'=>false, ...]`；`false`/`null` 关闭该边 |
| 数字 | `format` | 内置格式代码自动复用 `numFmtId`，其余分配 ≥165 |
| 对齐 | `align` | `general` / `left` / `center` / `right` / `fill` / `justify` / `centerContinuous` / `distributed`；非法值丢弃 |
| 对齐 | `valign` | `top` / `center` / `bottom` / `justify` / `distributed`；非法值丢弃 |
| 对齐 | `wrap` | 自动换行 |
| 对齐 | `indent` | 缩进 `0..250` |
| 对齐 | `rotation` | 文本旋转 `0..180` |
| 对齐 | `shrinkToFit` | 缩小字体填充 |
| 对齐 | `quote_prefix` / `quotePrefix` | 引号前缀（强制文本解释） |
| 对齐 | `justify_last_line` | 两端对齐末行 |
| 对齐 | `reading_order` | `1`（从左到右）或 `2`（从右到左） |
| 保护 | `protection` | `['locked'=>bool, 'hidden'=>bool]` |

### 4.4 `cellTypes` 支持的全部类型

| 类型值 | 写出 XML | 说明 |
|---|---|---|
| `text` / `s` | `t="s"` 共享字符串 | 强制文本，不参与公式解析 |
| `inlineStr` | `t="inlineStr"` | 内联字符串 |
| `richText` / `rich` | `t="inlineStr"` + `<is><r>` | 值为富文本片段数组 |
| `number` | 数值 `<v>` | 超长数字字符串自动降级为文本避免精度丢失 |
| `date` | Excel 日期序列号 | 必须配合日期 `format`，否则默认套用 `yyyy-mm-dd hh:mm:ss`；超出 1900..9999 降级为文本 |
| `boolean` | `t="b"` | `1`/`0` |
| `error` / `e` | `t="e"` | 仅允许 `#NULL!` `#DIV/0!` `#VALUE!` `#REF!` `#NAME?` `#NUM!` `#N/A` `#GETTING_DATA` `#SPILL!` `#CALC!`；非法降级 `#VALUE!` |
| `formula` / `f` | `<f>` + `<v>` | 自动安全求值并写入缓存值 |

### 4.5 富文本单元格示例

```php
use zxf\Utils\Office\Excel\Export;

Export::make()
    ->addSheet('富文本', [['说明', null]], [
        'rich_text' => [
            'B1' => [
                ['text' => '重要：', 'bold' => true, 'color' => 'C00000', 'size' => 14],
                ['text' => '本期净利润', 'italic' => true, 'underline' => 'double'],
                ['text' => ' 同比增长', 'vert_align' => 'superscript', 'font' => '微软雅黑'],
            ],
        ],
    ])
    ->save('/tmp/rich.xlsx');
```

每个片段支持 `text` / `bold` / `italic` / `strike` / `underline` / `color` / `size` / `font` / `vert_align`。单格最多 100 段、总文本 32767 字符。导入端按纯文本完整读回 `重要：本期净利润 同比增长`。

### 4.6 公式单元格三种写法

```php
Export::make()->setCalcMode('auto', true)->setFormulas(true) // 开启「= 开头文本转公式」
    ->addSheet('经营明细', [
        ['收入', '成本', '毛利润', '毛利率'],
        [8420.50, 4534.20, '=C2-D2', '=E2/C2'],
    ], [
        'formulas' => ['C3' => 'SUM(C2:C2)', 'D3' => ['formula' => 'E2/C2', 'value' => 0.46152841280209]],
        'styles' => ['C2:D3' => \zxf\Utils\Office\Excel\Style::currency()],
    ])
    ->save('/tmp/formula.xlsx');
```

- 显式 `['formula' => ..., 'value' => ...]` 以给定缓存值为权威，同时参与依赖公式求值；
- 未给定缓存值时由纯 PHP 安全公式引擎计算并写入 `<v>`，杜绝公式表达式泄漏；
- 高危公式（DDE/XLM 命令执行类）直接拒绝写出，中危外带公式记录于 `flaggedFormulas()`。

### 4.7 批注单元格（文本与对象两种写法）

```php
'comments' => [
    'A1' => '普通批注',
    'B2' => ['text' => '审核说明', 'author' => '审计员', 'width' => 200, 'height' => 90],
]
```

`author` 最长 64 字符，自动维护 authors 表；`width` 钳制 `40..800 pt`，`height` 钳制 `30..600 pt`，同步影响 VML 锚点尺寸。

---

## 五、单元格解析 `Import`

### 5.1 读取入口

| 方法 | 说明 |
|---|---|
| `Import::read(string $filePath, array $options = []): array` | 返回按工作表名索引的完整结构 |
| `Import::rows(string $filePath, int\|string $sheet = 0, array $options = []): array` | 仅返回单表二维行数组 |
| `Import::sheetNames(string $filePath, array $options = []): array` | 工作表名称列表 |
| `Import::iterate(int\|string $sheet = 0, array $options = []): Generator` | 逐行生成器，降低大表峰值内存 |
| `Import::meta(int\|string\|null $sheet = null): array` / `metaFile()` | 工作簿/工作表元数据 |
| `Import::getSheetData()` / `getData()` / `sheetCount()` / `getSheetNames()` | 实例式读取 |
| `Import::evaluateWorkbookFormulas(array &$sheets): void` | 补全缺失缓存值并展开共享公式 |
| `Import::sheetAttachments()` / `Import::attachments()` | 只读解析嵌入 OLE 附件 |
| `Import::macroInfo()` | VBA 宏静态风险分析 |
| 实例设置器 | `setImageSavePath` / `setImageNamer` / `setDateFormat` / `setPreserveOversizedNumbers` / `setNormalizeFloat` / `setReplaceImageValue` / `setIncludeImageData` / `setIncludeStyles` / `setLimits` / `setIncludeFormulas` / `setEvaluateFormulas` / `setEvaluateTextFormulas` / `setRowRange` / `setColumnRange` / `setMaxReadRows` / `setSecurity` |

### 5.2 读取选项完整枚举

| 选项 | 类型 / 默认 | 说明 |
|---|---|---|
| `sheets` | `array\|null` / `null` | 指定读取的工作表索引或名称，null 为全部 |
| `header` | `bool` / `false` | 首行作为表头单独返回 |
| `limit` / `max_rows` | `int` / `0` | 每表最多读取行数 |
| `max_read_rows` | `int` / `0` | 读取行数硬上限 |
| `max_columns` / `max_cells` / `max_grid_cells` | `int` / `0` / `5000000` | 列数、单元格与网格面积上限（防稀疏远坐标 OOM） |
| `row_range` / `column_range` | `array\|null` / `null` | 行列范围 `[起始, 结束]`（1 起始） |
| `formulas` | `bool` / `false` | 返回公式原文 |
| `include_formulas` | `bool` / `false` | 附带 `formulas` 与 `formula_cells` 映射 |
| `evaluate_formulas` / `evaluate_text_formulas` | `bool` / `true` | 对缓存缺失/泄漏为表达式的公式安全求值补全 |
| `with_meta` / `include_styles` | `bool` / `false` | 解析样式、批注、超链接、条件格式、数据验证等元数据 |
| `date_format` | `string` / `Y-m-d H:i:s` | 日期序列号格式化模板 |
| `big_number_as_string` | `bool` / `true` | 超长整数/超精度小数/前导零编号保真为字符串 |
| `normalize_float` | `bool` / `false` | 按 Excel 15 位有效数字消除浮点二进制尾差 |
| `include_image_data` | `bool` / `true` | 图片清单是否携带二进制 `data` |
| `image_path` / `image_namer` / `replace_image_value` | 见结构化导入 | 单元格图片 0444 落盘与路径回填 |
| `attachment_path` / `attachment_binary` / `attachments` | `string\|null` / `bool` / `bool` | 附件落盘、携二进制与 opt-in 解析 |
| `security` | `Security\|array\|null` / `null` | 安全校验器实例或选项 |
| `max_source_size` / `max_uncompressed_size` / `max_compression_ratio` / `max_entries` / `max_xml_size` / `max_image_size` / `max_images` | 见安全文档 | ZIP 炸弹与资源上限 |
| `reject_macros` / `reject_embedded` / `reject_external_links` / `reject_dangerous_formulas` / `reject_external_formulas` | 见安全文档 | 安全拒绝策略 |

### 5.3 单表结果结构

| 键 | 内容 |
|---|---|
| `name` / `index` / `target` | 工作表名、序号、内部部件路径 |
| `rows` | 0 起始稠密二维数组，空单元格为 `null` |
| `formulas` | `['C2' => 'C2-D2']` 公式原文映射 |
| `formula_cells` | `['C2' => ['formula'=>'C2-D2','value'=>3886.3]]` |
| `images` | 图片清单：`ref`/`row`/`col`/`source`/`media`/`extension`/`mime`/`size`/`path`/`filename` |
| `merges` | 合并区域列表 |
| `max_row` / `max_col` | 1 起始最大行列号 |
| `hyperlinks` / `comments` / `validations` / `conditional_formats` / `row_heights` / `col_widths` / `hidden_rows` / `hidden_cols` / `tab_color` / `protected` / `print_titles` / `print_area` / `page_orientation` / `fit_to_width` | `with_meta`/`include_styles` 开启时的单元格与工作表元数据 |
| `dangerous_formulas` | 中危外带公式告警（如有） |

### 5.4 结构化二维数组 `Structured`

```php
use zxf\Utils\Office\Excel\Excel;

$named = Excel::structured('/data/体测报告.xlsx', [
    'image_path' => '/data/file_path',
    'image_namer' => fn ($sheet, $row, $col, $letter, $ext) => '1.'.$ext,
    'image_url_prefix' => 'file_path',
    'columns' => [
        [1 => 'index', 2 => 'name', 3 => 'avatar', 4 => 'gender', 5 => 'age',
         6 => 'height', 7 => 'body_weight', 8 => 'vital_capacity', 9 => 'result'],
        [1 => 'item', 2 => 'value'],
    ],
]);
// $named['sheet1']['rows']['row_3']['avatar'] === 'file_path/1.png'
```

`Structured::fromFile()` / `Structured::format()` 选项：`columns`（按顺序列表，或 `'sheet1'`/`'sheet_1'`/工作表标题作键；内层 1 起始列序号或列字母）、`image_path`、`image_namer`、`image_url_prefix`、`sheet_prefix`（默认 `'sheet'`）、`row_prefix`（默认 `'row_'`）、`title_key`（默认 `'title'`）、`skip_empty_rows`、`keep_null_cells`、`cell_key_mode`（`auto`/`coord`/`name`）。

---

## 六、CSV 单元格 `Csv`

| 方法 | 说明 |
|---|---|
| `Csv::read(string $filePath, array $options = []): array` | 解析为整表结构（含 `rows`、`sheet_name` 等） |
| `Csv::rows(string $filePath, array $options = []): array` | 仅返回二维行数组 |
| `Csv::iterate(string $filePath, array $options = []): Generator` | 逐行生成器 |
| `Csv::binary(array $rows, array $options = []): string` | 内存生成 CSV 二进制（零临时文件） |
| `Csv::write(string $filePath, array $rows, array $options = []): int` | 写入 CSV 文件 |

单元格规则：RFC 4180 引号字段、AUTO 编码多行采样识别、NUL 与控制字符清洗、公式注入防护、超长数字字符串保真、空值保持 `null`（生成端为空串）；读取选项含 `delimiter` / `encoding` / `header` / `max_rows` / `max_field_length` / `max_grid_cells` / `sheet_name`。

---

## 七、数值、空数据与边界处理规则

1. 空值 / `null` / 纯空白：导入返回 `null`，**绝不误判为 0**；导出按空单元格跳过。
2. 64 位整数范围内返回 `int`；`9007199254740993`、`62220212345678901234`、`0013800123456789` 等超长数字与超精度小数、前导零编号默认保留原始精确字符串（`big_number_as_string = true`）。
3. 浮点公式结果按 Excel 15 位有效数字归一化（`0.1+0.2 → 0.3`、`792.5000000000002 → 792.5`）。
4. `NAN` / `INF` 写为 `#NUM!` 错误单元格，绝不产生非法 XML 数值。
5. 日期对象按 Excel 1900 系统序列号写出，越出 `1900-01-01..9999-12-31` 降级为文本。
6. 所有写入文本经 `OfficeUtil::escapeXml()` 清洗控制字符、非法 UTF-8 与 XML 1.0 非字符；所有枚举属性（对齐、边框、错误码、下划线）均按白名单校验，杜绝属性注入。

---

## 八、完整综合示例

```php
use zxf\Utils\Office\Excel\Export;
use zxf\Utils\Office\Excel\Style;

$path = Export::make()->setCalcMode('auto', true)
    ->addSheet('结算单', [
        ['结算单标题', null, null, null],
        ['项目', '金额', '税率', '含税金额'],
        ['云服务', 8420.50, 0.06, '=B3*(1+C3)'],
        ['企业软件', 5190.20, 0.06, '=B4*(1+C4)'],
        ['合计', '=SUM(B3:B4)', '', '=SUM(D3:D4)'],
    ], [
        'formulas' => true,
        'merges' => ['A1:D1'],
        'styles' => [
            'A1:D1' => Style::title(),
            'A2:D2' => Style::header(),
            'B3:B5' => Style::currency(),
            'C3:C4' => Style::percent(),
            'D3:D5' => Style::accounting(),
            'A5:D5' => Style::total(),
            'A3' => ['bold' => true, 'border' => true, 'align' => 'left'],
        ],
        'rich_text' => [
            'A1' => [
                ['text' => '2026 年度 ', 'bold' => true, 'color' => 'FFFFFF'],
                ['text' => '结算单', 'bold' => true, 'size' => 16, 'color' => 'FFE699'],
            ],
        ],
        'comments' => [
            'C3' => ['text' => '税率按增值税一般纳税人 6% 计提', 'author' => '财务', 'width' => 220, 'height' => 80],
        ],
        'hyperlinks' => ['A2' => 'https://example.com/contract'],
        'data_validations' => [['range' => 'C3:C4', 'type' => 'decimal', 'operator' => 'between', 'formula1' => '0', 'formula2' => '1']],
        'conditional_formats' => [['range' => 'D3:D5', 'type' => 'cellIs', 'operator' => 'greaterThan', 'formula' => ['10000'], 'dxf' => ['font' => ['bold' => true, 'color' => 'FFC00000']]]],
        'freeze' => 'A3',
        'autofilter' => 'A2:D4',
        'row_heights' => [1 => 32, 2 => 24],
        'widths' => ['A' => 18, 'B' => 16, 'C' => 12, 'D' => 18],
    ])
    ->save('/tmp/结算单.xlsx');
```
