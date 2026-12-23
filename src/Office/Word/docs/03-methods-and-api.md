# 全部方法与接口（Word）

> 以下清单由源码直接提取，覆盖全部公开方法。每个方法的完整参数类型、可选键与返回值亦见源码方法下方注释。

## Word 门面（静态快捷入口）

文件：`src/Office/Word/Word.php`　|　公开方法数：**16**

### `read()`

```php
public static function read(string $filePath, array $options = []): array
```

> 一行式读取文档（结构化全量结果，见 Import::parse()）

| 参数 | 类型 | 说明 |
|---|---|---|
| `$filePath` | `string` | .docx / .docm 文件路径 |
| `$options` | `array<string,mixed>` | 读取选项（images/binary/save_images/include_hidden/comments 等）， |

### `text()`

```php
public static function text(string $filePath, array $options = []): string
```

> 一行式提取全文纯文本

| 参数 | 类型 | 说明 |
|---|---|---|
| `$filePath` | `string` | 文件路径 |
| `$options` | `array` | 可选配置参数（详见方法说明与 docs/参数字典）；默认 [] |

### `tables()`

```php
public static function tables(string $filePath, bool $all = false, array $options = []): array
```

> 一行式提取表格数据

| 参数 | 类型 | 说明 |
|---|---|---|
| `$all` | `bool` | false 返回首表的行数组；true 返回全部表格 |
| `$filePath` | `string` | 文件路径 |
| `$options` | `array` | 可选配置参数（详见方法说明与 docs/参数字典）；默认 [] |

### `meta()`

```php
public static function meta(string $filePath, array $options = []): array
```

> 一行式读取元数据（低内存：标题/生成器/厂商/页数设置/统计）

| 参数 | 类型 | 说明 |
|---|---|---|
| `$filePath` | `string` | 文件路径 |
| `$options` | `array` | 可选配置参数（详见方法说明与 docs/参数字典）；默认 [] |

### `images()`

```php
public static function images(string $filePath, ?string $saveDirectory = null, bool $wantBinary = false): array
```

> 一行式提取图片清单（可选二进制或落盘目录）

| 参数 | 类型 | 说明 |
|---|---|---|
| `$filePath` | `string` | 文档路径 |
| `$saveDirectory` | `string|null` | 落盘目录；null 时仅在 wantBinary 下携带二进制 |
| `$wantBinary` | `bool` | 是否随结果返回 binary 字段 |

### `write()`

```php
public static function write(string $filePath, array $blocks, array $options = []): string
```

> 块数组一步写出 .docx 文件

| 参数 | 类型 | 说明 |
|---|---|---|
| `$filePath` | `string` | 目标路径（无扩展名自动补 .docx；非 docx/docm 扩展名安全改写为原名 + .docx） |
| `$blocks` | `array<int,array<string,mixed>>` | 内容块（heading/paragraph/image/table/list/section_break/comment…） |
| `$options` | `array<string,mixed>` | page（含 start_page）/properties/base_style/ |

### `binary()`

```php
public static function binary(array $blocks, array $options = []): string
```

> 块数组构建 docx 二进制（不写盘）

| 参数 | 类型 | 说明 |
|---|---|---|
| `$blocks` | `array<int,array<string,mixed>>` | 见方法说明 |
| `$options` | `array<string,mixed>` | 见方法说明 |

### `download()`

```php
public static function download(string $fileName, array $blocks, array $options = []): object
```

> 构建下载响应对象（attachment），交由调用方/框架发送

| 参数 | 类型 | 说明 |
|---|---|---|
| `$blocks` | `array<int,array<string,mixed>>` | 见方法说明 |
| `$options` | `array<string,mixed>` | 见方法说明 |
| `$fileName` | `string` | 文件名 |

### `response()`

```php
public static function response(string $fileName, array $blocks, array $options = [], bool $inline = false): object
```

> 构建下载响应对象（自动适配 Laravel / ThinkPHP / 原生 PHP）

| 参数 | 类型 | 说明 |
|---|---|---|
| `$blocks` | `array<int,array<string,mixed>>` | 见方法说明 |
| `$options` | `array<string,mixed>` | 见方法说明 |
| `$fileName` | `string` | 文件名 |
| `$inline` | `bool` | 是否内联预览；默认 false |

### `builder()`

```php
public static function builder(): Export
```

> 获取链式导出构建器

无参数。

### `official()`

```php
public static function official(array $config = []): OfficialDocument
```

> 获取公文 / 表单模板高层生成器（红头文件、通知书、汇报表、内容填空模板等）

| 参数 | 类型 | 说明 |
|---|---|---|
| `$config` | `array` | 页面 / 页码 / 水印 / 属性等全局配置，默认 `[]` |

