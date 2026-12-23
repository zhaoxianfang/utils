# Word / WPS / Office 文档读写类库

纯 PHP 实现的 `.docx`（OOXML / WordprocessingML）读写工具，**同一套 API 同时兼容
Microsoft Office Word 与 WPS 文字**双厂商产物——所有结构差异均以两份真实样本
（Office 版与 WPS 版各一份综合文档）逐字节对照实证，不做猜测式兼容。

- 命名空间：`zxf\Utils\Office\Word`
- 依赖：PHP 8.2+（兼容至 8.6）、ext-dom、ext-mbstring；**写出零临时文件、无需 ext-zip**（纯内存 `ZipWriter` 打包）
- 零第三方依赖，不依赖 Laravel / ThinkPHP 等任何框架
- 无临时文件直出下载：`Word::download()` / `Word::response()` / `Export::download()` 直接由数组数据在内存中生成 docx 并输出浏览器，不在服务器产生任何中间文件
- 落盘安全：`zxf\Utils\Office\FileGuard` 写盘自动 0444 只读 + 系统目录写保护 + 磁盘预算 + FileCleaner 自动清理（见「落盘文件安全」小节）
- 类型判定：`zxf\Utils\Office\Detector` 共享检测器（`Word::isWord()` 结构级，见下文）

## 超级详细文档（docs/）

> 每个参数、功能、配置项、返回字段均已全量枚举，并附分层可运行示例：

| 文档 | 内容 |
|---|---|
| [`docs/00-quick-navigation.md`](docs/00-quick-navigation.md) | 模块定位、5 分钟上手、文档索引 |
| [`docs/01-architecture-and-structure.md`](docs/01-architecture-and-structure.md) | 文件职责、类关系、共享基础设施、Word/Excel 独立性 |
| [`docs/02-quick-start-and-frameworks.md`](docs/02-quick-start-and-frameworks.md) | 原生 PHP / Laravel / ThinkPHP / Symfony / Yii / CLI |
| [`docs/03-methods-and-api.md`](docs/03-methods-and-api.md) | 全部 92 个公开方法签名、参数表与返回值（含共享 ZipWriter） |
| [`docs/04-export-options.md`](docs/04-export-options.md) | 导出选项、块类型、样式字段、枚举值全量字典 |
| [`docs/05-import-options-and-result.md`](docs/05-import-options-and-result.md) | 读取选项、安全选项、返回结构全字段 |
| [`docs/06-security-and-performance.md`](docs/06-security-and-performance.md) | 防注入/防伪装/0444 只读/自动清理/内存与磁盘保护 |
| [`docs/07-complete-examples.md`](docs/07-complete-examples.md) | 覆盖全部功能的分层示例 |

## 类库结构

| 文件 | 角色 | 说明 |
| --- | --- | --- |
| `Word.php` | 统一门面 | 一行式 `read/text/tables/meta/images/write/binary/download/response/builder/reader/canRead/isWord/inspect/vendor` |
| `Import.php` | 读取器 | 结构化解析：文本/样式/表格/图片/链接/书签/页眉页脚/页面设置/文档属性 |
| `Export.php` | 写入器 | 块驱动导出：标题/段落/runs 富文本/图片/表格/列表/目录域/页码域/分栏等 |
| `Style.php` | 样式构建 | rPr / pPr / 边框 / 内建样式表 XML（含 OOXML 元素顺序合规） |
| `Security.php` | 安全层 | XXE / ZIP 炸弹 / 宏 / ActiveX / 嵌入对象 / DDE 危险域 / 路径穿越 / NUL / magic 白名单 |
| `Utils.php` | 单位与工具 | 缇/EMU/半磅/厘米换算、颜色归一、XML 转义、纸型表 |
| `Response.php` | 响应适配 | Laravel / ThinkPHP 探测降级 + CLI 自动落盘 |
| `Exception/*` | 异常体系 | `WordException` 基类与 4 个子类 |

## 目录

