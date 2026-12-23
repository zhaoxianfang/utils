# 导出选项字典（Word）

## 一、顶层导出 `$options` 全枚举

| 参数键 | 类型 | 默认值 | 含义与取值说明 |
|---|---|---|---|
| `page` | `array` | `A4 纵向` | 页面设置：size/orientation/margins/columns/column_space/start_page/number_format |
| `properties` | `array` | `自动生成` | 核心属性：title/subject/author/keywords/description/category |
| `base_style` | `array` | `Calibri/宋体 10.5pt` | 默认样式：font/font_east_asia/size/color/line_spacing/space_before/space_after |
| `header` | `array|string` | `无` | 默认页眉：文本或含 text/page_number/date/style 的数组 |
| `footer` | `array|string` | `无` | 默认页脚：文本或含 text/page_number/date/style 的数组 |
| `header_first` | `array|string|null` | `null` | 首页不同页眉（需 page.different_first=true） |
| `footer_first` | `array|string|null` | `null` | 首页不同页脚 |
| `header_even` | `array|string|null` | `null` | 偶数页页眉（需 page.even_odd_headers=true） |
| `footer_even` | `array|string|null` | `null` | 偶数页页脚 |
| `number_format` | `string|null` | `null` | 页码格式：decimal/upperRoman/lowerRoman/upperLetter/lowerLetter/chineseCounting 等 |
| `watermark` | `array|string|null` | `null` | VML 文字水印：text/color/opacity/size/rotation |
| `cover` | `array|null` | `null` | 封面页：title/subtitle/meta/date/color/bottom_lines |
| `limits` | `array` | `默认上限` | 导出限额：max_blocks/max_images/max_bytes |
| `update_fields` | `bool` | `true` | 是否在 settings.xml 写入打开时更新域 |
| `zoom` | `int` | `100` | 文档默认缩放百分比 |

## 二、读取/安全贯通选项（传入 `Word::read` / `Import::read` 的 `$options`）

| 参数键 | 类型 | 默认值 | 含义与取值说明 |
|---|---|---|---|
| `images` | `bool` | `false` | 是否提取图片清单 |
| `binary` | `bool` | `false` | 是否在图片清单中携带二进制 data 字段 |
| `save_images` | `string|null` | `null` | 图片落盘目录；设置后按 0444 只读保存 |
| `save_image_name` | `callable|null` | `null` | 自定义落盘文件名回调 function($mediaPath,$index,$info):string |
| `include_hidden` | `bool` | `false` | 是否解析隐藏文本（w:vanish） |
| `comments` | `bool` | `false` | 是否提取批注（段落 comments 键 + 顶层 comments） |
| `attachments` | `bool` | `false` | 是否 opt-in 解析嵌入附件（默认安全策略拒绝 embeddings） |
| `attachment_binary` | `bool` | `false` | 是否在附件清单中返回 binary 字段 |
| `save_attachments` | `string|null` | `null` | 附件落盘目录；设置后按 0444 只读保存 |
| `max_chars` | `int` | `0` | 全文字符上限，0 表示不限；超限抛 LimitExceededException |
| `security` | `Security|array|null` | `null` | 自定义安全校验器实例或 Security 构造选项 |

## 三、安全校验选项

| 参数键 | 类型 | 默认值 | 含义与取值说明 |
|---|---|---|---|
| `max_source_size` | `int` | `104857600 (100MB)` | 源文件最大字节数，超限抛 LimitExceededException |
| `max_uncompressed_size` | `int` | `524288000 (500MB)` | 压缩包解压后总字节上限，防 ZIP 炸弹 |
| `max_compression_ratio` | `int` | `200` | 单条目压缩比上限（解压体积≥1MB 时才检查） |
| `max_entries` | `int` | `10000` | 压缩包最大条目数 |
| `max_xml_size` | `int` | `52428800 (50MB)` | 单个 XML 部件最大字节数 |
| `max_image_size` | `int` | `20971520 (20MB)` | 单张图片最大字节数 |
| `max_images` | `int` | `500` | 最多读取图片数量（按包内路径去重） |
| `reject_macros` | `bool` | `true` | 是否拒绝含 vbaProject.bin 的宏文档 |
| `reject_embedded` | `bool` | `true` | 是否拒绝嵌入对象（word/embeddings 或 xl/embeddings） |
| `reject_dde_fields` | `bool` | `true` | 是否拒绝 DDE/DDEAUTO/INCLUDETEXT/IMPORT/FILTERXML 危险域指令 |

## 四、内容块类型与字段全枚举