### `reader()`

```php
public static function reader(string $filePath, ?Security $security = null): Import
```

> 获取导入器实例（可复用同一打开的包做多次查询）

| 参数 | 类型 | 说明 |
|---|---|---|
| `$filePath` | `string` | 文件路径 |
| `$security` | `?Security` | 安全校验器实例；默认 null |

### `canRead()`

```php
public static function canRead(string $filePath, bool $allowMacros = false): bool
```

> 快速判断文件是否 docx/docm 包（结构级检测，委托 Detector，防扩展名与 PK 头伪造）

| 参数 | 类型 | 说明 |
|---|---|---|
| `$filePath` | `string` | 待判定文件路径 |
| `$allowMacros` | `bool` | 是否把宏文档（docm）也视为可读 |

### `isWord()`

```php
public static function isWord(string $filePath, bool $allowMacros = false): bool
```

> 判断文件是否为「文档」（WordprocessingML 包：docx；docm 宏文档需显式放行）

| 参数 | 类型 | 说明 |
|---|---|---|
| `$filePath` | `string` | 待判定文件路径 |
| `$allowMacros` | `bool` | 是否把宏文档（docm）计入 |

### `inspect()`

```php
public static function inspect(string $filePath, array $options = []): array
```

> 结构级文件类型检测（透传 Detector::detect，永不抛异常）

| 参数 | 类型 | 说明 |
|---|---|---|
| `$filePath` | `string` | 文件路径 |
| `$options` | `array` | 可选配置参数（详见方法说明与 docs/参数字典）；默认 [] |

### `vendor()`

```php
public static function vendor(string $filePath): string
```

> 识别文档厂商：'office' | 'wps' | 'unknown'（读取失败返回 unknown，低内存）

| 参数 | 类型 | 说明 |
|---|---|---|
| `$filePath` | `string` | 文件路径 |

## Export 构建器

文件：`src/Office/Word/Export.php`　|　公开方法数：**38**

### `setPage()`

```php
public function setPage(string|array $size = 'A4', string $orientation = 'portrait', array $margins = [], int $columns = 1, string|int $column_space = 720): static
```

> 页面设置

| 参数 | 类型 | 说明 |
|---|---|---|
| `$size` | `string|array{0:int,1:int}` | 纸张名（A4/A3/A5/Letter…）或 [缇宽,缇高] |
| `$orientation` | `string` | portrait / landscape |
| `$margins` | `array<string,mixed>` | top/right/bottom/left/header/footer/gutter，数字按缇，支持 '2cm'/'12pt' |
| `$columns` | `int` | 分栏数（>=2 生效） |
| `$column_space` | `string|int` | 栏间距（缇或带单位） |

### `setZoom()`

```php
public function setZoom(int $percent): static
```

> 文档默认缩放比例（10..400，对应 `word/settings.xml` 的 `w:zoom`）

### `setUpdateFields()`

```php
public function setUpdateFields(bool $update): static
```

> 打开文档时提示更新域（目录、页码等）

### `setPageBorders()`

```php
public function setPageBorders(array $borders): static
```

> 页面边框（top/left/bottom/right，见 `Style::buildBorders()`）

### `setPageVerticalAlign()`

```php
public function setPageVerticalAlign(string $align): static
```

> 页面垂直对齐（top / center / bottom）

### `setProperties()`

```php
public function setProperties(array $properties): static
```

> 文档属性（core.xml / app.xml）

| 参数 | 类型 | 说明 |
|---|---|---|
| `$properties` | `array<string,mixed>` | title/subject/creator/keywords/description/last_modified_by/category/company/manager/language/created/modified |

### `setBaseStyle()`

```php
public function setBaseStyle(array $style): static
```

> 基础样式：正文字体与字号（未显式指定样式的 run 应用之）

| 参数 | 类型 | 说明 |
|---|---|---|
| `$style` | `array{font?:string,font_east_asia?:string,size?:float,color?:string}` | 见方法说明 |

### `setHeader()`

```php
public function setHeader(array|string|null $header, string $type = 'default'): static
```

> 设置页眉

| 参数 | 类型 | 说明 |
|---|---|---|
| `$header` | `array<string,mixed>|string|null` | null 取消该类型页眉 |
| `$type` | `string` | default / first / even |

### `setFooter()`

```php
public function setFooter(array|string|null $footer, string $type = 'default'): static
```

> 设置页脚（text 与 page_number 可组合：true/'PAGE' 页码、'X/Y' 第 x 页 共 y 页）

| 参数 | 类型 | 说明 |
|---|---|---|
| `$footer` | `array<string,mixed>|string|null` | null 取消该类型页脚 |
| `$type` | `string` | default / first / even |

