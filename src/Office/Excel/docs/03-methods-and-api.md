# 全部方法与接口（Excel）

> 以下清单由源码直接提取，覆盖全部公开方法。每个方法的完整参数类型、可选键与返回值亦见源码方法下方注释。

## Excel 门面（静态快捷入口）

文件：`src/Office/Excel/Excel.php`　|　公开方法数：**24**

### `read()`

```php
public static function read(string $filePath, array $options = []): array
```

> 统一读取表格（自动识别 .xlsx / .xlsm / .csv）

| 参数 | 类型 | 说明 |
|---|---|---|
| `$filePath` | `string` | 文件路径 |
| `$options` | `array<string,mixed>` | 读取选项，详见 Import::read() 与 Csv::read() |

### `rows()`

```php
public static function rows(string $filePath, int|string $sheet = 0, array $options = []): array
```

> 一行式读取指定工作表的二维数组

| 参数 | 类型 | 说明 |
|---|---|---|
| `$filePath` | `string` | 文件路径 |
| `$sheet` | `int|string` | 工作表序号或名称 |
| `$options` | `array<string,mixed>` | 读取选项 |

### `sheetNames()`

```php
public static function sheetNames(string $filePath, array $options = []): array
```

> 读取工作表名称列表

| 参数 | 类型 | 说明 |
|---|---|---|
| `$filePath` | `string` | 文件路径 |
| `$options` | `array` | 可选配置参数（详见方法说明与 docs/参数字典）；默认 [] |

### `iterate()`

```php
public static function iterate(string $filePath, array $options = []): Generator
```

> 流式逐行读取（低内存，适合大文件）

| 参数 | 类型 | 说明 |
|---|---|---|
| `$filePath` | `string` | 文件路径 |
| `$options` | `array<string,mixed>` | 含 sheet / row_range / column_range / max_rows / formulas 等 |

### `meta()`

```php
public static function meta(string $filePath, array $options = []): array
```

> 仅读取工作簿与工作表元信息（不解析单元格正文，适合大文件预览）

| 参数 | 类型 | 说明 |
|---|---|---|
| `$filePath` | `string` | 文件路径 |
| `$options` | `array` | 可选配置参数（详见方法说明与 docs/参数字典）；默认 [] |

### `write()`

```php
public static function write(string $path, array $sheets, array $options = []): string
```

> 一行式写入 xlsx 文件

| 参数 | 类型 | 说明 |
|---|---|---|
| `$path` | `string` | 保存路径 |
| `$sheets` | `array<string,mixed>` | 工作表定义（键为表名，值为行数组或 ['rows'=>..., ...选项]） |
| `$options` | `array<string,mixed>` | 全局选项：image_mode / file_name / creator / properties / tables / defined_names 等 |

### `download()`

```php
public static function download(string $fileName, array $sheets, array $options = []): object
```

> 生成浏览器下载响应（Laravel / ThinkPHP 返回框架原生 Response，CLI 自动落盘）

| 参数 | 类型 | 说明 |
|---|---|---|
| `$fileName` | `string` | 下载文件名 |
| `$sheets` | `array<string,mixed>` | 工作表定义 |
| `$options` | `array<string,mixed>` | 全局选项 |

### `binary()`

```php
public static function binary(array $sheets, array $options = []): string
```

> 生成 xlsx 二进制字符串（不落盘，适合直接上传或作为接口响应）

| 参数 | 类型 | 说明 |
|---|---|---|
| `$sheets` | `array` | 工作表映射（表名 => 行数组或工作表配置） |
| `$options` | `array` | 可选配置参数（详见方法说明与 docs/参数字典）；默认 [] |

### `builder()`

```php
public static function builder(): Export
```

> 获取链式构建器

无参数。

### `reader()`

```php
public static function reader(?string $filePath = null, ?Security $security = null): Import
```

> 获取流式/分步读取器

| 参数 | 类型 | 说明 |
|---|---|---|
| `$filePath` | `?string` | 文件路径；默认 null |
| `$security` | `?Security` | 安全校验器实例；默认 null |

### `detectFormat()`

```php
public static function detectFormat(string $filePath): string
```

> 检测表格格式（扩展名快速路径 + 内容结构兜底）

| 参数 | 类型 | 说明 |
|---|---|---|
| `$filePath` | `string` | 文件路径 |

### `isExcel()`

```php
public static function isExcel(string $filePath, bool $allowCsv = true): bool
```

> 判断文件是否为「表格」（xlsx / xlsm / csv，结构级判定，不信任扩展名）

| 参数 | 类型 | 说明 |
|---|---|---|
| `$filePath` | `string` | 待判定文件路径 |
| `$allowCsv` | `bool` | 是否把 CSV/TSV 计入（默认 true；传 false 仅认 OOXML 表格） |

### `inspect()`

```php
public static function inspect(string $filePath, array $options = []): array
```

> 结构级文件类型检测（透传 Detector::detect，永不抛异常）

| 参数 | 类型 | 说明 |
|---|---|---|
| `$filePath` | `string` | 文件路径 |
| `$options` | `array` | 可选配置参数（详见方法说明与 docs/参数字典）；默认 [] |

### `convert()`

```php
public static function convert(string $source, string $target, array $options = []): string
```