| 参数键 | 类型 | 默认值 | 含义与取值说明 |
|---|---|---|---|
| `type` | `string` | `必填` | 块类型：heading/paragraph/table/list/image/rule/comment/page_break/section_break/toc/bookmark/attachment |
| `text` | `string` | `''` | 段落或标题文本（自动 XML 转义） |
| `level` | `int` | `1` | 标题级别 1~9，或列表缩进层级 |
| `style` | `array` | `[]` | 段落/文字样式：bold/italic/color/size/font/align/line_spacing/spacing_before/spacing_after/shading/borders/indent |
| `runs` | `array|null` | `null` | 富文本片段数组，每项含 text 与样式键 |
| `rows` | `array` | `[]` | 表格行二维数组（table 块专用） |
| `header` | `bool` | `true` | 表格首行是否作为表头 |
| `widths` | `array|null` | `null` | 表格列宽配置 |
| `path` | `string|null` | `null` | 图片或附件本地路径 |
| `data` | `string|null` | `null` | 图片或附件二进制内容 |
| `name` | `string|null` | `null` | 附件显示名 |
| `prog_id` | `string` | `Package` | OLE 附件 ProgID |
| `url` | `string|null` | `null` | 超链接地址 |
| `bookmark` | `string|null` | `null` | 书签名称 |

### 块类型 `type` 全部可选值

| 值 | 用途 | 关键字段 |
|---|---|---|
| `heading` | 标题（1~9 级） | `text`, `level`, `style` |
| `paragraph` | 普通段落（支持富文本） | `text` 或 `runs`, `style` |
| `table` | 表格 | `rows`, `header`, `widths`, `style` |
| `list` | 有序/无序列表 | `items`, `ordered`, `level` |
| `image` | 图片 | `path` 或 `data`, `width`, `height`, `offset_x`, `offset_y` |
| `rule` | 水平分隔线 | `style` |
| `page_break` | 插入新页面 | 无 |
| `section_break` | 分节符（可换纸张方向/页码格式） | `page`, `number_format`, `start_page` |
| `toc` | 目录域 | `title` |
| `bookmark` | 书签 | `name`, `text` |
| `comment` | 批注 | `text`, `author`, `initials` |
| `attachment` | OLE 嵌入附件 | `path` 或 `data`, `name`, `prog_id` |

## 五、样式字段全枚举（用于 `style` / `base_style` / `runs[]`）

| 字段 | 类型 | 含义 |
|---|---|---|
| `bold` / `italic` / `strike` / `double_strike` / `caps` / `small_caps` / `vanish` / `hidden` | bool | 字形开关 |
| `color` / `shading` | string | 字体色/底纹色（6 位十六进制 RGB，不带 `#`） |
| `size` / `font` / `font_east_asia` | float/string | 字号（磅）、西文字体、中文字体 |
| `underline` / `highlight` / `vert_align` | string | 下划线、突出显示、上下标 |
| `align` / `text_alignment` | string | left/center/right/both/distribute |
| `line_spacing` / `line_multiple` / `line_exact` / `line_at_least` | float | 行距（倍数/固定值/最小值） |
| `spacing_before` / `spacing_after` / `space_before` / `space_after` | int | 段前/段后间距（磅） |
| `indent` / `first_line` / `left_indent` / `right_indent` | int | 缩进（磅） |
| `borders` / `bottom_lines` | array/int | 段落边框与装饰线数量 |
| `keepNext` / `keepNext` / `keepLines` / `cant_split` / `widow_control` | bool | 分页控制 |
| `outline_level` / `pStyle` | int/string | 大纲级别与段落样式名 |
| `rtl` / `suppress_auto_hyphens` / `contextual_spacing` / `mirror_indent` | bool | 双向文字与排版微调 |

## 六、枚举值速查

### 页码格式 `page.number_format` / `number_format`（11 种）

`decimal`（1,2,3）、`upperRoman`（I,II,III）、`lowerRoman`（i,ii,iii）、`upperLetter`（A,B,C）、`lowerLetter`（a,b,c）、`chineseCounting`（一,二,三）、`chineseCountingThousand`（壹,贰,叁）、`chineseLegal`（壹、贰、叁）、`cardinal`（one,two）、`ordinal`（first,second）、`none`（不显示）

### 纸张规格 `page.size`（6 种）

`A3`、`A4`（默认）、`A5`、`B5`、`Letter`、`Legal`、`Tabloid`，也支持 `[宽缇, 高缇]` 数组。

### 页眉页脚 `header` / `footer` 子键

`text`（文本）、`page_number`（`false` / `PAGE` / `NUMPAGES` / `X/Y`）、`date`（是否插入日期）、`style`（文字样式）、`simple`（纯文本模式）。

### 水印 / 封面子键

水印：`text`（必填）、`color`（6 位 RGB）、`opacity`（0.05~1）、`size`（12~400）、`rotation`（默认 315°）。
封面：`title`（必填）、`subtitle`、`meta`（键值对数组）、`date`、`color`、`bottom_lines`（装饰线数）。

## 七、资源上限与文件清理