### `setLimits()`

```php
public function setLimits(int $maxBlocks = 0, int $maxImages = 0, int $maxBytes = 0): static
```

> 资源上限

| 参数 | 类型 | 说明 |
|---|---|---|
| `$maxBlocks` | `int` | 最大块数（0=保持默认） |
| `$maxImages` | `int` | 最大图片数（0=保持默认） |
| `$maxBytes` | `int` | 输出字节上限（0=保持默认） |

### `addHeading()`

```php
public function addHeading(string $text, int $level = 1, array $style = []): static
```

> 添加标题（1-6 级，套用内建 Heading 样式并写显式格式双保险）

| 参数 | 类型 | 说明 |
|---|---|---|
| `$text` | `string` | 标题文本 |
| `$level` | `int` | 级别 1-6 |
| `$style` | `array<string,mixed>` | 附加段落/字符样式（对齐、颜色、字号等） |

### `addParagraph()`

```php
public function addParagraph(string|array $content, array $options = []): static
```

> 添加段落

| 参数 | 类型 | 说明 |
|---|---|---|
| `$content` | `string|array<int,mixed>` | 文本或 runs 数组 |
| `$options` | `array<string,mixed>` | 段落属性（见 Style::paragraphProperties） |

### `addImage()`

```php
public function addImage(string|array $image, array $options = []): static
```

> 添加图片（独立段落）

| 参数 | 类型 | 说明 |
|---|---|---|
| `$image` | `string|array<string,mixed>` | 图片路径，或 ['path'=>…|'data'=>…, 'width'=>…, 'height'=>…, 'mode'=>'inline'|'anchor', 'align'=>'center', 'alt'=>…, 'behind'=>bool] |
| `$options` | `array<string,mixed>` | 附加段落样式或覆盖 $image 的键 |

### `addAttachment()`

```php
public function addAttachment(string|array $attachment, array $options = []): static
```

> 嵌入安全附件（OOXML OLE Package，Word / WPS 均支持双击打开）

| 参数 | 类型 | 说明 |
|---|---|---|
| `$attachment` | `string|array<string,mixed>` | 文件路径，或 ['path'=>…, 'name'=>…, 'prog_id'=>…] |
| `$options` | `array<string,mixed>` | 附加选项（name/prog_id） |

### `addTable()`

```php
public function addTable(array $rows, array $options = []): static
```

> 添加表格

| 参数 | 类型 | 说明 |
|---|---|---|
| `$rows` | `array<int,array<int,mixed>>` | 见方法说明 |
| `$options` | `array<string,mixed>` | 见方法说明 |

### `addList()`

```php
public function addList(array $items, array $options = []): static
```

> 添加列表（有序/无序）

| 参数 | 类型 | 说明 |
|---|---|---|
| `$items` | `array<int,string|array<string,mixed>>` | 字符串或 ['text'=>…, 'level'=>0-8, 样式键…] |
| `$options` | `array<string,mixed>` | ['ordered'=>bool, 段落/字符样式…] |

### `addPageBreak()`

```php
public function addPageBreak(): static
```

> 添加分页符

无参数。

### `addSectionBreak()`

```php
public function addSectionBreak(array $override = []): static
```

> 添加分节符：冻结当前（或覆盖后的）页面设置，之前的内容归入该节

| 参数 | 类型 | 说明 |
|---|---|---|
| `$override` | `array<string,mixed>` | 本节页面设置覆盖：size/orientation/margins/columns/column_space/start_page/type |

### `setPageStart()`

```php
public function setPageStart(?int $start): static
```

> 页码起始值（本文档第一节从第几页开始计数；null 恢复默认 1）

| 参数 | 类型 | 说明 |
|---|---|---|
| `$start` | `?int` | 起始值 |

### `setPageNumberFormat()`

```php
public function setPageNumberFormat(?string $format): static
```

> 页码数字格式

| 参数 | 类型 | 说明 |
|---|---|---|
| `$format` | `string|null` | decimal（默认）/ upperRoman / lowerRoman / |

### `setWatermark()`

```php
public function setWatermark(array|string|null $watermark): static
```

> 文字水印：全文每页背景对角斜排文字，页眉 VML 通道实现

| 参数 | 类型 | 说明 |
|---|---|---|
| `$watermark` | `array<string,mixed>|string|null` | 字符串即水印文字；数组支持 |

### `setCover()`

```php
public function setCover(array $cover): static
```

> 封面页：构建期在文档最前插入居中大标题 + 副标题 + 元信息 + 分页

| 参数 | 类型 | 说明 |
|---|---|---|
| `$cover` | `array<string,mixed>` | title（必填）/ subtitle / meta（多行数组或字符串）/ |