> 表格格式互转（xlsx ↔ csv、xlsx → xlsx 重设图片模式）

| 参数 | 类型 | 说明 |
|---|---|---|
| `$source` | `string` | 源文件 |
| `$target` | `string` | 目标文件（扩展名决定格式） |
| `$options` | `array<string,mixed>` | 转换选项：sheet / csv / export |

### `convertRowsToCsv()`

```php
public static function convertRowsToCsv(array $rows, string $target, array $options = []): string
```

> 将二维数组直接导出为 CSV

| 参数 | 类型 | 说明 |
|---|---|---|
| `$rows` | `array<int,array<int,mixed>>` | 见方法说明 |
| `$target` | `string` | 目标文件路径 |
| `$options` | `array` | 可选配置参数（详见方法说明与 docs/参数字典）；默认 [] |

### `fromCsv()`

```php
public static function fromCsv(string $csvPath, string $xlsxPath, array $options = []): string
```

> 将 CSV 转换为 xlsx

| 参数 | 类型 | 说明 |
|---|---|---|
| `$csvPath` | `string` | 参数 csvPath |
| `$xlsxPath` | `string` | 参数 xlsxPath |
| `$options` | `array` | 可选配置参数（详见方法说明与 docs/参数字典）；默认 [] |

### `assertWritable()`

```php
public static function assertWritable(string $path): void
```

> 校验并确认目标路径可写（避免静默失败）

| 参数 | 类型 | 说明 |
|---|---|---|
| `$path` | `string` | 文件路径 |

### `quick()`

```php
public static function quick(string $path, array $rows, string $sheetName = 'Sheet1', array $options = []): string
```

> 一行式快速导出：二维数组直接成表，自动表头 + auto 列宽 + 筛选

| 参数 | 类型 | 说明 |
|---|---|---|
| `$path` | `string` | 目标文件路径 |
| `$rows` | `array<int,array<int,mixed>>` | 二维数组（首行视为表头） |
| `$sheetName` | `string` | 工作表名 |
| `$options` | `array<string,mixed>` | 覆盖默认项（widths/autofilter/header/…） |

## Export 构建器

文件：`src/Office/Excel/Export.php`　|　公开方法数：**24**

### `make()`

```php
public static function make(): static
```

> 静态工厂

无参数。

### `saveAs()`

```php
public static function saveAs(string $path, array $sheets, array $options = []): string
```

> 一行式导出到文件（默认图片嵌入单元格内）

| 参数 | 类型 | 说明 |
|---|---|---|
| `$path` | `string` | 目标文件路径 |
| `$sheets` | `array<string,mixed>` | 工作表集合 |
| `$options` | `array<string,mixed>` | 全局选项：image_mode / file_name / creator |

### `downloadAs()`

```php
public static function downloadAs(string $fileName, array $sheets, array $options = []): void
```

> 一行式浏览器下载（CLI 下自动落盘并提示）

| 参数 | 类型 | 说明 |
|---|---|---|
| `$fileName` | `string` | 下载文件名 |
| `$sheets` | `array<string,mixed>` | 工作表集合，格式同 saveAs() |
| `$options` | `array<string,mixed>` | 全局选项，格式同 saveAs() |

### `binary()`

```php
public static function binary(array $sheets, array $options = []): string
```

> 一行式生成 xlsx 二进制字符串

| 参数 | 类型 | 说明 |
|---|---|---|
| `$sheets` | `array<string,mixed>` | 工作表集合，格式同 saveAs() |
| `$options` | `array<string,mixed>` | 全局选项，格式同 saveAs() |

### `addSheet()`

```php
public function addSheet(string $name, array $rows, array $options = []): static
```

> 添加工作表

| 参数 | 类型 | 说明 |
|---|---|---|
| `$name` | `string` | 工作表名称 |
| `$rows` | `array<int,mixed>` | 二维数组，每行可为数组或单个标量 |
| `$options` | `array<string,mixed>` | 工作表选项 |

### `sheet()`

```php
public function sheet(string $name, array $rows, array $options = []): static
```

> addSheet 的别名

| 参数 | 类型 | 说明 |
|---|---|---|
| `$name` | `string` | 工作表名称 |
| `$rows` | `array<int,mixed>` | 数据 |
| `$options` | `array<string,mixed>` | 选项 |

### `merge()`

```php
public function merge(string ...$refs): static
```

> 给最后添加的工作表设置合并单元格

无参数。

### `setWidths()`

```php
public function setWidths(array $widths): static
```

> 给最后添加的工作表设置列宽

| 参数 | 类型 | 说明 |
|---|---|---|
| `$widths` | `array<int|string,int|float>` | 列宽映射 |

### `addImage()`

```php
public function addImage(string $cell, string $path, ?int $width = null, ?int $height = null): static
```

> 给最后添加的工作表插入一张图片（从本地文件路径读取）

| 参数 | 类型 | 说明 |
|---|---|---|
| `$cell` | `string` | 锚点单元格，如 'B2' |
| `$path` | `string` | 图片文件路径 |
| `$width` | `int|null` | 显示宽度（像素），为空时取图片原始宽度 |
| `$height` | `int|null` | 显示高度（像素），为空时取图片原始高度 |

### `addImageData()`