- [设计原则](#设计原则)
- [快速开始（统一门面）](#快速开始统一门面)
- [Import 读取](#import-读取)
- [Export 导出](#export-导出)
- [双厂商差异实证与兼容策略](#双厂商差异实证与兼容策略)
- [文件类型判定](#文件类型判定v12-新增)
- [Security 安全校验](#security-安全校验)
- [性能与内存](#性能与内存)
- [异常体系](#异常体系)
- [完整示例与已知限制](#完整示例与已知限制)

## 设计原则

1. **块驱动导出**：文档 = `page/properties/header/footer` 设置 + 有序块数组
   （heading / paragraph / image / table / list / page_break / rule / toc / bookmark），
   链式与数组两种写法等价（`addXxx()` 与 `addBlock(['type'=>…])`）。
2. **结构化导入**：`parse()` 一次返回全量结构；低内存场景用 `meta()` 或
   `['images'=>false]` 等选项裁剪。
3. **实事求是**：所有解析分支均以真实 Office / WPS 样本验证；rels 属性大小写
   （`Type`/`Id`）、部件级关系（headerN.xml.rels 独立 rId 编号）、无命名空间属性
   （`wp:extent` 的 `cx/cy`）等细节全部按 OPC 规范与厂商实测行为处理。
4. **安全默认**：拒绝即默认。宏、ActiveX、嵌入对象、危险扩展名条目、XXE、
   路径穿越、ZIP 炸弹在 `Security::open()` 阶段全部拦截；放行必须显式传参。
5. **框架无关**：Response 探测 Laravel/ThinkPHP，探测失败降级为值对象；
   CLI 环境 `download()` 自动落盘。

## 快速开始（统一门面）

```php
use zxf\Utils\Office\Word\Word;

// 一行式导出
Word::write('/tmp/report.docx', [
    ['type' => 'heading', 'text' => '季度报告', 'level' => 1],
    ['type' => 'paragraph', 'text' => "本季度营收增长 18.4%。"],
    ['type' => 'table', 'rows' => [['指标', '数值'], ['营收', '1,480 万']], 'header' => true],
    ['type' => 'image', 'path' => '/path/logo.png', 'width' => '4cm', 'align' => 'center'],
], [
    'page' => ['size' => 'A4', 'margins' => ['top' => '2.5cm']],
    'properties' => ['title' => '季度报告', 'creator' => 'zxf'],
    'header' => ['text' => '机密'],
    'footer' => ['page_number' => 'X/Y'],
]);

// 一行式读取
$data = Word::read('/tmp/report.docx');            // 结构化全量
$text = Word::text('/tmp/report.docx');            // 全文纯文本
$rows = Word::tables('/tmp/report.docx');          // 首表行数组
$meta = Word::meta('/tmp/report.docx');            // 低内存元数据
$images = Word::images('/tmp/report.docx', '/tmp/out'); // 图片落盘

// 构建下载响应对象（对齐 Excel::download：返回对象、不主动 send；
// Laravel 控制器直接 return，原生 PHP 自行 ->send()，CLI 下 send() 自动落盘）
Word::download('报告.docx', $blocks, $options)->send();

// 结构级类型判定（不信任扩展名，零解压）：详见「文件类型判定」小节
Word::isWord('/tmp/upload.bin');   // true / false
Word::inspect('/tmp/upload.bin');  // ['kind' => 'docx'|'docm'|'xlsx'|… 完整报告]
```

## Import 读取

### 选项

```php
Import::read($path, [
    'images'        => true,   // 解析图片清单（false 跳过，提速）
    'binary'        => false,  // 图片随结果携带二进制
    'save_images'   => '/tmp/out',           // 图片落盘目录
    'save_image_name' => fn($part,$i,$info) => "img{$i}.png", // 落盘命名回调
    'include_hidden' => false, // 是否输出 w:vanish 隐藏文字
    'comments'      => false,  // 是否提取批注（顶层 comments + 段落级 comments 挂接）
    'max_chars'     => 0,      // 全文字符上限（0=不限）
    // ↓ 安全贯通键（见 Security）
    'reject_macros' => false,  // 显式放行 .docm 宏文档（仅解析、绝不执行）
    'reject_embedded' => true,
    'reject_dde_fields' => true, // DDE/DDEAUTO/INCLUDETEXT 等危险域默认拒绝
    'max_entries'   => 10000,
]);
```

### 返回结构

```
[
  'title'      => str,            // docProps/core.xml <dc:title>
  'generator'  => str,            // app.xml <Application> 原文
  'vendor'     => 'office'|'wps'|'unknown',
  'sections'   => [ ['type'=>'p'|'tbl'|…], … ],   // body 直接子级序列
  'text'       => str,            // 全文（段落 \n 分隔；软回车 \n、分页符 \f、分栏符 \v；文本框文字并入段落）
  'paragraphs' => [ ['type'=>'paragraph','text'=>…,'style'=>[…],'runs'=>[…]], … ],
  'tables'     => [ ['rows'=>[[cell,…],…],'header'=>bool], … ],
      // cell = ['text'=>…, 'colspan'=>int?, 'rowspan'=>int?, 'bg'=>…, 'align'=>…]
  'images'     => [ [
      'part'=>'word/media/image1.png', 'host_part'=>'word/document.xml',
      'relation'=>'rId9', 'name'=>…, 'alt'=>…,
      'width_emu'=>…, 'height_emu'=>…, 'width_px'=>…, 'height_px'=>…,
      'mode'=>'inline'|'anchor', 'format'=>'png'|'jpg'|'gif'|'bmp'|'webp',
      'anchor'=>['type'=>'paragraph','index'=>5,'run'=>1]
         | ['type'=>'header'|'footer','part'=>…] ,
      'binary'=>…(仅 options.binary), 'saved_path'=>…(仅 options.save_images) ], … ],
  'hyperlinks' => [ ['text'=>…,'url'=>…|null,'anchor'=>…|null], … ],
  'bookmarks'  => [ ['name'=>…,'id'=>int], … ],
  'headings'   => [ ['level'=>1..6,'text'=>…], … ],
  'page'       => ['size'=>'A4','orientation'=>'portrait','width_twips'=>…,'height_twips'=>…,
                   'margins'=>[top/right/bottom/left/header/footer/gutter 缇],
                   'columns'=>int, 'doc_grid'=>['type'=>…,'line_pitch'=>…],
                   // 扩展键（存在才输出）：start_page / number_format / title_page /
                   // section_type / column_space],
  'page_sections' => [ …按文档顺序每节一条（各分节符 sectPr + body 末节），结构同 page，
                       另带 'header_refs'=>['default'=>'word/header1.xml','first'=>…,'even'=>…]、
                       'footer_refs'=>[…同构…] ],
  'headers'    => [ ['part'=>'word/header1.xml','type'=>'default'|'first'|'even','text'=>…,'runs'=>[…],
                     'images'=>[…同 images…],'links'=>[…同 hyperlinks…]], … ],
  'footers'    => [ … ],
  'comments'   => [ id => ['author'=>…,'initials'=>…,'date'=>…,'text'=>…] ],  // 仅 options.comments=true
                    // 段落级同步挂接：paragraphs[].comments = [{id,author,date,text}, …]
  'properties' => [ title/creator/subject/description/keywords/category/… ],
  'stats'      => [ paragraphs/tables/images/chars/size ],
]
```

其他快捷入口：

```php
Import::text($path, $options);              // 全文
Import::tables($path, all: false, $options);// 首表行数组 / 全部结构体
Import::meta($path, $options);              // 低内存：title/generator/vendor/properties/stats.size
$reader = new Import($path, new Security([...]));  // 对象式 + 自定义安全
$reader->parse($options); $reader->close();
```

### 隐藏文字与不可见内容

`w:vanish` 标记的文字默认不计入 `text` 与 `paragraphs[].text`，
`paragraphs[].runs[].style.hidden = true` 始终可见；需要包含时传
`['include_hidden' => true]`。

## Export 导出

### 快捷与链式

```php
Export::write($path, $blocks, $options);       // 一步落盘，返回写入字节数
Export::binaryFromArray($blocks, $options);    // 只出二进制
$export = (new Export())->addHeading('标题', 1)->addParagraph('正文…');
$export->save($path); $export->binary(); $export->download('x.docx');
```

`$options`：`page`（size/orientation/margins/columns/column_space/start_page）、`properties`、
`base_style`、`header`、`footer`、`header_first`、`header_even`、`footer_first`、`footer_even`、
`limits`（max_blocks/max_images/max_bytes）。

### 块类型全表

| type | 关键字段 | 说明 |
| --- | --- | --- |
| `heading` | text, level(1-6), runs?, 段落/字符样式键 | 内建 Heading 样式 + 显式格式双保险 |
| `paragraph` | text \| runs, bookmark?, comment?, 段落/字符样式键 | runs 混排文本/链接/图片/br/tab/page_break/column_break；`comment` 内联批注 |
| `image` | path \| data, width?, height?, mode(inline/anchor), align, alt, offset_x, offset_y, behind | 只给一维按原图等比；anchor 为浮动 |
| `table` | rows, header, widths, borders(false=无), cell_borders, align, header_bg/header_color/header_bold, zebra, font_size, autofit, row_heights, cant_split, valign | 单元格支持 colspan/rowspan/bg/align/valign/bold/color |
| `list` | items(string[] 或 ['text'=>…,'level'=>0-8,样式]), ordered, start | numbering.xml 内建 9 级列表 |
| `page_break` | — | `w:br type="page"` |
| `section_break` | page（size/orientation/margins/columns/column_space/start_page/type） | addSectionBreak()：分节符段落，页设置冻结于块内 |
| `comment` | text, author, initials, date | addComment()：批注锚点段落（comments.xml + 区间标记） |
| `rule` | color, size(1/8 磅) | 段落底边框实现（跨厂商最稳） |
| `toc` | title, depth(1-9) | TOC 域包在段落内；settings 自动写 updateFields |
| `bookmark` | name | 空段落书签锚点，配合 run `anchor` 跳转 |

### run 样式键（rPr）

`font` / `font_east_asia` / `font_ascii` / `font_hAnsi`、
`size`（磅，内部转半磅）或 `font_size`、`color`（命名色 red/blue…见 `Style::COLORS`、
`#abc`、`AABBCC`、`auto`）、`bold` / `italic` / `strike` / `double_strike` / `caps` /
`small_caps` / `shadow` / `emboss` / `outline_text`、`underline`（single/double/dotted/wavy…）、
`highlight`（yellow 等 16 色）、`vert_align`（superscript/subscript）、
`spacing`（字距，缇或带单位）、`w`（缩放%）、`kern`、`position`、`rtl`。

### 段落样式键（pPr）

`align`（left/center/right/justify/distribute）、`line_multiple`（1.5 = 1.5 倍行距）、
`line_exact`（固定行距磅值）、`line_at_least`、`space_before` / `space_after`（磅）、
`indent_left` / `indent_right`（缇或带单位）、`indent_first` / `indent_hanging`（缇）、
`indent_first_chars` / `indent_hanging_chars`（字符数 ×100，**中文排版推荐**）、
`borders`（top/bottom/left/right，`false` 关闭默认边框）、`shading`（['fill'=>…]）、
`keep_with_next`、`keep_lines`、`page_break_before`、`widow_control`、`numbering`、
`style`（内建样式 id，如 Heading1）、`outline_level`、`text_direction`。

### 进阶排版：分节 / 首页与奇偶页眉 / 页码起始 / 批注

```php
$export = (new Export())
    ->setPage('A4')
    ->setPageStart(1)                        // 页码起始（sectPr pgNumType start）
    ->setHeader('默认页眉')                   // type=default（奇数页）
    ->setHeader('首页页眉', 'first')          // 首页不同 → 自动写 w:titlePg
    ->setHeader('偶数页眉', 'even')           // 奇偶不同 → settings 写 evenAndOddHeaders
    ->setFooter(['page_number' => 'X/Y']);
$export->addHeading('第一章', 1, ['comment' => ['text' => '待补数据', 'author' => '王主编']]); // 内联批注
$export->addComment('独立批注锚点', ['author' => '李编辑']);   // comments.xml + 区间标记
$export->addSectionBreak([                    // 分节符：冻结当时的页面设置
    'orientation' => 'landscape', 'columns' => 2,
    'start_page'  => 101,                     // 本节页码从 101 起
    'type'        => 'continuous',            // nextPage(默认)/continuous/evenPage/oddPage
]);
$export->addParagraph([['text' => '左栏'], ['type' => 'column_break'], ['text' => '右栏']]);
```

- **分节**：`addSectionBreak()` 生成携带 sectPr 的段落（节内容此前），文档末尾
  body sectPr 为最后一节；回读为 `page_sections`（按文档顺序，含 `header_refs` /
  `footer_refs` 部件映射）。横竖混排、局部双栏、每节独立页码由此实现。
- **首页/奇偶页眉页脚**：first/even 变体各生成独立 `headerN.xml` 部件，sectPr 按
  `w:type` 引用；`titlePg` 与 `evenAndOddHeaders` 全自动写入，无需手工配置。
- **批注**：导出写 `word/comments.xml` 部件（Content_Types / rels 自动注册），
  正文以 `commentRangeStart/End + commentReference` 锚定；读取传
  `Import::read($path, ['comments' => true])`。
- **分栏符**：run `['type' => 'column_break']`（回读 `\v`，与分页符 `\f`、软回车 `\n` 区分）。

### 页码格式 / 文字水印 / 封面页

```php
// 页码格式：pgNumType w:fmt，WPS / Office 均支持
$export->setPageNumberFormat('upperRoman');   // I、II、III…（书刊前置部分）
// 可选：decimal / upperRoman / lowerRoman / upperLetter / lowerLetter /
//       chineseCounting（一二三）/ chineseCountingThousand / chineseLegal /
//       cardinal / ordinal；null 恢复默认。分节级可用
// addSectionBreak(['number_format' => 'decimal', 'start_page' => 1]) 重开。

// 文字水印：页眉 VML 通道（t136 textpath），每页背景对角斜排
$export->setWatermark('机密文件');            // 字符串即文字，全默认样式
$export->setWatermark([                       // 数组精细控制
    'text' => '内部资料 严禁外传',
    'color' => 'C00000',                      // 6 位 RGB（默认 D9D9D9）
    'opacity' => 0.5,                         // 0.05–1（默认 0.6）
    'size' => 90,                             // 磅（默认 90）
    'rotation' => 315,                        // 度（默认 -45° 斜排）
]);

// 封面页：构建期前置居中大标题 + 副标题 + 元信息 + 日期 + 自动分页
$export->setCover([
    'title' => '2026 年度经营分析报告',        // 必填
    'subtitle' => '战略发展部',
    'meta' => ['编制：财务部', '审核：董事会'], // 数组或字符串
    'date' => '2026-12-22',
    'color' => '1F3864',                       // 标题色
    'bottom_lines' => 1,                       // 标题下装饰线 0–3
]);

// 门面一行式等价写法
Word::write('/tmp/报告.docx', $blocks, [
    'cover' => ['title' => '季度报告'],
    'watermark' => '机密',
    'page' => ['number_format' => 'upperRoman', 'start_page' => 1],
    'footer' => ['page_number' => true],
]);
```

- **水印实现**：注入全部页眉部件（default/first/even）的 Word 官方 `v:shapetype
  _x0000_t136` 固定样板 + `v:textpath`，负 z-index 保证衬于文字下方；文本经
  XML/属性双重转义，颜色/透明度/旋转全参数校验，Office 与 WPS 实测渲染一致。
- **封面实现**：构建期在 body 最前插入封面段落序列，不污染 `blocks` 数组，同实例
  多次 `binary()` 字节级幂等；封面计入总页数，如需"正文重开页码"配合
  `footer_first` 空页脚 + 正文节 `start_page` 即可。

### 页眉页脚（定义数组）

```php
->setHeader([
    'text' => '页眉文字',              // 或 runs 混排
    'runs' => [ ['text'=>'标题 '], ['type'=>'image','path'=>…, 'width'=>'1.2cm'],
                ['type'=>'link','text'=>'官网','url'=>'https://…'] ],
    'page_number' => false|'PAGE'|'X/Y',
    'font_size' => 9, 'color' => …, 'align' => 'center',
    'border' => true|false|[自定义],   // 页眉默认下边框；false 关闭；页脚默认无边框
])
->setFooter(['page_number' => 'X/Y']);  // 「第 N 页 / 共 M 页」域
```

页眉/页脚内的图片与链接**关系挂在 `word/_rels/headerN.xml.rels`**（OPC 按部件
组织，各部件 rId 独立编号），导出端 scope 化生成、导入端按宿主部件解析。

### 域与书签

- `addToc()`：TOC 域（自动包段落，Word 打开提示更新，未更新可 F9）；
- `PAGE` / `NUMPAGES` 页码域（页脚 `page_number`）；
- `addBookmark('name')` + run `['type'=>'link','anchor'=>'name','text'=>…]` 文档内跳转；
- 危险协议（javascript:/vbscript:/data: 等）链接在导出期抛 `SecurityViolationException`。

### 上限护栏

`setLimits(maxBlocks, maxImages, maxBytes)`，默认 20000 块 / 200 图 / 100MB。
超限抛 `LimitExceededException`（块数在 add 时即拦截，图片/字节在 binary() 渲染期拦截）。

## 嵌入附件与解析

`addAttachment()` 把白名单文件以 OOXML OLE Package 方式嵌入 `word/embeddings/oleObjectN.bin`，
Word 与 WPS 文字均可双击打开；导出侧自动去重、限制单文件 ≤ 20MB，图标由纯 PHP 生成（无需 GD）。

```php
use zxf\Utils\Office\Word\Export;
use zxf\Utils\Office\Word\Import;

Export::make()
    ->addHeading('合同附件', 1)
    ->addAttachment('/data/合同.pdf')                          // 自动使用原文件名
    ->addAttachment(['path' => '/data/清单.csv', 'name' => '报价清单.csv'])
    ->save('/data/带附件.docx');

// 默认安全策略拒绝嵌入对象；opt-in 显式开启只读解析
$data = Import::read('/data/带附件.docx', [
    'attachments'       => true,
    'attachment_binary' => true,      // 结果携带二进制
    // 'save_attachments' => '/data/extracted', // 或落盘（强制 0444）
]);
foreach ($data['attachments'] as $att) {
    echo $att['name'], ' ', $att['size'], 'B ', $att['prog_id'], "\n";
}
```

- 允许扩展名：`pdf/txt/md/csv/json/xml/log/doc/docx/xls/xlsx/ppt/pptx/png/jpg/jpeg/gif/bmp/webp`；脚本、可执行与压缩包一律拒绝。
- 导入侧 `attachments=true` 会自动放行 `word/embeddings/*`（仍拒绝 activeX 与危险扩展名），仅做只读元数据/二进制提取，绝不执行。
- 同时修复 `stats['size']` 曾返回「文件字节数位数」而非真实字节数的缺陷。

## 双厂商差异实证与兼容策略

以下差异全部来自真实样本（同一内容的 Office 版与 WPS 版 docx）逐字节对照：

| 差异点 | Microsoft Office | WPS 文字 | 类库策略 |
| --- | --- | --- | --- |
| 厂商指纹 | app.xml `<Application>Microsoft Office Word` | `WPS Office_12.1.x` | `Import::read()['vendor']` / `Word::vendor()` 识别 |
| docGrid | `linePitch=360`，无 type | `type="lines" linePitch="312"` | 读取原样入 `page.doc_grid`；导出统一 360（两厂皆可） |
| 关系属性 | `Id/Type/Target` 大写 | 同左 | 导出严格大写；小写属违规（Word 可报损坏） |
| 默认字体 | `w:eastAsia` 显式宋体等 | 常缺省 eastAsia | 读取双取；导出写全四槽位（ascii/hAnsi/eastAsia/cs） |
| 浮动图片 | `wp:anchor` 完整定位 | 同 + 兼容 VML `v:imagedata` | Drawing（inline/anchor）与 VML 双通道解析 |
| 域代码 | `w:fldSimple` 与 fldChar 混用 | 主要 fldChar | 两种域形态均解析 |
| 页眉页脚关系 | headerN.xml.rels | 同左 | 按部件解析 rId，不与主文档混用（撞号回归已修复） |
| 纸型 | A4/Letter 常见 | Letter（Mac 版样本） | 按 `Utils::PAGE_SIZES` 全表反查识别 |

**导出兼容性**：生成的包通过自研严格校验器（zip/XML 良构/Type 大小写/关系闭合/
Content_Types 覆盖/pPr-rPr-tcPr-CT_Inline-settings 顺序）0 问题，python-docx 全部
接受，且已用 Word 与 WPS 实测打开无修复提示。

## 文件类型判定

`Word::isWord()` / `Word::canRead()` 委托共享检测器 `zxf\Utils\Office\Detector`，
**基于内容结构判定，不信任扩展名**，零解压（仅读文件头 16 字节 + ZIP 中央目录），
单次调用内存峰值恒定 KB 级：

```php
use zxf\Utils\Office\Word;
use zxf\Utils\Office\Detector;

Word::isWord('/tmp/upload.bin');        // true：无扩展名但内部有 word/document.xml
Word::isWord('/tmp/sheet.docx');        // false：扩展名 docx 但内部是 xl/workbook.xml
Word::isWord($path, allowMacros: true); // docm 宏文档计入（默认不计）
Word::inspect('/tmp/mystery');          // 完整结构报告（永不抛异常）：
// ['kind' => 'docx',      // docx/docm/xlsx/xlsm/pptx/encrypted/zip/ole/rtf/text/binary/missing/…
//  'components' => ['[Content_Types].xml','word/document.xml'], // 命中的关键部件
//  'size' => 35534, 'extension' => 'docx',
//  'obfuscated' => false, // 命中 foreign magic（PE/ELF/PNG…改名 Office 扩展名）
//  'encrypted' => false,  // EncryptedPackage 部件（受密码保护）
//  'dangerous' => false]  // 可执行载体伪装成 Office 扩展名 → 高危
```

三层判定链：magic bytes（PK / D0CF11E0 / `{\rtf` / PE / ELF / Mach-O）→
ZIP 中央目录条目特征（规范位置 `word/document.xml`，拒绝任意目录同名干扰）→
ZipArchive 回退（CD 偏移篡改 / Zip64）。`canRead()` 与旧版「扩展名 + PK 头」
相比堵住了伪造 PK 头、空 zip、内容-扩展名错配三类绕过。

## Security 安全校验

`Security::open()` 在读包前完成全部校验；`Import::read()` 选项直接贯通安全键。

| 防线 | 默认 | 说明 |
| --- | --- | --- |
| 扩展名 | 仅 .docx/.docm | 旧式二进制 .doc 明确拒绝（无法纯 PHP 解析） |
| 源大小 | 100MB | `max_source_size` |
| 解压总量 | 500MB（逐条目累计） | `max_uncompressed_size` |
| 单条目/压缩比 | 条目 ≤500MB；≥1MB 条目压缩比 ≤200 | `max_compression_ratio`，防 ZIP 炸弹 |
| 条目数 | 10000 | `max_entries`；重复条目（大小写折叠）拒绝 |
| 路径 | 绝对路径/盘符/`../`/反斜杠/NUL 全拒 | 防 zip-slip |
| 宏 | **拒绝** vbaProject.bin | `reject_macros=false` 显式放行（仅解析、绝不执行宏） |
| **DDE 危险域** | **拒绝** DDE / DDEAUTO / INCLUDETEXT / IMPORT / FILTERXML 域指令 | 无宏即可远程执行命令（SensePost/NVISO 实证攻击面）；instrText 拼接防 rsid 拆段绕过，fldSimple 同检；`reject_dde_fields=false` 放行并在结果 `dangerous_fields` 透出告警 |
| 嵌入对象/ActiveX | 拒绝 word/embeddings、word/activeX | `reject_embedded` 控制前者；ActiveX 恒拒 |
| 危险条目扩展名 | php/exe/js/html/svg… 30+ 种拒绝 | 防止解包落盘链被投毒 |
| XXE | 正则拒 DOCTYPE/ENTITY + LIBXML_NONET | 双保险 |
| XML 大小 | 单部件 50MB | `max_xml_size` |
| 图片 | 仅 PNG/JPEG/GIF/BMP/WebP magic 白名单；20MB/张、500 张 | 拒 SVG/WMF/EMF 等主动内容格式 |
| 文件名 | 清洗分隔符/控制字符，危险扩展名改写 .bin | `safeFileName()` |
| 保存路径 | `Export::save()` 仅接受 .docx/.docm，其余（含 .php/.html）安全改写为原名+.docx | 防把导出当任意文件写入原语；`Word::write()` 返回实际落盘路径 |
| **落盘守卫** | `save()`/`saveCli()` 系统关键目录拒绝 + 写后强制 0444 | `zxf\Utils\Office\FileGuard`：可访问不可执行；上传目录用 `FileGuard::protectUploadDir()` 生成 .htaccess 禁脚本执行（详见 Excel README「落盘文件安全」节，两侧共享） |
| NUL 字节 | 路径与条目名含 \0 直接拒 | PHP 8.x ValueError 防御 |

## 性能与内存

实测（本机 PHP 8.5，M 系列 Mac）：

| 场景 | 耗时 | 峰值内存 |
| --- | --- | --- |
| 真实样本全量读取（84 段/8 表/13 图/3927 字） | 13–18ms | < 8MB（不含二进制） |
| meta() 低内存元数据 | ~18ms | < 4MB |
| 2000 块 + 80 表 导出 | ~200ms | < 10MB |
| 1000 段回读 | ~7ms | 低 |

要点：图片头部 16 字节流式探测（`format` 字段零全量解压成本）；`images=false`
跳过媒体；页眉页脚 XML 解析后即释放；媒体字节缓存（同一图片被正文与
页眉/页脚多处引用时仅解压一次，`close()` 统一释放）。

## 异常体系

```
RuntimeException
└── WordException                  // 基类
    ├── InvalidFormatException     // 非 ZIP / 缺主部件 / 伪装包 / 文件不存在
    ├── SecurityViolationException // XXE / 宏 / ActiveX / 路径穿越 / 危险条目 / 危险协议链接
    ├── LimitExceededException     // 大小 / 条目数 / 块数 / 图片数 / 字节 / 字符上限
    └── WriteException             // IO 落盘失败 / 缺失图片文件 / 响应头已发送
InvalidArgumentException             // 非法参数（NUL 路径、未知块类型、缺 type 键等，非 WordException）
```

## 完整示例与已知限制

- 全功能可运行示例见同目录 `examples.php`（`php examples.php` 直接跑，输出到系统临时目录）。
- yoc 项目内网页版综合验证：`Modules/Home/Http/Controllers/Web/TestWordController.php`
  （GET /test-word，132 项断言 + 三个浏览器下载路由）。

### 已知限制

1. 不支持旧式二进制 `.doc`（OOXML 之前的 CFB 格式，纯 PHP 无法可靠解析）。
2. 不渲染/不提取 SmartArt、图表（chart）、公式对象（OMML 仅跳过不报错）；
   这些部件在 `sections` 中可见、文本流中被忽略。
3. 修订（track changes）按接受态取正文（ins 内文字计入、del 不计入）；批注需显式
   传 `comments=true` 提取（默认不解析），批注文字不并入 `text`。
4. 导出图片仅支持文件路径 / 内存二进制（path/data），不从 URL 抓取（避免 SSRF）。
5. 宏文档（.docm）默认拒绝读取；确需读取可信宏文档时显式 `reject_macros=false`，
   且本类库**绝不执行**宏，只解析文档内容。