### `addComment()`

```php
public function addComment(string $text, array $options = []): static
```

> 添加批注锚点（独立空段落承载，Word / WPS 审阅面板可见）

| 参数 | 类型 | 说明 |
|---|---|---|
| `$text` | `string` | 批注内容 |
| `$options` | `array<string,mixed>` | author（默认 'zxf\\Utils'）/ initials / date（ISO8601，默认当前 UTC） |

### `addHorizontalRule()`

```php
public function addHorizontalRule(array $style = []): static
```

> 添加水平分隔线（段落底边框实现，跨厂商兼容）

| 参数 | 类型 | 说明 |
|---|---|---|
| `$style` | `array<string,mixed>` | ['color'=>…, 'size'=>1-24（1/8 磅）] |

### `addQuote()`

```php
public function addQuote(string $text, array $options = []): static
```

> 添加引用段落（左缩进 + 灰色左竖线 + 斜体灰字）

| 参数 | 类型 | 说明 |
|---|---|---|
| `$text` | `string` | 见方法说明 |
| `$options` | `array<string,mixed>` | 附加段落/字符样式 |

### `addToc()`

```php
public function addToc(array $options = []): static
```

> 添加目录域（TOC）

| 参数 | 类型 | 说明 |
|---|---|---|
| `$options` | `array<string,mixed>` | ['title'=>'目录', 'depth'=>1-9] |

### `addBookmark()`

```php
public function addBookmark(string $name): static
```

> 添加内部书签锚点（空段落实现，不影响视觉），配合 run 的 anchor 链接跳转

| 参数 | 类型 | 说明 |
|---|---|---|
| `$name` | `string` | 书签名（字母数字下划线，勿以数字开头） |

### `addBlock()`

```php
public function addBlock(array $block): static
```

> 通用块入口

| 参数 | 类型 | 说明 |
|---|---|---|
| `$block` | `array<string,mixed>` | 必须含 type 键 |

### `binary()`

```php
public function binary(): string
```

> 构建完整 docx 二进制

无参数。

### `save()`

```php
public function save(string $filePath): int
```

> 保存到文件（无扩展名自动补 .docx；仅接受 docx/docm，其余一律改写为 .docx 后缀）

| 参数 | 类型 | 说明 |
|---|---|---|
| `$filePath` | `string` | 目标路径 |

### `savedPath()`

```php
public function savedPath(): ?string
```

> 最近一次 save() 实际写入的文件路径（扩展名安全改写后的最终路径）

无参数。

### `write()`

```php
public static function write(string $filePath, array $blocks, array $options = []): int
```

> 链式入口：块数组一步写出文件