```php
public function addImageData(string $cell, string $data, ?int $width = null, ?int $height = null): static
```

> 给最后添加的工作表插入一张图片（从二进制字符串写入）

| 参数 | 类型 | 说明 |
|---|---|---|
| `$cell` | `string` | 锚点单元格，如 'B2' |
| `$data` | `string` | 图片二进制内容 |
| `$width` | `int|null` | 显示宽度（像素），为空时取图片原始宽度 |
| `$height` | `int|null` | 显示高度（像素），为空时取图片原始高度 |

### `addAttachment()`

```php
public function addAttachment(string $cell, string|array $attachment, array $options = []): static
```

> 给最后添加的工作表嵌入一个安全附件（OLE Package，Excel / WPS 均支持双击打开）

| 参数 | 类型 | 说明 |
|---|---|---|
| `$cell` | `string` | 锚点单元格，如 'D2' |
| `$attachment` | `string|array<string,mixed>` | 文件路径或 ['path'=>…, 'name'=>…, 'prog_id'=>…] |
| `$options` | `array<string,mixed>` | 附加选项（name/prog_id） |

### `setFileName()`

```php
public function setFileName(string $fileName): static
```

> 设置下载文件名

| 参数 | 类型 | 说明 |
|---|---|---|
| `$fileName` | `string` | 文件名 |

### `setCreator()`

```php
public function setCreator(string $creator): static
```

> 设置文档作者

| 参数 | 类型 | 说明 |
|---|---|---|
| `$creator` | `string` | 参数 creator |

### `setImageMode()`

```php
public function setImageMode(string $mode): static
```

> 设置图片写入模式

| 参数 | 类型 | 说明 |
|---|---|---|
| `$mode` | `string` | self::IMAGE_MODE_EXCEL / IMAGE_MODE_WPS / IMAGE_MODE_DRAWING |

### `setProperties()`

```php
public function setProperties(array $properties): static
```

> 设置工作簿文档属性（title / subject / creator / keywords / description / category / company / manager）

| 参数 | 类型 | 说明 |
|---|---|---|
| `$properties` | `array<string,mixed>` | 见方法说明 |

### `setDefinedNames()`

```php
public function setDefinedNames(array $definedNames): static
```

> 添加工作簿级定义名称（如 ['税率' => 'Sheet1!$B$2', '数据区' => 'Sheet1!$A$1:$D$20']）

| 参数 | 类型 | 说明 |
|---|---|---|
| `$definedNames` | `array<string,string>` | 见方法说明 |

### `setCalcMode()`

```php
public function setCalcMode(string $mode = 'auto', bool $fullCalcOnLoad = true): static
```

> 设置公式计算模式（auto / manual）与打开时是否全量重算

| 参数 | 类型 | 说明 |
|---|---|---|
| `$mode` | `string` | 权限模式；默认 'auto' |
| `$fullCalcOnLoad` | `bool` | 参数 fullCalcOnLoad；默认 true |

### `setFormulas()`

```php
public function setFormulas(bool $enabled = true): static
```

> 工作簿级公式开关：开启后所有工作表以 `=` 开头的文本统一写为 `<f>` 公式并由引擎计算 `<v>` 缓存值；默认关闭以防公式注入，单表可用 `options['formulas'] => true/false` 覆盖

无参数表（仅 `$enabled` 布尔开关）。

### `setLimits()`

```php
public function setLimits(int $maxCells = 0, int $maxBytes = 0): static
```

> 设置导出资源上限（防止超大数组或过多图片耗尽内存）

| 参数 | 类型 | 说明 |
|---|---|---|
| `$maxCells` | `int` | 允许写入的最大单元格数量（0 不限制） |
| `$maxBytes` | `int` | 允许生成的最大 xlsx 字节数（0 不限制） |

### `output()`

```php
public function output(): string
```

> 生成 xlsx 二进制字符串

无参数。

### `save()`

```php
public function save(string $path): string
```

> 保存 xlsx 到服务器本地

| 参数 | 类型 | 说明 |
|---|---|---|
| `$path` | `string` | 目标路径（含文件名） |

### `download()`

```php
public function download(?string $fileName = null): void
```

> 输出到浏览器下载

| 参数 | 类型 | 说明 |
|---|---|---|
| `$fileName` | `string|null` | 下载文件名，为空时使用 setFileName() 设置的值 |

### `flaggedFormulas()`

```php
public function flaggedFormulas(): array
```

> 写出时被标记的 medium 级外带公式清单（高危公式会直接抛异常拒绝写出）

无参数。

## Import 读取器

文件：`src/Office/Excel/Import.php`　|　公开方法数：**34**

### `__construct()`

```php
public function __construct(?string $filePath = null, ?Security $security = null): mixed
```

> 构造函数

| 参数 | 类型 | 说明 |
|---|---|---|
| `$filePath` | `string|null` | 表格文件路径，传入时立即打开 |
| `$security` | `Security|null` | 安全校验器，缺省时使用默认限制 |

### `__destruct()`

```php
public function __destruct(): mixed
```

> 析构时自动关闭压缩包

无参数。

### `make()`

```php
public static function make(?string $filePath = null, ?Security $security = null): static
```

> 静态工厂