| 参数键 | 类型 | 默认值 | 含义与取值说明 |
|---|---|---|---|
| `max_blocks` | `int` | `20000` | 最多内容块数 |
| `max_images` | `int` | `200` | 最多图片数 |
| `max_bytes` | `int` | `104857600` | 输出文档最大字节数 |
| `max_attachment_size` | `int` | `20971520` | 单个附件最大字节数（20MB） |

自动清理选项见 `FileCleaner::clean()`：

| 参数键 | 类型 | 默认值 | 含义与取值说明 |
|---|---|---|---|
| `max_age` | `int` | `86400` | 文件保留秒数，0 表示不按时间清理 |
| `max_files` | `int` | `500` | 最多保留文件数，0 不限 |
| `max_bytes` | `int` | `524288000` | 目录最大占用字节数，0 不限 |
| `max_delete` | `int` | `200` | 单次最多删除文件数（硬上限 1000） |
| `extensions` | `array<int,string>` | `[]` | 仅清理指定后缀（不区分大小写），空数组表示全部 |
| `dry_run` | `bool` | `false` | 仅统计不实际删除 |
| `recursive` | `bool` | `false` | 是否递归子目录，默认仅顶层 |

## 八、中文排版与进阶文字样式（`paragraphProperties` / `runProperties`）

所有元素均按 ISO/IEC 29500-4（CT_PPr / CT_RPr）XSD 顺序输出，保证 Word / WPS 双端打开无损坏提示。

### 段落排版扩展键

| 字段 | 类型 | 含义 |
|---|---|---|
| `kinsoku` | bool | 中文避头尾规则（`w:kinsoku`） |
| `word_wrap` | bool | 允许西文在单词中间换行（`w:wordWrap`） |
| `overflow_punct` | bool | 允许标点溢出边界（`w:overflowPunct`） |
| `top_line_punct` | bool | 压缩行首标点（`w:topLinePunct`） |
| `auto_space_de` / `auto_space_dn` | bool | 中英文 / 中数字自动间距（`w:autoSpaceDE` / `w:autoSpaceDN`） |
| `bidi` | bool | 从右到左段落（`w:bidi`） |
| `adjust_right_ind` / `snap_to_grid` | bool | 右缩进调整 / 对齐文档网格 |
| `text_direction` | string | 文字方向：`lrTb` / `tbRl` / `btLr` / `lrTbV` / `tbRlV` / `tbLrV` |
| `suppress_line_numbers` | bool | 隐藏行号（`w:suppressLineNumbers`） |

### 文字样式扩展键

| 字段 | 类型 | 含义 |
|---|---|---|
| `outline` / `outline_text` / `shadow` / `emboss` / `imprint` | bool | 文字轮廓、阴影、浮雕、凹雕 |
| `no_proof` / `snap_to_grid` / `web_hidden` | bool | 拼写检查关闭、网格对齐、网页隐藏 |
| `character_shading` | string\|array | 字符底纹 `['fill'=>'FFF2CC','val'=>'clear']` |
| `character_borders` | array | 字符边框（复用 `buildBorders`） |
| `emphasis` | string | 着重号 `dot` / `circle` / `comma` 等 `w:em` 枚举 |
| `fit_text` | int | 字符缩放适配宽度（缇） |
| `lang` | string\|array | 语言 `['val'=>'zh-CN','east_asia'=>'zh-CN','bidi'=>'']` |
| `east_asian_layout` | array | 中文版式 `['combine'=>'...','vert'=>'...','fit_text'=>'...']` |
| `effect` | string | 文字效果 `w:effect` |

### 页眉页脚扩展能力

`header` / `footer` 除 `text` / `runs` / `page_number` / `align` / `border` 外，新增：

| 字段 | 类型 | 含义 |
|---|---|---|
| `paragraphs` | array | 多段落页眉/页脚，每项为独立段落定义并继承顶层默认样式；仅末段保留默认横线 |
| `date` | bool\|string | 只读 `DATE` 域，`true` 等价 `'Y-m-d'`，字符串按 PHP 日期格式自动映射为 Word `\@` 开关 |
| `file_name` | bool\|string | 只读 `FILENAME` 域（可给缓存显示文本） |
| `page_number` | bool\|string | 新增 `'SECTIONPAGES'`（本节第 X 页 / 共 Y 页），保留 `'PAGE'` / `'X/Y'` / `'PAGES'` |

```php
Word::builder()
    ->setHeader([
        'align' => 'left',
        'paragraphs' => [
            ['text' => '项目技术报告', 'align' => 'left'],
            ['text' => '内部资料', 'align' => 'right', 'date' => 'Y年m月d日', 'file_name' => true],
        ],
    ])
    ->setFooter(['text' => '机密', 'page_number' => 'SECTIONPAGES'])
    ->addParagraph('中文避头尾与标点溢出示例', [
        'kinsoku' => true, 'word_wrap' => false, 'overflow_punct' => false, 'align' => 'both',
    ]);
```