| 参数 | 类型 | 说明 |
|---|---|---|
| `$blocks` | `array<int,array<string,mixed>>` | 块数组（同 addBlock 参数结构） |
| `$options` | `array<string,mixed>` | page（含 start_page）/properties/base_style/header/footer 及 *_first/*_even 变体/limits |
| `$filePath` | `string` | 文件路径 |

### `binaryFromArray()`

```php
public static function binaryFromArray(array $blocks, array $options = []): string
```

> 块数组构建二进制（不写盘）

| 参数 | 类型 | 说明 |
|---|---|---|
| `$blocks` | `array<int,array<string,mixed>>` | 见方法说明 |
| `$options` | `array<string,mixed>` | 见方法说明 |

### `downloadAs()`

```php
public static function downloadAs(string $fileName, array $blocks, array $options = []): void
```

> 一行式无临时文件浏览器下载（纯内存生成 docx 后直接输出；CLI 自动 0444 落盘）

| 参数 | 类型 | 说明 |
|---|---|---|
| `$fileName` | `string` | 下载文件名（建议 .docx 后缀） |
| `$blocks` | `array<int,array<string,mixed>>` | 内容块数组 |
| `$options` | `array<string,mixed>` | 导出选项 |

### `responseFromArray()`

```php
public static function responseFromArray(string $fileName, array $blocks, array $options = [], bool $inline = false): object
```

> 一行式构建无临时文件下载响应对象（Laravel / ThinkPHP 返回框架原生响应）

| 参数 | 类型 | 说明 |
|---|---|---|
| `$fileName` | `string` | 下载文件名 |
| `$blocks` | `array<int,array<string,mixed>>` | 内容块数组 |
| `$options` | `array<string,mixed>` | 导出选项 |
| `$inline` | `bool` | 是否内联预览，默认 false |

### `applyOptions()`

```php
public static function applyOptions(Export $export, array $options): void
```

> 按选项数组配置导出器（供门面与静态入口复用）

| 参数 | 类型 | 说明 |
|---|---|---|
| `$options` | `array<string,mixed>` | 见方法说明 |
| `$export` | `Export` | 参数 export |

### `response()`

```php
public function response(string $fileName = '文档.docx', bool $inline = false): object
```

> 浏览器/框架下载响应对象

| 参数 | 类型 | 说明 |
|---|---|---|
| `$fileName` | `string` | 下载文件名 |
| `$inline` | `bool` | true 预览（inline）、false 下载（attachment） |

### `download()`

```php
public function download(string $fileName = '文档.docx'): void
```

> 直接输出下载（CLI 自动落盘）

| 参数 | 类型 | 说明 |
|---|---|---|
| `$fileName` | `string` | 文件名；默认 '文档.docx' |

## Import 读取器

文件：`src/Office/Word/Import.php`　|　公开方法数：**8**

### `__construct()`

```php
public function __construct(string $filePath, ?Security $security = null): mixed
```

| 参数 | 类型 | 说明 |
|---|---|---|
| `$filePath` | `string` | .docx / .docm 文件路径 |
| `$security` | `Security|null` | 自定义安全配置 |

### `read()`

```php
public static function read(string $filePath, array $options = []): array
```

> 静态快捷读取

| 参数 | 类型 | 说明 |
|---|---|---|
| `$filePath` | `string` | 文件路径 |
| `$options` | `array<string,mixed>` | 见 parse()，并支持 Security 安全键（如 reject_macros） |

### `text()`

```php
public static function text(string $filePath, array $options = []): string
```

> 静态快捷提取全文纯文本

| 参数 | 类型 | 说明 |
|---|---|---|
| `$filePath` | `string` | 文件路径 |
| `$options` | `array` | 可选配置参数（详见方法说明与 docs/参数字典）；默认 [] |

### `tables()`

```php
public static function tables(string $filePath, bool $all = false, array $options = []): array
```

> 静态快捷提取表格数据（首表行数组或全部表格结构）

| 参数 | 类型 | 说明 |
|---|---|---|
| `$filePath` | `string` | 文件路径 |
| `$all` | `bool` | 参数 all；默认 false |
| `$options` | `array` | 可选配置参数（详见方法说明与 docs/参数字典）；默认 [] |

### `meta()`

```php
public static function meta(string $filePath, array $options = []): array
```

> 静态快捷读取元数据（低内存，不全量解析 DOM）

| 参数 | 类型 | 说明 |
|---|---|---|
| `$filePath` | `string` | 文件路径 |
| `$options` | `array` | 可选配置参数（详见方法说明与 docs/参数字典）；默认 [] |

### `close()`

```php
public function close(): void
```

> 释放资源

无参数。

### `parse()`

```php
public function parse(array $options = []): array
```

> 读取完整文档

| 参数 | 类型 | 说明 |
|---|---|---|
| `$options` | `array<string,mixed>` | 见方法说明 |

### `metaInfo()`

```php
public function metaInfo(array $options = []): array
```

> 只读元数据（低内存：不全量持有段落文本，适合大文档快速预览）

| 参数 | 类型 | 说明 |
|---|---|---|
| `$options` | `array<string,mixed>` | ['sections'=>bool 是否返回每节文本摘要] |

## Security 安全校验器

文件：`src/Office/Word/Security.php`　|　公开方法数：**4**

### `__construct()`

```php
public function __construct(array $options = []): mixed
```

> 构造函数

| 参数 | 类型 | 说明 |
|---|---|---|
| `$options` | `array<string,mixed>` | 安全限制配置 |

### `parseXml()`

```php
public function parseXml(string $xml): ?\DOMDocument
```

> 安全解析 XML：在基类 XXE/DTD 校验前追加危险域指令扫描

| 参数 | 类型 | 说明 |
|---|---|---|
| `$xml` | `string` | XML 原文 |

### `dangerousFields()`

```php
public function dangerousFields(): array
```

> 本次读取命中的危险域指令计数（reject_dde_fields=false 时供上层安全报告）

无参数。

### `reset()`

```php
public function reset(): void
```

> 重置本次读取的图片计数与危险域命中记录

无参数。

## Style 样式片段

文件：`src/Office/Word/Style.php`　|　公开方法数：**9**

### `runProperties()`

```php
public static function runProperties(array $style): string
```

> 依据 run 样式数组生成 w:rPr 片段（不含外层标签时无内容返回空串）

| 参数 | 类型 | 说明 |
|---|---|---|
| `$style` | `array<string,mixed>` | 见方法说明 |

### `paragraphProperties()`

```php
public static function paragraphProperties(array $style): string
```

> 依据段落样式数组生成 w:pPr 片段

| 参数 | 类型 | 说明 |
|---|---|---|
| `$style` | `array<string,mixed>` | 见方法说明 |

### `buildBorders()`

```php
public static function buildBorders(array $borders): string
```

> 生成边框子元素序列（供 pBdr / tcBorders / tblBorders 复用）

| 参数 | 类型 | 说明 |
|---|---|---|
| `$borders` | `array<string,mixed>` | 键：top/bottom/left/right/insideH/insideV，值为样式数组或简写 |

### `resolveColor()`

```php
public static function resolveColor(mixed $color): ?string
```

> 解析颜色（命名 / 十六进制 / #），非法返回 null

| 参数 | 类型 | 说明 |
|---|---|---|
| `$color` | `mixed` | 颜色值（6 位十六进制 RGB，不带 #） |

### `resolveAlignment()`

```php
public static function resolveAlignment(mixed $align): ?string
```

> 归一化对齐取值

| 参数 | 类型 | 说明 |
|---|---|---|
| `$align` | `mixed` | 对齐方式 |

### `defaultStylesXml()`

```php
public static function defaultStylesXml(array $options = []): string
```

> 构建默认 word/styles.xml（含正文、标题 1-6、超链接、表格样式基类）

| 参数 | 类型 | 说明 |
|---|---|---|
| `$options` | `array<string,mixed>` | 可含 base_font、base_font_east_asia、base_size（磅） |

### `defaultSettingsXml()`

```php
public static function defaultSettingsXml(array $options = []): string
```

> 构建 word/settings.xml

| 参数 | 类型 | 说明 |
|---|---|---|
| `$options` | `array{update_fields?:bool,zoom?:int,even_odd_headers?:bool}` | update_fields=true 写 w:updateFields（TOC 打开自动更新）； |

### `fontTableXml()`

```php
public static function fontTableXml(array $fontNames): string
```

> 构建 word/fontTable.xml，声明文档所用字体

| 参数 | 类型 | 说明 |
|---|---|---|
| `$fontNames` | `array<int,string>` | 见方法说明 |

### `numberingXml()`

```php
public static function numberingXml(): string
```

> 构建 word/numbering.xml：定义项目符号与十进制编号多级列表

无参数。

## Utils 单位换算

文件：`src/Office/Word/Utils.php`　|　公开方法数：**21**

### `pointsToTwips()`

```php
public static function pointsToTwips(float|int $points): int
```

> 磅转缇（用于页面尺寸、边距、表格列宽、段前段后）

| 参数 | 类型 | 说明 |
|---|---|---|
| `$points` | `float|int` | 磅值 |

### `twipsToPoints()`

```php
public static function twipsToPoints(int|float $twips): float
```

> 缇转磅

| 参数 | 类型 | 说明 |
|---|---|---|
| `$twips` | `int|float` | 缇值 |

### `mmToTwips()`

```php
public static function mmToTwips(float|int $millimeters): int
```

> 毫米转缇

| 参数 | 类型 | 说明 |
|---|---|---|
| `$millimeters` | `float|int` | 毫米值 |

### `cmToTwips()`

```php
public static function cmToTwips(float|int $centimeters): int
```

> 厘米转缇

| 参数 | 类型 | 说明 |
|---|---|---|
| `$centimeters` | `float|int` | 厘米值 |

### `inchToTwips()`

```php
public static function inchToTwips(float|int $inches): int
```

> 英寸转缇

| 参数 | 类型 | 说明 |
|---|---|---|
| `$inches` | `float|int` | 英寸值 |

### `pointsToHalfPoint()`

```php
public static function pointsToHalfPoint(float|int $points): int
```

> 磅转半磅（字号 w:sz）

| 参数 | 类型 | 说明 |
|---|---|---|
| `$points` | `float|int` | 字号磅值 |

### `halfPointToPoints()`

```php
public static function halfPointToPoints(int|float $halfPoints): float
```

> 半磅转磅

| 参数 | 类型 | 说明 |
|---|---|---|
| `$halfPoints` | `int|float` | 半磅值 |

### `pxToEmu()`

```php
public static function pxToEmu(float|int $pixels, int $dpi = self::DEFAULT_DPI): int
```

> 像素转 EMU（默认按 96dpi）

| 参数 | 类型 | 说明 |
|---|---|---|
| `$pixels` | `float|int` | 像素值 |
| `$dpi` | `int` | 目标 DPI |

### `emuToPx()`

```php
public static function emuToPx(int|float $emu, int $dpi = self::DEFAULT_DPI): float
```

> EMU 转像素（默认按 96dpi）

| 参数 | 类型 | 说明 |
|---|---|---|
| `$emu` | `int|float` | EMU 值 |
| `$dpi` | `int` | DPI 分辨率；默认 self::DEFAULT_DPI |

### `cmToEmu()`

```php
public static function cmToEmu(float|int $centimeters): int
```

> 厘米转 EMU

| 参数 | 类型 | 说明 |
|---|---|---|
| `$centimeters` | `float|int` | 厘米值 |

### `mmToEmu()`

```php
public static function mmToEmu(float|int $millimeters): int
```

> 毫米转 EMU

| 参数 | 类型 | 说明 |
|---|---|---|
| `$millimeters` | `float|int` | 毫米值 |

### `inchToEmu()`

```php
public static function inchToEmu(float|int $inches): int
```

> 英寸转 EMU

| 参数 | 类型 | 说明 |
|---|---|---|
| `$inches` | `float|int` | 英寸值 |

### `emuToCm()`

```php
public static function emuToCm(int|float $emu): float
```

> EMU 转厘米

| 参数 | 类型 | 说明 |
|---|---|---|
| `$emu` | `int|float` | EMU 值 |

### `lengthToEmu()`

```php
public static function lengthToEmu(string|int|float $length): ?int
```

> 将「长度描述」统一解析为 EMU，供图片尺寸使用

| 参数 | 类型 | 说明 |
|---|---|---|
| `$length` | `string|int|float` | 长度值（数字或带单位字符串） |

### `lengthToTwips()`

```php
public static function lengthToTwips(string|int|float $length): ?int
```

> 将「长度描述」统一解析为缇，供边距/列宽/段间距使用

| 参数 | 类型 | 说明 |
|---|---|---|
| `$length` | `string|int|float` | 长度值（数字或带单位字符串） |

### `normalizeColor()`

```php
public static function normalizeColor(string $color): ?string
```

> 规范化颜色值为 OOXML 期望的 6 位十六进制（不带 #），非法时返回 null

| 参数 | 类型 | 说明 |
|---|---|---|
| `$color` | `string` | 颜色值（6 位十六进制 RGB，不带 #） |

### `rgbToHex()`

```php
public static function rgbToHex(int $red, int $green, int $blue): string
```

> 十进制 RGB（0-255）转 OOXML 颜色

| 参数 | 类型 | 说明 |
|---|---|---|
| `$red` | `int` | 参数 red |
| `$green` | `int` | 参数 green |
| `$blue` | `int` | 参数 blue |

### `escapeXml()`

```php
public static function escapeXml(string $value): string
```

> XML 1.0 文本转义，剔除非法控制字符与孤立 UTF-16 代理项

| 参数 | 类型 | 说明 |
|---|---|---|
| `$value` | `string` | 值 |

### `sanitizeFileName()`

```php
public static function sanitizeFileName(string $name): string
```

> 清洗下载/落盘文件名（移除路径分隔符、控制字符与危险符号）

| 参数 | 类型 | 说明 |
|---|---|---|
| `$name` | `string` | 名称 |

### `formatNumber()`

```php
public static function formatNumber(int|float $value): string
```

> 将数字无损格式化为 OOXML 可接受的字符串

| 参数 | 类型 | 说明 |
|---|---|---|
| `$value` | `int|float` | 值 |

### `resolvePageSize()`

```php
public static function resolvePageSize(string|array $size, bool $landscape = false): ?array
```

> 解析纸张名称或 [宽,高] 数组为 [缇宽, 缇高]

| 参数 | 类型 | 说明 |
|---|---|---|
| `$size` | `string|array{0:int|float,1:int|float}` | 纸张名（A4/Letter…）或 [宽,高] 缇值 |
| `$landscape` | `bool` | 是否横向 |

## Response 下载响应

文件：`src/Office/Word/Response.php`　|　公开方法数：**1**

### `saveCli()`

```php
public static function saveCli(string $binary, string $fileName, ?string $directory = null): string
```

> CLI 模式下将下载内容安全落盘（仅允许 docx/docm，其他后缀追加 .docx，0444 只读）

| 参数 | 类型 | 说明 |
|---|---|---|
| `$binary` | `string` | 文件内容 |
| `$fileName` | `string` | 目标文件名 |
| `$directory` | `string|null` | 指定目录，缺省使用系统临时目录 |

## 共享 ZipWriter 纯内存打包器

文件：`src/Office/ZipWriter.php`　|　公开方法数：**6**（Word / Excel 共用，不依赖 `ext-zip`）

### `add()`

```php
public function add(string $name, string $data): void
```

> 添加一个部件，压缩后直接追加到内存缓冲区；拒绝非法路径、重复名与 4GB 越界

| 参数 | 类型 | 说明 |
|---|---|---|
| `$name` | `string` | 部件路径（如 `word/document.xml`） |
| `$data` | `string` | 部件原始字节 |

### `archive()`

```php
public function archive(): string
```

> 生成完整 ZIP 二进制（本地文件区 + 中央目录 + EOCD），全程零临时文件

### `count()`

```php
public function count(): int
```

> 已登记部件数量

### `names()`

```php
public function names(): array
```

> 已登记部件名列表

### `size()`

```php
public function size(): int
```

> 当前本地文件区字节数（不含中央目录）

### `reset()`

```php
public function reset(): void
```

> 清空归档，便于实例复用

## OfficialDocument 公文与模板生成器

文件：`src/Office/Word/OfficialDocument.php`　|　公开方法数：**35**　|　完整参数与示例见 `09-official-documents-and-templates.md`

一键工厂（静态方法，返回 `OfficialDocument`）：`make(array $config = [])`、`redHeader(array $data)`、`notice(array $data)`、`report(array $data)`、`blankTemplate(array $data)`、`officialLetter(array $data)`、`minutes(array $data)`。

组合方法：`redHeaderBlock()`、`title()`、`subtitle()`、`addressee()`、`body()`、`bodyParagraphs()`、`heading()`、`attachments()`、`signature()`、`seal()`、`annotation()`、`distribution()`、`fillLine()`、`blankLines()`、`checkboxLine()`、`fillGrid()`、`signatureBlock()`、`bodyRuns()`、`paragraph()`、`table()`、`horizontalRule()`、`pageBreak()`、`export()`、`binary()`、`save()`、`response()`、`download()`。

## OfficialStyle 公文样式预设

文件：`src/Office/Word/OfficialStyle.php`　|　公开方法数：**19**　|　完整枚举见 `09-official-documents-and-templates.md`

`fontSize()`、`page()`、`redHeader()`、`docNumber()`、`signer()`、`redLine()`、`title()`、`subtitle()`、`addressee()`、`body()`、`heading()`、`attachmentNote()`、`signature()`、`annotation()`、`distribution()`、`distributionLine()`、`pageNumberFooter()`、`table()`、`blankRun()`。

## OfficialDocument 扩展红头与公文文种

文件：`src/Office/Word/OfficialDocument.php`　|　一键工厂总数：**19**　|　完整参数与示例见 `10-business-templates-and-expanded-official-documents.md`

新增红头变体：`jointRedHeader(array $data)`、`letterheadRedHeader(array $data)`、`minutesRedHeader(array $data)`、`orderHeader(array $data)`。

新增公文文种：`command(array $data)`、`decision(array $data)`、`announcement(array $data)`、`publicNotice(array $data)`、`opinion(array $data)`、`approval(array $data)`、`request(array $data)`、`circular(array $data)`、`dispatchForm(array $data)`。

## BusinessDocument 商业模板生成器

文件：`src/Office/Word/BusinessDocument.php`　|　一键工厂总数：**14**　|　完整参数与示例见 `10-business-templates-and-expanded-official-documents.md`

```php
BusinessDocument::contract(array $data): static
BusinessDocument::quotation(array $data): static
BusinessDocument::invoice(array $data): static
BusinessDocument::purchaseOrder(array $data): static
BusinessDocument::deliveryNote(array $data): static
BusinessDocument::statement(array $data): static
BusinessDocument::businessLetter(array $data): static
BusinessDocument::resume(array $data): static
BusinessDocument::applicationForm(array $data): static
BusinessDocument::certificate(array $data): static
BusinessDocument::invitation(array $data): static
BusinessDocument::proposal(array $data): static
BusinessDocument::cover(array $data): static
BusinessDocument::priceList(array $data): static
```

组合方法：`commercialHeader()`、`title()`、`subtitle()`、`commercialSubtitle()`、`heading()`、`commercialParagraphs()`、`commercialParagraph()`、`paragraph()`、`partyBlock()`、`infoGrid()`、`itemTable()`、`amountSummary()`、`stampBlock()`、`fillRows()`、`coverBlock()`、`checkboxLine()`、`signatureBlock()`、`commercialTable()`、`export()`、`document()`、`binary()`、`save()`、`response()`、`download()`。

## OfficialStyle 扩展样式预设

文件：`src/Office/Word/OfficialStyle.php`　|　公开方法总数：**30**

新增：`redHeaderJoint()`、`letterhead()`、`letterheadLine()`、`orderHeader()`、`commercialTitle()`、`commercialSubtitle()`、`commercialBody()`、`commercialHeading()`、`commercialLabel()`、`commercialTotal()`、`commercialTable()`、`commercialSignature()`、`coverTitle()`、`coverSubtitle()`。

## Word 门面

`Word::official(array $config = []): OfficialDocument`、`Word::business(array $config = []): BusinessDocument`。