| 参数 | 类型 | 说明 |
|---|---|---|
| `$filePath` | `string|null` | 表格文件路径 |
| `$security` | `?Security` | 安全校验器实例；默认 null |

### `read()`

```php
public static function read(string $filePath, array $options = []): array
```

> 一次性读取工作簿全部内容（静态快捷方法）

| 参数 | 类型 | 说明 |
|---|---|---|
| `$filePath` | `string` | 表格文件路径 |
| `$options` | `array<string,mixed>` | 读取选项 |

### `rows()`

```php
public static function rows(string $filePath, int|string $sheet = 0, array $options = []): array
```

> 一行式读取指定工作表的二维行数据（简洁接口）

| 参数 | 类型 | 说明 |
|---|---|---|
| `$filePath` | `string` | 表格文件路径 |
| `$sheet` | `int|string` | 工作表序号或名称，默认第一张 |
| `$options` | `array<string,mixed>` | 读取选项，同 read() |

### `sheetNames()`

```php
public static function sheetNames(string $filePath, array $options = []): array
```

> 一行式读取工作表名称列表（简洁接口）

| 参数 | 类型 | 说明 |
|---|---|---|
| `$filePath` | `string` | 表格文件路径 |
| `$options` | `array<string,mixed>` | 读取选项，同 read() |

### `load()`

```php
public function load(string $filePath): static
```

> 打开表格文件并解析工作簿骨架

| 参数 | 类型 | 说明 |
|---|---|---|
| `$filePath` | `string` | 表格文件路径（.xlsx / .xlsm） |

### `close()`

```php
public function close(): void
```

> 关闭当前打开的压缩包

无参数。

### `setSecurity()`

```php
public function setSecurity(Security $security): static
```

> 设置自定义安全校验器

| 参数 | 类型 | 说明 |
|---|---|---|
| `$security` | `Security` | 安全校验器实例 |

### `setImageSavePath()`

```php
public function setImageSavePath(string $path): static
```

> 设置图片保存目录（传入空字符串表示仅返回图片数据、不落盘）

| 参数 | 类型 | 说明 |
|---|---|---|
| `$path` | `string` | 文件路径 |

### `setImageNamer()`

```php
public function setImageNamer(?Closure $namer): static
```

> 设置自定义图片命名回调

| 参数 | 类型 | 说明 |
|---|---|---|
| `$namer` | `?Closure` | 参数 namer |

### `setDateFormat()`

```php
public function setDateFormat(string $format): static
```

> 设置日期时间输出格式

| 参数 | 类型 | 说明 |
|---|---|---|
| `$format` | `string` | 页码格式 |

### `setReplaceImageValue()`

```php
public function setReplaceImageValue(bool $replace): static
```

> 设置是否用图片保存路径替换单元格中的 DISPIMG 公式

| 参数 | 类型 | 说明 |
|---|---|---|
| `$replace` | `bool` | 参数 replace |

### `setIncludeImageData()`

```php
public function setIncludeImageData(bool $include): static
```

> 设置是否在图片信息中返回原始二进制数据

| 参数 | 类型 | 说明 |
|---|---|---|
| `$include` | `bool` | 参数 include |

### `setIncludeStyles()`

```php
public function setIncludeStyles(bool $include): static
```

> 设置是否返回单元格样式明细（bold/color/fill/format/align 等）

| 参数 | 类型 | 说明 |
|---|---|---|
| `$include` | `bool` | 参数 include |

### `setLimits()`

```php
public function setLimits(int $maxRows, int $maxColumns, int $maxCells = 0, int $maxGridCells = 0): static
```

> 设置单表行列上限、单元格数上限与二维网格元素数上限

| 参数 | 类型 | 说明 |
|---|---|---|
| `$maxRows` | `int` | 最大行数 |
| `$maxColumns` | `int` | 参数 maxColumns |
| `$maxCells` | `int` | 最大单元格数；默认 0 |
| `$maxGridCells` | `int` | 参数 maxGridCells；默认 0 |

### `setIncludeFormulas()`

```php
public function setIncludeFormulas(bool $include): static
```

> 设置是否返回公式详情映射（formula_cells，含共享公式展开）

| 参数 | 类型 | 说明 |
|---|---|---|
| `$include` | `bool` | 参数 include |

### `setRowRange()`

```php
public function setRowRange(int $startRow, int $endRow): static
```

> 设置行范围过滤（1 起始闭区间，如 setRowRange(1, 100)）

| 参数 | 类型 | 说明 |
|---|---|---|
| `$startRow` | `int` | 参数 startRow |
| `$endRow` | `int` | 参数 endRow |

### `setColumnRange()`

```php
public function setColumnRange(int|string $startColumn, int|string $endColumn): static
```

> 设置列范围过滤（支持列字母或 0 起始索引，如 setColumnRange('A', 'C')）

| 参数 | 类型 | 说明 |
|---|---|---|
| `$startColumn` | `int|string` | 参数 startColumn |
| `$endColumn` | `int|string` | 参数 endColumn |

### `setMaxReadRows()`

```php
public function setMaxReadRows(int $maxRows): static
```

> 设置单表最大读取行数（0 表示不限制）

| 参数 | 类型 | 说明 |
|---|---|---|
| `$maxRows` | `int` | 最大行数 |

### `iterate()`

```php
public function iterate(int|string $sheet = 0, array $options = []): Generator
```

> 流式逐行迭代工作表（低内存，适合超大表格）

| 参数 | 类型 | 说明 |
|---|---|---|
| `$sheet` | `int|string` | 工作表序号（0 起始）或名称 |
| `$options` | `array<string,mixed>` | 本次迭代选项 |

### `meta()`

```php
public function meta(int|string|null $sheet = null): array
```

> 只读取工作簿与工作表元信息（不解析单元格正文，适合大文件预览）

| 参数 | 类型 | 说明 |
|---|---|---|
| `$sheet` | `int|string|null` | 指定工作表，null 表示全部工作表 |

### `metaFile()`

```php
public static function metaFile(string $filePath, int|string|null $sheet = null, array $options = []): array
```

> 静态快捷方式：只读取元信息

| 参数 | 类型 | 说明 |
|---|---|---|
| `$filePath` | `string` | 文件路径 |
| `$sheet` | `int|string|null` | 工作表索引或名称；默认 null |
| `$options` | `array` | 可选配置参数（详见方法说明与 docs/参数字典）；默认 [] |

### `getSheetNames()`

```php
public function getSheetNames(): array
```

> 获取所有工作表名称

无参数。

### `sheetCount()`

```php
public function sheetCount(): int
```

> 获取工作表数量

无参数。

### `getSheetData()`

```php
public function getSheetData(int|string $sheet = 0): array
```

> 读取单个工作表

| 参数 | 类型 | 说明 |
|---|---|---|
| `$sheet` | `int|string` | 工作表序号（0 起始）或工作表名称，默认第一个 |

### `getData()`

```php
public function getData(): array
```

> 读取全部工作表

无参数。

### `getWpsImageMap()`

```php
public function getWpsImageMap(): array
```

> 获取 WPS 图片 ID 到包内媒体路径的映射（调试/高级用法）

无参数。

### `sheetAttachments()`

```php
public function sheetAttachments(array $sheetInfo, array $options = []): array
```

> 解析指定工作表的嵌入附件（oleObject 关系 + VML 锚点）

| 参数 | 类型 | 说明 |
|---|---|---|
| `$sheetInfo` | `array<string,mixed>` | resolveSheet() 返回的工作表信息 |
| `$options` | `array` | 可选配置参数（详见方法说明与 docs/参数字典）；默认 [] |

### `attachments()`

```php
public static function attachments(string $filePath, array $options = []): array
```

> 读取工作簿全部嵌入附件的扁平清单（需先启用 attachments => true）

| 参数 | 类型 | 说明 |
|---|---|---|
| `$filePath` | `string` | 文件路径 |
| `$options` | `array` | 可选配置参数（详见方法说明与 docs/参数字典）；默认 [] |

## Csv 流式读写

文件：`src/Office/Excel/Csv.php`　|　公开方法数：**5**

### `read()`

```php
public static function read(string $filePath, array $options = []): array
```

> 读取 CSV 文件为完整工作表结构（与 Import::getData() 中的单表结构一致）

| 参数 | 类型 | 说明 |
|---|---|---|
| `$filePath` | `string` | CSV 文件路径 |
| `$options` | `array<string,mixed>` | delimiter / encoding / header / max_rows / max_field_length / max_grid_cells / sheet_name |

### `rows()`

```php
public static function rows(string $filePath, array $options = []): array
```

> 一行式读取 CSV 二维数组

| 参数 | 类型 | 说明 |
|---|---|---|
| `$filePath` | `string` | 文件路径 |
| `$options` | `array` | 可选配置参数（详见方法说明与 docs/参数字典）；默认 [] |

### `iterate()`

```php
public static function iterate(string $filePath, array $options = []): Generator
```

> 流式迭代 CSV 行（低内存，适合大文件）

| 参数 | 类型 | 说明 |
|---|---|---|
| `$filePath` | `string` | 文件路径 |
| `$options` | `array` | 可选配置参数（详见方法说明与 docs/参数字典）；默认 [] |

### `binary()`

```php
public static function binary(array $rows, array $options = []): string
```

> 把二维数组编码为 CSV 二进制内容

| 参数 | 类型 | 说明 |
|---|---|---|
| `$rows` | `array<int,array<int,mixed>>` | 见方法说明 |
| `$options` | `array<string,mixed>` | delimiter / enclosure / bom / newline / escape_formula / max_rows / max_grid_cells |

### `write()`

```php
public static function write(string $filePath, array $rows, array $options = []): int
```

> 写入 CSV 文件

| 参数 | 类型 | 说明 |
|---|---|---|
| `$rows` | `array<int,array<int,mixed>>` | 见方法说明 |
| `$filePath` | `string` | 文件路径 |
| `$options` | `array` | 可选配置参数（详见方法说明与 docs/参数字典）；默认 [] |

## Security 安全校验器

文件：`src/Office/Excel/Security.php`　|　公开方法数：**5**

### `__construct()`

```php
public function __construct(array $options = []): mixed
```

> 构造函数

| 参数 | 类型 | 说明 |
|---|---|---|
| `$options` | `array<string,mixed>` | 安全限制配置 |

### `formulaRisk()`

```php
public static function formulaRisk(?string $formula): ?array
```

> 公式风险静态分类（读侧闸与写侧消毒共用，无状态、不抛异常）

| 参数 | 类型 | 说明 |
|---|---|---|
| `$formula` | `string|null` | 公式文本（可含前导 =） |

### `checkFormula()`

```php
public function checkFormula(?string $formula, string $cellRef = ''): ?array
```

> 检查单元格公式是否危险（读侧闸：命中即记录，按策略拒绝）

| 参数 | 类型 | 说明 |
|---|---|---|
| `$formula` | `string|null` | 公式文本（不含前导 =） |
| `$cellRef` | `string` | 单元格引用（用于报告） |

### `dangerousFormulas()`

```php
public function dangerousFormulas(): array
```

> 本次读取命中的危险公式清单

无参数。

### `reset()`

```php
public function reset(): void
```

> 重置本次读取的图片计数与危险公式记录

无参数。

## Cell 坐标与区域工具

文件：`src/Office/Excel/Cell.php`　|　公开方法数：**15**

### `columnToIndex()`

```php
public static function columnToIndex(string $column): int
```

> Excel 列字母转 0 起始列索引（A=0, Z=25, AA=26, XFD=16383）

| 参数 | 类型 | 说明 |
|---|---|---|
| `$column` | `string` | 列字母或列索引 |

### `indexToColumn()`

```php
public static function indexToColumn(int $index): string
```

> 0 起始列索引转 Excel 列字母

| 参数 | 类型 | 说明 |
|---|---|---|
| `$index` | `int` | 索引 |

### `parseRef()`

```php
public static function parseRef(string $ref): ?array
```

> 解析单元格坐标（如 B7）

| 参数 | 类型 | 说明 |
|---|---|---|
| `$ref` | `string` | 单元格或区域引用 |

### `isValidRef()`

```php
public static function isValidRef(string $ref): bool
```

> 判断是否为合法单元格坐标

| 参数 | 类型 | 说明 |
|---|---|---|
| `$ref` | `string` | 单元格或区域引用 |

### `parseRange()`

```php
public static function parseRange(string $range): ?array
```

> 解析单元格区域（如 A1:C3、C3:A1、A1）

| 参数 | 类型 | 说明 |
|---|---|---|
| `$range` | `string` | 区域引用（如 A1:C3） |

### `isValidRange()`

```php
public static function isValidRange(string $range): bool
```

> 判断是否为合法单元格区域

| 参数 | 类型 | 说明 |
|---|---|---|
| `$range` | `string` | 区域引用（如 A1:C3） |

### `normalizeRange()`

```php
public static function normalizeRange(string $range): ?string
```

> 规范化区域表示（A1:C3 / C3:A1 统一为 A1:C3）

| 参数 | 类型 | 说明 |
|---|---|---|
| `$range` | `string` | 区域引用（如 A1:C3） |

### `parseRowRange()`

```php
public static function parseRowRange(string $range): ?array
```

> 解析行范围（如 "1:3" 或 "5"），返回 0 起始行边界

| 参数 | 类型 | 说明 |
|---|---|---|
| `$range` | `string` | 区域引用（如 A1:C3） |

### `parseColumnRange()`

```php
public static function parseColumnRange(string $range): ?array
```

> 解析列范围（如 "A:C" 或 "D"），返回 0 起始列边界

| 参数 | 类型 | 说明 |
|---|---|---|
| `$range` | `string` | 区域引用（如 A1:C3） |

### `rangeCells()`

```php
public static function rangeCells(string $range): Generator
```

> 遍历区域内的所有单元格（生成器，避免大区域一次性数组化）

| 参数 | 类型 | 说明 |
|---|---|---|
| `$range` | `string` | 区域引用（如 A1:C3） |

### `coordInRange()`

```php
public static function coordInRange(int $rowIndex, int $columnIndex, string $range): bool
```

> 判断坐标是否落在区域内

| 参数 | 类型 | 说明 |
|---|---|---|
| `$rowIndex` | `int` | 行索引（0 起始） |
| `$columnIndex` | `int` | 列索引（0 起始） |
| `$range` | `string` | 区域引用（如 A1:C3） |

### `sanitizeSheetName()`

```php
public static function sanitizeSheetName(string $name): string
```

> 清洗工作表名称（Excel/WPS 限制 31 字符且禁用 \ / ? * [ ] :）

| 参数 | 类型 | 说明 |
|---|---|---|
| `$name` | `string` | 名称 |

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

> 清洗下载文件名（移除路径分隔符、控制字符与 HTTP 头危险字符）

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

## Style 样式快捷构造

文件：`src/Office/Excel/Style.php`　|　公开方法数：**11**

### `header()`

```php
public static function header(): array
```

> 表头样式（加粗、白字、深蓝底、居中、自动换行、细边框）

无参数。

### `title()`

```php
public static function title(): array
```

> 大标题样式（14 号加粗、白字、藏蓝底、居中）

无参数。

### `total()`

```php
public static function total(): array
```

> 汇总行样式（加粗、浅灰底、细边框）

无参数。

### `zebra()`

```php
public static function zebra(): array
```

> 斑马纹行样式（浅蓝底、细边框）

无参数。

### `bordered()`

```php
public static function bordered(): array
```

> 细边框单元格样式

无参数。

### `currency()`

```php
public static function currency(bool $usd = false): array
```

> 金额样式

| 参数 | 类型 | 说明 |
|---|---|---|
| `$usd` | `bool` | 参数 usd；默认 false |

### `percent()`

```php
public static function percent(): array
```

> 百分比样式

无参数。

### `date()`

```php
public static function date(): array
```

> 日期样式

无参数。

### `dateTime()`

```php
public static function dateTime(): array
```

> 日期时间样式

无参数。

### `text()`

```php
public static function text(): array
```

> 强制文本样式（使以 = + - @ 开头的内容不被解释为公式）

无参数。

## Response 下载响应

文件：`src/Office/Excel/Response.php`　|　公开方法数：**2**

### `saveCli()`

```php
public static function saveCli(string $binary, string $fileName, ?string $directory = null): string
```

> CLI 模式下将下载内容安全落盘（仅允许 xlsx/xlsm/csv，其他后缀追加 .xlsx，0444 只读）

| 参数 | 类型 | 说明 |
|---|---|---|
| `$binary` | `string` | 文件内容 |
| `$fileName` | `string` | 目标文件名 |
| `$directory` | `string|null` | 指定目录，缺省使用系统临时目录 |

## 共享 ZipWriter 纯内存打包器

文件：`src/Office/ZipWriter.php`　|　公开方法数：**7**（Word / Excel 共用，不依赖 `ext-zip`）

### `add()`

```php
public function add(string $name, string $data): void
```

> 添加一个部件，压缩后直接追加到内存缓冲区；拒绝非法路径、重复名与 4GB 越界

| 参数 | 类型 | 说明 |
|---|---|---|
| `$name` | `string` | 部件路径（如 `xl/workbook.xml`） |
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

## Excel\Formula 公式安全求值引擎

文件：`src/Office/Excel/Formula.php`　|　公开方法数：**12**（导出/导入/CSV 共用，不调用 eval）

### `__construct()`

```php
public function __construct(array $sheets = [], array $formulas = [], array $definedNames = [])
```

> 以工作表名 => 行数组、工作表名 => 坐标公式映射、工作簿定义名称初始化求值上下文

### `setDefinedNames()`

```php
public function setDefinedNames(array $definedNames): void
```

> 注册工作簿级定义名称（中文名称与跨表引用均支持，循环定义返回 `#NAME?`）

### `setSheet()` / `setValue()` / `setFormula()`

```php
public function setSheet(string $name, array $rows): void
public function setValue(string $sheet, string $ref, mixed $value): void
public function setFormula(string $sheet, string $ref, string $formula): void
```

> 分别登记工作表原始值、单元格缓存值与公式定义（自动去除前导 =，特殊图片公式跳过）

### `hasFormula()`

```php
public function hasFormula(string $sheet, string $ref): bool
```

> 判断单元格是否登记了可求值公式

### `value()`

```php
public function value(string $sheet, string $ref): mixed
```

> 取得单元格值；若是公式则递归求值并缓存，含循环引用与深度上限保护

### `evaluate()` / `evaluateAll()` / `computed()`

```php
public function evaluate(string $formula, string $currentSheet = ''): mixed
public function evaluateAll(): array
public function computed(): array
```

> 求值单条公式 / 求值全部登记公式 / 取得已计算结果映射

### `isError()` / `coordToIndex()`

```php
public static function isError(mixed $value): bool
public static function coordToIndex(string $ref): array
```

> 判定 Excel 标准错误码 / 将单元格坐标拆分为 0 起始行列号

### 常量

| 常量 | 默认值 | 含义 |
|---|---|---|
| `MAX_FORMULA_LENGTH` | `8192` | 单条公式最大字符数 |
| `MAX_DEPTH` | `32` | 递归深度上限 |
| `MAX_STEPS` | `20000` | 求值步数上限 |
| `MAX_RANGE_CELLS` | `100000` | 单区域最大展开单元格数 |
| `ERROR_CODES` | 7 种 | Excel 标准错误码集合 |
| `SPECIAL_FORMULA_PATTERN` | 正则 | 不参与求值的图片/外带/危险公式 |

## Excel\Structured 结构化二维数组解析器

文件：`src/Office/Excel/Structured.php`　|　公开方法数：**2**

直接把上传/导入的表格解析为 `sheet_序号 => ['title' => 工作表名, 'rows' => ['row_序号' => [列名或坐标 => 值]]]` 三级结构。

### `fromFile()`

```php
public static function fromFile(string $filePath, array $options = []): array
```

> 读取 .xlsx / .xlsm / .csv 并格式化；配置 `image_path` 时自动启用 `replace_image_value` 把单元格图片路径回填，默认 `include_image_data=false` 节省内存。支持 `columns`、`image_url_prefix`、`sheet_prefix`、`row_prefix`、`title_key`、`skip_empty_rows`、`keep_null_cells`、`cell_key_mode` 及全部 `Import::read()` 选项。

### `format()`

```php
public static function format(array $sheets, array $columns = [], array $options = []): array
```

> 对已由 `Excel::read()` 取得的工作簿结构进行格式化，适合已有读取结果需要二次映射的场景。

### 门面快捷入口

```php
Excel::structured(string $filePath, array $options = []): array
```

## Excel\Macro VBA 宏静态分析与安全剥离

文件：`src/Office/Excel/Macro.php`　|　公开方法数：**2**

只读解析 `xl/vbaProject.bin` 的 OLE2 复合文档（CFB）与 MS-OVBA 压缩流，提取模块名与源码，按危险关键字输出 `none / low / medium / high` 风险分级；绝不执行 VBA、COM 或 shell。

### `inspect()`

```php
public static function inspect(string $filePath, array $options = []): array
```

> 返回 `has_macro`、`risk_level`、`vba_project`（路径/大小/SHA256）、`modules`（名称/类型/流/源码长度/命中数）、`indicators`（风险等级/模块/关键字/原因）、`summary`；传 `include_source=true` 时附加模块源码。

### `strip()`

```php
public static function strip(string $source, string $target): string
```

> 将 .xlsm 安全剥离为无宏 .xlsx：移除 `vbaProject.bin`、宏签名及 `[Content_Types].xml` / `xl/_rels/workbook.xml.rels` 中的宏引用，输出文件按 `FileGuard` 设为 0444 只读。

### 门面快捷入口

```php
Excel::macroInfo(string $filePath, array $options = []): array
Excel::stripMacros(string $source, string $target): string
Import::macroInfo(bool $includeSource = false): array
```

## Excel\Finance 财务模型工厂

文件：`src/Office/Excel/Finance.php`　|　公开方法数：**8**

全部方法返回 `Export` 实例并自动写入公式与 `<v>` 缓存值，详细参数见 `docs/09-financial-formulas-and-formats.md`。

```php
Finance::loanSchedule(array $options = []): Export
Finance::depreciation(array $options = []): Export
Finance::cashFlow(array $options = []): Export
Finance::incomeStatement(array $options = []): Export
Finance::balanceSheet(array $options = []): Export
Finance::budget(array $options = []): Export
Finance::portfolio(array $options = []): Export
Finance::bondPricing(array $options = []): Export
```

## Excel\Style 财务格式扩展

```php
Style::money(string $symbol = '¥', int $decimals = 2, bool $negativeRed = true, bool $parentheses = true): array
Style::change(bool $percent = false, bool $colorMark = false): array
Style::totalRow(): array
Style::inputCell(): array
Style::formulaCell(): array
```

新增格式常量：`FORMAT_DATE_CN`、`FORMAT_QUARTER`、`FORMAT_DATE_WEEKDAY`、`FORMAT_EUR`、`FORMAT_HKD`、`FORMAT_GBP`、`FORMAT_CURRENCY_RED`、`FORMAT_ACCOUNTING_ALIGN`、`FORMAT_CHANGE`、`FORMAT_CHANGE_PERCENT`、`FORMAT_PERCENT_ACCOUNTING`、`FORMAT_THOUSANDS_DECIMAL`、`FORMAT_MILLION`、`FORMAT_FRACTION_16`、`FORMAT_FRACTION_32`、`FORMAT_BASIS_POINT`。

## Excel\Formula 财务函数与迭代计算

`Formula` 内部使用 `FormulaFinancial` trait，扩展 100+ 财务、统计、计息日期与查找函数；`Export::setCalcMode()` 新增迭代计算参数：

```php
Export::setCalcMode(
    string $mode = 'auto',
    bool $fullCalcOnLoad = true,
    bool $iterate = false,
    int $iterateCount = 100,
    float $iterateDelta = 0.001
): static
```

## Excel\DataTable 复杂表格数据处理与识别

文件：`src/Office/Excel/DataTable.php`　|　公开方法数：**19**　|　完整参数与示例见 `10-complex-data-processing-and-recognition.md`

```php
DataTable::fromFile(string $filePath, array $options = []): array
DataTable::analyze(array $rows, array $options = []): array
DataTable::detectHeader(array $rows, array $options = []): array
DataTable::inferTypes(array $rows, ?array $columns = null): array
DataTable::summarize(array $rows, ?array $columns = null, ?array $types = null): array
DataTable::clean(array $rows, array $options = []): array
DataTable::filter(array $rows, array $conditions, string $logic = 'and'): array
DataTable::sort(array $rows, array $criteria): array
DataTable::groupBy(array $rows, array $groupColumns, array $aggregates): array
DataTable::pivot(array $rows, int|string $rowField, int|string $columnField, int|string $valueField, string $aggregate = 'sum'): array
DataTable::unpivot(array $rows, array $keepColumns, string $fieldName = '字段', string $valueName = '值'): array
DataTable::merge(array $left, array $right, array $options = []): array
DataTable::compare(array $left, array $right, array $options = []): array
DataTable::transpose(array $rows): array
DataTable::split(array $rows, array $options = []): array
DataTable::toStructured(array $rows, array $options = []): array
DataTable::fromStructured(array $structured, string $sheetKey = 'sheet1'): array
DataTable::toCsv(array $rows, array $options = []): string
DataTable::detectDelimiter(string $text, array $candidates = [',', ';', "\t", '|']): string
DataTable::parseTable(array $rows): array
```

门面入口：`Excel::dataTable(string $filePath, array $options = []): array`。
