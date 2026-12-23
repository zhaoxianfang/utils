# Excel / WPS / CSV 通用读写类库

`zxf\Utils\Office\Excel` 是纯 PHP 实现的表格读写类库，写出仅依赖 PHP 内置扩展（`dom`、`mbstring`、`libxml`，读取需 `zip`/`xmlreader`），**不依赖 PhpSpreadsheet、Maatwebsite、Laravel、ThinkPHP 或任何第三方包**；导出采用纯内存 `ZipWriter` 打包，**不产生服务器临时文件、无需 ext-zip**。

> **环境要求**：PHP >= 8.2（按 PHP 8.2 ~ 8.6 语法与弃用规则设计，本地已在 PHP 8.5 全量验证）。
> **格式边界**：支持 WPS / Microsoft Office 的 `.xlsx` / `.xlsm` 与 `.csv`；**不支持老式 `.xls`（BIFF8）**；默认拒绝含宏（vbaProject.bin）文件。
> **类型判定**：`Excel::isExcel()` / `Excel::inspect()` 由共享检测器 `zxf\Utils\Office\Detector` 提供结构级判定，不信任扩展名。
> **落盘安全**：`Excel::write()` / `save()` / `saveCli()` 经 `zxf\Utils\Office\FileGuard` 自动拒绝系统关键目录并把文件权限收紧为 0444（只可读、不可执行）并校验磁盘余量，配合 FileCleaner 自动清理过期/超额文件。
> **无临时文件直出下载**：`Excel::download()` / `Excel::response()` / `Export::downloadAs()` / `Export::download()` 直接由数组数据在内存中生成 xlsx 或 csv 并输出浏览器，全程不产生服务器临时文件。

## 超级详细文档（docs/）

> 每个参数、功能、配置项、返回字段均已全量枚举，并附分层可运行示例：

| 文档 | 内容 |
|---|---|
| [`docs/00-quick-navigation.md`](docs/00-quick-navigation.md) | 模块定位、5 分钟上手、文档索引 |
| [`docs/01-architecture-and-structure.md`](docs/01-architecture-and-structure.md) | 文件职责、类关系、共享基础设施、Word/Excel 独立性、双厂商图片机制 |
| [`docs/02-quick-start-and-frameworks.md`](docs/02-quick-start-and-frameworks.md) | 原生 PHP / Laravel / ThinkPHP / Symfony / Yii / CLI |
| [`docs/03-methods-and-api.md`](docs/03-methods-and-api.md) | 全部 106 个公开方法签名、参数表与返回值 |
| [`docs/04-export-options.md`](docs/04-export-options.md) | 导出/工作表选项、样式、条件格式、数据验证、图片/附件全量字典 |
| [`docs/05-import-and-csv-options.md`](docs/05-import-and-csv-options.md) | 读取选项、CSV 选项、返回结构、公式风险分级 |
| [`docs/06-security-and-performance.md`](docs/06-security-and-performance.md) | 公式/CSV 注入防护、0444 只读、自动清理、流式与内存保护 |
| [`docs/07-complete-examples.md`](docs/07-complete-examples.md) | 覆盖全部功能的分层示例 |

## 类库结构

| 类 | 职责 |
|---|---|
| `Excel` | **统一门面**：一行式读写、格式互转、流式迭代、框架自适应下载 |
| `Import` | 读取 `.xlsx` / `.xlsm`：多表、全单元格、三种机制图片、公式/共享公式、筛选、元数据、流式迭代 |
| `Export` | 生成 `.xlsx`：多表、合并、样式、图片内嵌、表格对象、条件格式、数据验证、打印/分页/大纲/页眉页脚等 |
| `Csv` | CSV 流式读写：编码/BOM/分隔符自动识别、RFC 4180 状态机、公式注入防护 |
| `Cell` | 单元格坐标、区域解析、行列转换、XML 转义、名称清洗、数字无损格式化 |
| `Style` | 常用样式预设与数字格式常量（表头、标题、金额、百分比、日期、斑马纹等） |
| `Response` | 下载响应适配器：自动识别 Laravel / ThinkPHP 返回框架响应，CLI 自动落盘 |
| `Security` | 不可信文件安全校验：ZIP 炸弹、重复条目、路径穿越、宏、XXE、图片 magic 白名单、**危险公式闸（DDE/XLM/外带）** |
| `Exception\*` | 语义异常体系：`ExcelException`、`InvalidFormatException`、`SecurityViolationException`、`LimitExceededException`、`WriteException`（均继承 `RuntimeException`） |

共享组件：`zxf\Utils\Office\Detector`（Excel 与 Word 两侧通用的结构级文件类型检测器，零解压）。

---

## 目录

- [设计原则](#设计原则)
- [快速开始（统一门面）](#快速开始统一门面)
- [Excel 门面 API](#excel-门面-api)
- [Import 读取](#import-读取)
  - [基础读取与选项](#基础读取与选项)
  - [返回数据结构](#返回数据结构)
  - [流式迭代（低内存）](#流式迭代低内存)
  - [只读元数据](#只读元数据)
  - [公式与共享公式](#公式与共享公式)
  - [三种图片机制](#三种图片机制)
- [Export 导出](#export-导出)
  - [快捷接口与链式接口](#快捷接口与链式接口)
  - [三种导出方式怎么选](#三种导出方式怎么选)
  - [图片导出与双端兼容](#图片导出与双端兼容)
  - [工作表选项全表](#工作表选项全表)
  - [全局选项](#全局选项)
  - [样式预设与细粒度样式](#样式预设与细粒度样式)
  - [表格对象与高级特性示例](#表格对象与高级特性示例)
  - [类型处理与公式注入防护](#类型处理与公式注入防护)
- [Csv 读写](#csv-读写)
- [框架集成（Laravel / ThinkPHP / 原生）](#框架集成laravel--thinkphp--原生)
- [文件类型判定](#文件类型判定v21-新增)
- [Security 安全校验](#security-安全校验)
- [性能与内存](#性能与内存)
- [异常体系](#异常体系)
- [完整示例与已知限制](#完整示例与已知限制)

---

## 设计原则

1. **实事求是解析**：按 OOXML 真实结构识别内容，绝不用宽泛属性匹配「猜」图片位置。WPS 与 Microsoft 的图片机制完全不同，分别处理（见[三种图片机制](#三种图片机制)）。
2. **框架无关、开箱即用**：全部接口为纯 PHP 类，不调用任何框架专有函数；下载响应在运行时探测 Laravel / ThinkPHP 并返回其原生响应对象，未检测到框架时降级为原生输出。
3. **安全优先**：所有来自文件的外部输入（ZIP 条目、XML、图片字节、文件名、HTTP 头）都经过白名单校验，危险内容一律拒绝或跳过，绝不落盘为可执行脚本。
4. **资源可控**：源文件大小、解压总量、压缩比、重复条目、行列数、单元格数、网格面积、图片数量、输出体积均有上限，防止 ZIP 炸弹与稀疏远坐标构造导致的内存耗尽。
5. **精度无损**：日期按墙上时钟计算（不受时区偏移影响），大整数与高精度浮点按字符串原生转换，避免 `float` 中转丢精度。

---

## 快速开始（统一门面）

```php
use zxf\Utils\Office\Excel\Excel;
use zxf\Utils\Office\Excel\Style;

// 1. 一行式读取（自动识别 .xlsx / .xlsm / .csv）
$data = Excel::read('/path/报表.xlsx', ['image_path' => '/path/uploads/excel']);
$rows = $data['Sheet1']['rows'];          // 0 起始二维数组
$images = $data['Sheet1']['images'];      // 单元格图片信息
$merges = $data['Sheet1']['merges'];      // 合并单元格区域

// 2. 一行式写入（图片嵌入单元格内）
Excel::write('/path/报表.xlsx', [
    '资产清单' => [
        'rows' => [['名称', '数量', '照片'], ['笔记本', 3, null]],
        'merge' => ['A1:C1'],
        'styles' => ['A1:C1' => Style::header()],
        'images' => ['C2' => '/Users/aha/图片/8.png'],
    ],
    '汇总' => [['合计', 3]],
]);

// 3. 浏览器下载（Laravel / ThinkPHP 中直接 return 即可）
return Excel::download('资产清单.xlsx', ['资产清单' => $rows]);

// 4. 大文件流式逐行读取（内存约 O(1) 行）
foreach (Excel::iterate('/path/百万行.xlsx', ['row_range' => '1:1000']) as $row) {
    // 处理单行
}

// 5. 格式互转
Excel::toCsv('/path/报表.xlsx', '/path/报表.csv', 'Sheet1');
Excel::fromCsv('/path/报表.csv', '/path/报表.xlsx');

// 6. 零配置快速导出 + 明细聚合透视
Excel::quick('/path/订单.xlsx', $rows);            // 首行表头 + auto 列宽 + 冻结 + 筛选
$report = Excel::pivot($rows, ['客户'], [          // 明细 → 分组汇总（纯 PHP 聚合）
    '总金额' => ['column' => '金额', 'func' => 'sum'],
    '单数'   => ['column' => '金额', 'func' => 'count'],
]);
Excel::write('/path/客户汇总.xlsx', $report);
```

---

## Excel 门面 API

| 方法 | 说明 |
|---|---|
| `Excel::read(string $path, array $options = []): array` | 读取全部工作表，返回 `[工作表名 => 工作表结构]` |
| `Excel::rows(string $path, int\|string $sheet = 0, array $options = []): array` | 读取指定工作表二维行数组 |
| `Excel::sheetNames(string $path, array $options = []): array` | 读取工作表名称列表 |
| `Excel::iterate(string $path, array $options = []): Generator` | 流式逐行迭代（低内存） |
| `Excel::meta(string $path, array $options = []): array` | 仅读工作簿/工作表元信息，不解析单元格正文 |
| `Excel::write(string $path, array $sheets, array $options = []): string` | 写入 xlsx 文件 |
| `Excel::download(string $fileName, array $sheets, array $options = []): object` | 生成下载响应（自动适配框架） |
| `Excel::binary(array $sheets, array $options = []): string` | 生成 xlsx 二进制字符串 |
| `Excel::builder(): Export` | 获取链式构建器 |
| `Excel::reader(?string $path = null, ?Security $security = null): Import` | 获取分步读取器 |
| `Excel::response(string $binary, string $fileName, string $contentType): object` | 构建通用下载响应 |
| `Excel::convert(string $source, string $target, array $options = []): string` | xlsx ↔ csv 互转 |
| `Excel::toCsv(...)` / `Excel::fromCsv(...)` | 便捷格式转换 |
| `Excel::detectFormat(string $path): string` | 检测格式：`xlsx` / `xlsm` / `csv`（扩展名快速路径 + Detector 结构兜底） |
| `Excel::isExcel(string $path, bool $allowCsv = true): bool` | **结构级判定是否表格** |
| `Excel::inspect(string $path, array $options = []): array` | 完整结构报告（透传 `Detector::detect`，永不抛异常） |
| `Excel::quick(string $path, array $rows, string $sheet = 'Sheet1', array $options = []): string` | **一行式快速导出** |
| `Excel::pivot(array $rows, array $groupBy, array $metrics, string $sheet = '数据透视'): array` | **明细聚合透视** |

---

## Import 读取

### 基础读取与选项

```php
use zxf\Utils\Office\Excel\Import;

$data = Import::read('/path/data.xlsx', [
    'image_path' => '/path/uploads/excel',   // 图片保存目录（留空则不落盘）
    'image_namer' => fn ($sheet, $row, $col, $colLetter, $ext, $info) => "img_{$row}_{$col}.{$ext}",
    'date_format' => 'Y-m-d H:i:s',          // 日期输出格式
    'replace_image_value' => true,           // 用图片路径替换 DISPIMG 公式
    'include_image_data' => true,            // 是否在图片信息中返回二进制
    'include_styles' => false,               // 是否返回单元格样式明细
    'include_formulas' => true,              // 是否返回 formula_cells（含共享公式展开）
    'sheets' => ['Sheet1', 2],               // 仅读取指定工作表（名称或 0 起始序号）
    'row_range' => '1:100',                  // 行范围过滤（1 起始闭区间，也支持 [1,100]）
    'column_range' => 'A:C',                 // 列范围过滤（字母或 0 起始 [0,2]）
    'max_read_rows' => 1000,                 // 单表最大读取行数
    'max_rows' => 1048576,                   // 坐标行上限
    'max_columns' => 16384,                  // 坐标列上限
    'max_cells' => 2000000,                  // 单元格总数上限
    'max_grid_cells' => 5000000,             // 规整后网格元素数上限
    'security' => ['max_source_size' => 20 * 1024 * 1024], // Security 实例或选项
    // 危险公式闸：默认高危 DDE/XLM/命令管道拒绝整个文件；
    // 放行传 ['reject_dangerous_formulas' => false]，命中明细见返回 dangerous_formulas
]);

// 分步读取（复用同一个 ZipArchive，适合多次取表）
$reader = Import::make('/path/data.xlsx')->setImageSavePath('/path/uploads/excel');
$names  = $reader->getSheetNames();
$first  = $reader->getSheetData(0);
$reader->close();
```

### 返回数据结构

```php
[
    'Sheet1' => [
        'name' => 'Sheet1',                 // 工作表名
        'index' => 0,                       // 工作表序号
        'target' => 'xl/worksheets/sheet1.xml',
        'rows' => [                         // 0 起始二维数组，空位补 null
            ['标题', '数量', '金额'],
            ['苹果', 2, 7.0],
        ],
        'formulas' => ['C2' => 'B2*3.5'],   // 单元格坐标 => 公式（含共享公式展开）
        'formula_cells' => [                // include_formulas=true 时提供
            'C2' => ['formula' => 'B2*3.5', 'value' => 7.0],
        ],
        'images' => [                       // 三种机制统一归一化的图片信息
            [
                'cell' => 'B4', 'row' => 4, 'col' => 2,
                'source' => 'wps' | 'office' | 'ms_richvalue',
                'path' => '/path/uploads/excel/...',
                'data' => '...二进制...', 'mime' => 'image/png', 'extension' => 'png', 'size' => 12345,
            ],
        ],
        'merges' => ['A1:C1'],
        'max_row' => 2, 'max_col' => 3,
        // 高级元信息（始终返回）
        'hyperlinks' => ['A2' => 'https://example.com'],
        'comments' => ['C2' => '审核说明'],
        'validations' => [...], 'conditional_formats' => [...],
        'row_heights' => [1 => 30.0], 'col_widths' => ['A' => 20.0],
        'hidden_rows' => [], 'hidden_cols' => [],
        'tab_color' => null, 'protected' => false, 'protection_password' => null,
        'print_titles' => null, 'print_area' => null,
        'page_orientation' => null, 'fit_to_width' => null, 'fit_to_height' => null,
        'paper_size' => null, 'autofilter' => null, 'freeze_panes' => 'A2',
        'header_footer' => [], 'print_options' => [], 'outline_rows' => [], 'outline_cols' => [],
        'tables' => [], 'cell_styles' => [], // cell_styles 需 include_styles=true
        //  危险公式报告（仅命中 medium 级或放行 high 级时出现）
        'dangerous_formulas' => ['A1' => ['level' => 'medium', 'reason' => '外带/远程数据函数', 'formula' => 'WEBSERVICE(...)']],
    ],
]
```

### 流式迭代（低内存）

`iterate()` 通过 `zip://` 流直接交给 `XMLReader`，无需把整份 sheet XML 装入内存。

```php
$reader = Import::make('/path/huge.xlsx');

// 默认：yield 0 起始二维行数组
foreach ($reader->iterate(0, [
    'row_range' => '1:10000',
    'column_range' => 'A:F',
    'max_read_rows' => 5000,
]) as $rowIndex => $cells) {
    // ...
}

// 带行号与公式：yield ['row' => 0起始行号, 'cells' => [...], 'formulas' => [...]]
foreach ($reader->iterate('销售表', ['with_meta' => true, 'formulas' => true]) as $item) {
    echo $item['row'], ': ', count($item['cells']), ' 列';
}
$reader->close();
```

> 说明：流式迭代专注单元格数据；需要图片、合并单元格与完整元信息时使用 `read()` / `getSheetData()`。

### 只读元数据

`meta()` 使用 `XMLReader` 跳过 `sheetData` 单元格子树，适合大文件预览与结构检查：

```php
$meta = Excel::meta('/path/huge.xlsx');
// [
//   'format' => 'xlsx', 'sheet_count' => 3,
//   'sheets' => [['name'=>'Sheet1','state'=>'visible','dimension'=>'A1:Z1000',
//                 'merges'=>[...],'autofilter'=>'A1:Z1','freeze_panes'=>'A2',
//                 'header_footer'=>[...],'paper_size'=>9,'tables'=>['rIdTable1'], ...]],
//   'defined_names' => [...], 'properties' => [...],
// ]
```

### 公式与共享公式

普通公式始终出现在 `formulas` 映射；`include_formulas => true` 时额外返回 `formula_cells`（含公式与缓存值），并自动按行列偏移展开 OOXML 共享公式（`t="shared"` + `si`），保留 `$` 绝对引用与带引号工作表名。

### 三种图片机制

读取严格按三种真实 OOXML 机制分别处理，互不混用：

| 来源 | 识别链路 | `source` 值 |
|---|---|---|
| WPS 单元格图片 | `=_xlfn.DISPIMG("ID_xxx",1)` → `xl/cellimages.xml` → `xl/_rels/cellimages.xml.rels` → `xl/media` | `wps` |
| Microsoft 365「置入单元格」 | `t="e" vm="N"` → `xl/metadata.xml` → `xl/richData/*` → `xl/media` | `ms_richvalue` |
| 传统浮动图片 | `xl/drawings/drawingN.xml` 的 `oneCellAnchor` / `twoCellAnchor` → `xl/media` | `office` |

图片默认按「工作表名_行号_列号.扩展名」保存到 `image_path`；可通过 `setImageNamer()` 自定义命名。扩展名由 magic bytes 判定，拒绝 SVG / WMF / EMF 等可携带主动内容的格式。

---

## Export 导出

### 快捷接口与链式接口

```php
use zxf\Utils\Office\Excel\Export;
use zxf\Utils\Office\Excel\Style;

// 一行式：数组声明
Export::saveAs('/path/out.xlsx', [
    '数据' => [
        'rows' => [['姓名', '金额', '日期', '照片'], ['张三', 1250.5, new DateTimeImmutable('2026-01-02'), null]],
        'merge' => ['A1:D1'],
        'styles' => ['A1:D1' => Style::header(), 'B2:B10' => Style::currency()],
        'images' => ['D2' => '/Users/aha/图片/8.png'],
    ],
], ['image_mode' => Export::IMAGE_MODE_EXCEL]);

// 链式构建
Export::make()
    ->setImageMode(Export::IMAGE_MODE_WPS)
    ->setFileName('资产清单.xlsx')
    ->setProperties(['title' => '资产清单', 'company' => '我司'])
    ->setDefinedNames(['单价区' => '资产!$C$2:$C$100'])
    ->addSheet('资产', $rows, ['freeze' => 'A2', 'autofilter' => 'A1:D100'])
    ->save('/path/out.xlsx');

// 浏览器下载 / 二进制
Export::downloadAs('导出.xlsx', ['Sheet1' => $rows]);
$binary = Export::binary(['Sheet1' => $rows]);
```

### 三种导出方式怎么选

| 常量 | 机制 | Microsoft Office | WPS | 单元格内嵌 |
|---|---|---|---|---|
| `IMAGE_MODE_EXCEL`（默认） | Microsoft 365 richValue「置入单元格」 | 365/2024 原生单元格内嵌；旧版显示 `#VALUE!` 兜底 | 建议改用 `wps` 模式 | ✅ |
| `IMAGE_MODE_WPS` | `=_xlfn.DISPIMG("ID_xxx",1)` + `cellimages.xml` | 不识别 DISPIMG | WPS 原生单元格内嵌 | ✅ |
| `IMAGE_MODE_DRAWING` | 标准 `oneCellAnchor` drawing | 全版本可见 | 全版本可见 | ❌（浮动于单元格上方） |

> **实事求是说明**：内嵌图片（Excel / WPS 模式）每个单元格仅能承载 1 张图片；同一单元格配置多张图片时请显式使用 `IMAGE_MODE_DRAWING`，否则会明确抛出异常以避免静默丢图。跨 WPS 与 Office 双端且必须显示图片时，使用 `IMAGE_MODE_DRAWING` 最稳妥。

### 图片导出与双端兼容

极简写法与完整写法：

```php
'images' => [
    'C2' => '/Users/aha/图片/8.png',                                    // 极简：路径
    'D2' => ['path' => '/Users/aha/图片/11.jpg', 'width' => 96, 'height' => 64, 'alt' => '说明'],
    'E2' => ['data' => file_get_contents('/Users/aha/图片/logo.png')],  // 二进制
    'F2' => ['path' => '/Users/aha/图片/blog-3.jpg', 'offset_x' => 10, 'offset_y' => 5, 'scale' => 0.8],
    // drawing 模式下支持同单元格多图：
    'G2' => ['/Users/aha/图片/logo.jpg', '/Users/aha/图片/logo.png'],
],
```

通过 `addImage()` / `addImageData()` 也可给最后添加的工作表追加图片。图片经 magic 白名单校验、SHA-256 去重、单图 10MB / 总数 100 上限保护。

### 工作表选项全表

| 选项 | 类型 | 说明 |
|---|---|---|
| `merge` | array | 合并区域，如 `['A1:D1','A2:A5']` |
| `widths` | array\|string | 列宽，如 `['A'=>20,'B:C'=>30]` 或 `[20,30]`；值可为 `['width'=>20,'hidden'=>true,'outlineLevel'=>1]`；**`'auto'` 整表按内容自适应列宽，单列也可 `'A'=>'auto'`** |
| `rowHeights` | array | 行高，如 `[1=>30,'2:5'=>22]` |
| `header` | bool | 首行加粗 |
| `freeze` | string | 冻结窗格，如 `'A2'`、`'B2'` |
| `autofilter` | string\|bool | 自动筛选区域，如 `'A1:D10'`；**`true` 自动取全数据区** |
| `formulas` | bool\|array | `true` 把 `=` 开头字符串写为公式；或映射 `['C2'=>'B2*2','D2'=>['formula'=>'SUM(C2:C10)','value'=>20]]` |
| `cellTypes` | array | 显式单元格类型：`text` / `inlineStr` / `number` / `boolean` / `date` / `formula` / `error` |
| `images` | array | 单元格图片（见上） |
| `styles` | array | 区域样式映射，如 `['A1:F1'=>Style::header()]` |
| `numberFormats` | array | 数字格式映射，如 `['C2:C10'=>'#,##0.00']` |
| `conditionalFormats` | array | 条件格式规则（cellIs / containsText / expression / top10 / duplicateValues / colorScale / dataBar / iconSet） |
| `dataValidations` | array | 数据验证规则（含 errorStyle / error / prompt 等） |
| `hyperlinks` | array | 超链接，如 `['A2'=>'https://example.com']` 或内部锚点 `['A2'=>'#Sheet1!A1']` |
| `comments` | array | 单元格批注，如 `['C2'=>'审核说明']` |
| `hiddenRows` / `hiddenCols` | array\|string | 隐藏行列，如 `[5,6]` 或 `'5:6'` / `'D:E'` |
| `hidden` | bool | 隐藏工作表 |
| `tabColor` | string | 工作表标签颜色（6 位 RGB） |
| `protect` | bool\|string | 工作表保护，true 或密码字符串 |
| `printTitleRows` | string | 打印重复标题行，如 `'1:1'` |
| `printArea` | string | 打印区域，如 `'A1:F20'` |
| `pageOrientation` | string | `'portrait'` 或 `'landscape'` |
| `fitToWidth` / `fitToHeight` | int | 适应页宽/页高页数 |
| `paperSize` | int | 纸张大小（9 = A4） |
| `scale` | int | 打印缩放百分比（10~400） |
| `firstPageNumber` / `pageOrder` | int / string | 起始页码 / `'downThenOver'` 或 `'overThenDown'` |
| `printOptions` | array | `horizontalCentered` / `verticalCentered` / `gridLines` / `headings` |
| `pageMargins` | array | `left` / `right` / `top` / `bottom` / `header` / `footer`（英寸） |
| `headerFooter` | array | `oddHeader` / `oddFooter` / `evenHeader` / `evenFooter` / `firstHeader` / `firstFooter` / `differentOddEven` / `differentFirst` |
| `breakRows` / `breakCols` | array | 手动分页符，如 `[20]` 或 `['D']` |
| `outline` | array | 分组大纲：`['rows'=>[['range'=>'2:5','level'=>1,'collapsed'=>true]], 'cols'=>[['range'=>'B:C','level'=>1]], 'summaryBelow'=>true]` |
| `showGridLines` / `zoomScale` / `rtl` / `tabSelected` | bool/int | 视图选项 |
| `defaultRowHeight` / `defaultColWidth` | float | 默认行高/列宽 |
| `tables` | array | Excel 表格对象（ListObject），见下方示例 |

### 全局选项

传给 `Export::saveAs()` / `Export::binary()` / `Excel::write()` 的 `$options`：

| 选项 | 说明 |
|---|---|
| `image_mode` | `excel` / `wps` / `drawing` |
| `file_name` | 下载默认文件名 |
| `creator` | 文档作者 |
| `properties` | `title` / `subject` / `creator` / `keywords` / `description` / `category` / `contentStatus` / `company` / `manager` |
| `defined_names` | 工作簿级定义名称，如 `['税率' => 'Sheet1!$B$2']` |
| `calc_mode` / `full_calc_on_load` | 公式计算模式 `auto` / `manual` 与打开时是否重算 |
| `max_cells` / `max_bytes` | 输出单元格数与文件字节上限 |

### 样式预设与细粒度样式

`Style` 提供 `header()`、`title()`、`total()`、`zebra()`、`bordered()`、`currency()`、`percent()`、`date()`、`dateTime()`、`text()` 与 `zebraRows()`，以及 `FORMAT_*` 数字格式常量。

区域样式支持键：
`bold`、`italic`、`strike`、`underline`、`font`、`font_size`、`color`、`fill`、`format`、`align`、`valign`、`wrap`、`indent`、`rotation`、`shrinkToFit`、`border`、`border_style`、`border_color`、`border_sides`。

```php
'styles' => [
    'A1:D1' => Style::header(),
    'B2:B100' => Style::currency(),
    'C2:C100' => ['format' => Style::FORMAT_PERCENT, 'align' => 'right'],
    'A2:D2' => ['border' => true, 'border_style' => 'medium', 'border_color' => '4472C4'],
    'A3' => ['underline' => 'double', 'strike' => true, 'indent' => 1, 'rotation' => 45],
    'A4' => ['border_sides' => ['top' => ['style' => 'thick', 'color' => 'FF0000'], 'bottom' => false]],
] + Style::zebraRows('A', 'D', 2, 100),
```

### 表格对象与高级特性示例

```php
Excel::write('/path/report.xlsx', [
    '销售明细' => [
        'rows' => $rows,
        'tables' => [[
            'name' => 'SalesTable',
            'ref' => 'A1:E50',
            'style' => 'TableStyleMedium2',
            'banded_rows' => true,
            'filter_button' => true,
            'columns' => ['订单号', '客户', '金额', '数量', '日期'],
        ]],
        'headerFooter' => ['oddHeader' => '&C销售报表', 'oddFooter' => '&R第 &P / &N 页'],
        'printOptions' => ['horizontalCentered' => true, 'gridLines' => true],
        'pageMargins' => ['left' => 0.5, 'right' => 0.5],
        'paperSize' => 9,
        'breakRows' => [30],
        'outline' => ['rows' => [['range' => '2:10', 'level' => 1, 'collapsed' => true]]],
        'conditionalFormats' => [
            ['range' => 'C2:C50', 'type' => 'dataBar', 'color' => '638EC6'],
            ['range' => 'D2:D50', 'type' => 'colorScale', 'colors' => ['F8696B', 'FFEB84', '63BE7B']],
            ['range' => 'C2:C50', 'type' => 'top10', 'rank' => 5, 'fill' => 'C6EFCE'],
            ['range' => 'C2:C50', 'type' => 'iconSet', 'iconSet' => '3TrafficLights1'],
            ['range' => 'A2:A50', 'type' => 'duplicateValues', 'fill' => 'FFC7CE'],
            ['range' => 'C2:C50', 'type' => 'expression', 'formula' => 'C2>1000', 'color' => 'FF0000'],
        ],
        'dataValidations' => [[
            'range' => 'D2:D50', 'type' => 'whole', 'operator' => 'between',
            'formula1' => '1', 'formula2' => '100', 'errorStyle' => 'stop',
            'errorTitle' => '输入无效', 'error' => '数量须为 1~100 的整数',
            'promptTitle' => '提示', 'prompt' => '请输入整数',
        ]],
    ],
], [
    'properties' => ['title' => '销售报表', 'company' => '示例公司', 'keywords' => ['销售', '报表']],
    'defined_names' => ['金额列' => '销售明细!$C$2:$C$50'],
    'calc_mode' => 'auto',
]);
```

### 类型处理与公式注入防护

- `DateTimeInterface` → Excel 1900 日期序列号（自动带日期格式，不受时区影响）
- `bool` → `t="b"`；`int` / `float` → 数值（json_encode 无损往返）
- 字符串默认写为共享字符串 `t="s"`；**以 `=` / `+` / `-` / `@` 开头的用户输入不会被解释为公式**（防 CSV/公式注入），只有显式 `formulas => true` 或 `formulas` 映射、`cellTypes` 指定 `formula` 时才生成 `<f>`
- ** 写出闸**：上述三条显式公式路径仍会经 `guardFormulaSafety` 检查，高危公式（DDE / XLM 宏函数 / 命令管道 / WEBSERVICE+FILTERXML 组合）**直接抛 `WriteException` 拒绝写出**；medium 级外带函数（单用 WEBSERVICE / RTD 等）放行并计入 `ExcelExport::flaggedFormulas()` 供审计
- `NAN` / `INF` 降级为 `#NUM!` 错误单元格，避免文件损坏
- **公式计算与缓存值**：所有 `<f>` 公式单元格均由内置 `Formula` 引擎自动计算并写入真实 `<v>` 缓存值（按结果设置 `t="str"` / `t="b"` / `t="e"`），不再出现空缓存或公式表达式字符串；导入时优先使用文件已有缓存值，缺失/泄漏时自动求值补全（含共享公式与跨表引用）。可通过 `evaluate_formulas => false` 关闭

---

## Csv 读写

```php
use zxf\Utils\Office\Excel\Csv;

// 自动识别 UTF-8 BOM / GB18030、分隔符（, ; TAB |）、RFC 4180 引号与字段内换行
$rows = Csv::rows('/path/data.csv');
foreach (Csv::iterate('/path/large.csv') as $row) { /* 低内存 */ }
$sheet = Csv::read('/path/data.csv', ['sheet_name' => '导入数据']);

// 写入（默认带 UTF-8 BOM 以兼容 Excel/WPS 直接打开中文；默认防公式注入）
Csv::write('/path/out.csv', $rows, [
    'delimiter' => ',',
    'bom' => true,
    'escape_formula' => true,  // = + - @ 开头文本前置 ' 防止打开时执行公式
]);
```

> `Excel::read()` / `Excel::iterate()` / `Excel::rows()` / `Excel::meta()` / `Excel::convert()` 均自动识别 `.csv` 并统一数据结构。

---

## 框架集成（Laravel / ThinkPHP / 原生）

类库本身**零框架依赖**，在任意框架中直接 `use` 即可；下载场景可直接返回框架响应对象：

```php
// Laravel 控制器
use zxf\Utils\Office\Excel\Excel;

public function export()
{
    return Excel::download('报表.xlsx', ['Sheet1' => $rows]);
}

public function import(\Illuminate\Http\Request $request)
{
    $data = Excel::read($request->file('file')->getRealPath());
    return response()->json($data);
}
```

```php
// ThinkPHP 控制器
use zxf\Utils\Office\Excel\Excel;

public function export()
{
    return Excel::download('报表.xlsx', ['Sheet1' => $rows]);
}
```

`Response::make()` 运行时探测 `Illuminate\Http\Response` / `think\Response`，命中则返回框架原生响应；否则返回 `Response` 值对象，调用 `->send()` 即发送标准下载头（含 RFC 5987 UTF-8 文件名、禁止头注入）。CLI 环境自动落盘到系统临时目录并在 STDERR 提示路径，避免二进制污染终端。

---

## Security 安全校验

```php
use zxf\Utils\Office\Excel\Security;

$security = new Security([
    'max_source_size' => 20 * 1024 * 1024,        // 源文件上限 20MB
    'max_uncompressed_size' => 100 * 1024 * 1024, // 解压后总量上限
    'max_compression_ratio' => 200,               // 单条目压缩比上限（带 1MB 绝对门槛）
    'max_entries' => 10000,                       // ZIP 条目数上限
    'max_xml_size' => 20 * 1024 * 1024,           // 单个 XML 上限
    'max_image_size' => 10 * 1024 * 1024,         // 单张图片上限
    'max_images' => 500,                          // 图片数量上限
    'reject_macros' => true,                      // 拒绝 vbaProject.bin（默认 true）
    'reject_external_links' => false,             // 默认放行但不解析/访问；严格场景设 true
    'reject_dangerous_formulas' => true,          // 高危公式闸（DDE/XLM/命令管道，默认 true，）
    'reject_external_formulas' => false,          // medium 外带函数（WEBSERVICE 等）默认记录不拒绝
]);

$data = Excel::read('/path/upload.xlsx', ['security' => $security]);
```

已实现的防护：ZIP 炸弹（体积/总量/压缩比）、重复 ZIP 条目、路径穿越、绝对路径、NUL 字节（PHP 8.6 兼容）、宏/嵌入对象/ActiveX/可执行脚本扩展名、XXE / DTD / Billion Laughs（DOM 与 XMLReader 双通道显式拒绝）、图片 magic 白名单（PNG/JPEG/GIF/BMP/WebP，拒绝 SVG/WMF/EMF）、下载头注入、公式/CSV 注入、落盘文件名清洗与危险扩展名改 `.bin`、**危险公式闸**、**保存路径扩展名白名单**、**落盘文件守卫**。

---

## 嵌入附件与 WPS 图片兼容性修复

### 1. WPS 单元格内嵌图片不显示的根因修复

WPS 的「嵌入单元格」图片链路为五段，缺一不可：

```
单元格 =_xlfn.DISPIMG("ID_xxx",1)
  → xl/cellimages.xml（etc:cellImage / xdr:cNvPr@name / a:blip@r:embed）
  → xl/_rels/cellimages.xml.rels
  → xl/media/imageN.*
  → xl/_rels/workbook.xml.rels 中的 <Relationship Type="http://www.wps.cn/officeDocument/2020/cellImage" Target="cellimages.xml"/>
```

 之前仅写了 `[Content_Types].xml` Override 与 `cellimages.xml.rels`，**缺少最后一条工作簿私有关系**，
WPS 打开时会把 `cellimages.xml` 当作孤立部件丢弃，导致图片全部不显示。 已补齐，并严格对齐
WPS 原生样本（`cNvPr@descr` 与 `@name` 同为图片 ID、`a:blip` 仅带 `r:embed`、`a:off` 归零）。

### 2. 嵌入附件（OLE Package）

```php
use zxf\Utils\Office\Excel\Export;
use zxf\Utils\Office\Excel\Import;

Export::make()
    ->addSheet('附件清单', [['编号', '附件'], [1, null]])
    ->addAttachment('B2', '/data/合同.pdf')
    ->addAttachment('B3', ['path' => '/data/清单.csv', 'name' => '报价清单.csv'])
    ->save('/data/带附件.xlsx');

$data = Import::read('/data/带附件.xlsx', [
    'attachments'       => true,      // opt-in：默认拒绝 xl/embeddings/*
    'attachment_binary' => true,
    // 'attachment_path' => '/data/extracted', // 落盘强制 0444
]);
print_r(Import::attachments('/data/带附件.xlsx')); // 扁平清单
```

`addAttachment()` 仅接受文档/文本/图片白名单（≤ 20MB），在锚点单元格绘制 VML 图标；导入侧仅只读提取，
绝不执行附件内容。代码文件预筛请使用 `zxf\Utils\Office\Detector::isCodeFile($path)`。

## 落盘文件安全

「导出文件保存到服务器」是典型的文件落地风险场景（落点可控 → webshell 执行 /
覆盖系统文件 / 计划任务驻留）。`FileGuard` 提供三道防线，**两侧 `save()` /
`saveCli()` 已默认接入，无需业务代码改动**：

```php
use zxf\Utils\Office\FileGuard;

// ① 系统关键目录写保护（save/saveCli 内部自动执行）：
//    /etc /usr /bin /boot /System C:\Windows… 一律拒绝（realpath 归一防 .. 逃逸，
//    /var/www 等网站数据目录豁免）
Excel::write('/etc/cron.d/evil.xlsx', $sheets);   // → WriteException 拒绝

// ② 落盘权限收紧（save/saveCli 内部自动执行）：写后即 chmod 0444——
//    可访问（下载/预览）但绝无任何执行位，即便目录被误配为脚本目录也不可执行
Excel::write('/data/out.xlsx', $sheets);          // 落盘后权限恒为 0444

// ③ 上传/导出目录一次性加固：生成 Apache .htaccess（幂等标记块）+ 占位
//    index.html，并返回等效 nginx 片段交运维粘贴
$result = FileGuard::protectUploadDir('/data/www/storage/exports');
// ['directory' => …, 'htaccess' => true, 'index' => true, 'nginx' => 'location ^~ …']
echo $result['nginx'];
// 健康检查
FileGuard::isProtected('/data/www/storage/exports');  // true
```

`.htaccess` 加固内容：`php_flag engine off` + 脚本后缀（php/phtml/phar/cgi/pl/py/jsp/asp/sh/exe…）`Require all denied` + `SetHandler none` + Office 文档强制 `Content-Disposition: attachment` 与 `nosniff`；重复调用只更新标记块、保留目录内既有自定义规则。

---

## 文件类型判定

`Excel::isExcel()` / `Excel::inspect()` 委托共享检测器 `zxf\Utils\Office\Detector`，
**基于内容结构判定，不信任扩展名**，零解压（仅读文件头 16 字节 + ZIP 中央目录），
单次调用内存峰值恒定 KB 级：

```php
use zxf\Utils\Office\Excel\Excel;
use zxf\Utils\Office\Detector;

Excel::isExcel('/tmp/upload.bin');          // true：无扩展名但内部有 xl/workbook.xml
Excel::isExcel('/tmp/data.csv');            // true：文本表格（allowCsv=false 可关闭）
Excel::isExcel('/tmp/word.xlsx');           // false：扩展名 xlsx 但内部是 word/document.xml
Excel::inspect('/tmp/mystery');             // 完整结构报告（永不抛异常）：
// ['kind' => 'xlsm',      // xlsx/xlsm/docx/docm/pptx/encrypted/zip/ole/rtf/text/binary/missing/…
//  'components' => ['[Content_Types].xml','xl/workbook.xml','xl/vbaProject.bin'],
//  'size' => 10240, 'extension' => 'zip',
//  'obfuscated' => false, // 命中 foreign magic（PE/ELF/PNG…改名 Office 扩展名）
//  'encrypted' => false,  // EncryptedPackage 部件（受密码保护）
//  'dangerous' => false]  // 可执行载体伪装成 Office 扩展名 → 高危

// Detector 也可直接使用（Word 侧为 Word::isWord / Word::inspect）
Detector::isSpreadsheet('/tmp/report');     // 结构是表格
```

三层判定链：magic bytes（PK / D0CF11E0 / `{\rtf` / PE / ELF / Mach-O）→
ZIP 中央目录条目特征（规范位置 `xl/workbook.xml`，拒绝任意目录同名干扰）→
ZipArchive 回退（CD 偏移篡改 / Zip64）。`detectFormat()` 对无扩展名 / 未知
扩展名文件先走本判定链再路由解析；两侧 Security 均放行"无扩展名"文件交由
主部件校验兜底（伪造 PK 头、空 zip、内容错配仍会拒绝）。

---

## 性能与内存

实测基准（PHP 8.5，5 万行 × 4 列，含 DateTime）：

| 操作 | 耗时 | 文件体积 | 峰值内存 |
|---|---|---|---|
| `Export` 导出 | 0.557s | 1.18 MB | 55.03 MB |
| `Excel::read()` 全量读取 | 0.780s | — | 67.27 MB |
| `Excel::iterate()` 流式迭代 | 0.749s | — | **14.28 MB**（降约 79%） |

优化措施：`zip://` + `XMLReader` 流式迭代、逐工作表增量写入 ZIP、一次性 XPath 取单元格、区域边界解析缓存、共享字符串/样式/dxfs/图片字节去重、及时释放 DOM 树、图片读取前体积预检。

---

## 异常体系

```php
use zxf\Utils\Office\Excel\Exception\ExcelException;
use zxf\Utils\Office\Excel\Exception\InvalidFormatException;
use zxf\Utils\Office\Excel\Exception\LimitExceededException;
use zxf\Utils\Office\Excel\Exception\SecurityViolationException;
use zxf\Utils\Office\Excel\Exception\WriteException;

try {
    $data = Excel::read($uploadedFile);
} catch (SecurityViolationException $e) {
    // 恶意文件 / ZIP 炸弹 / XXE / 宏
} catch (LimitExceededException $e) {
    // 超出行数、单元格数、体积或图片数量上限
} catch (InvalidFormatException $e) {
    // 格式错误、文件损坏
} catch (ExcelException $e) {
    // 其他表格异常
}
```

所有异常均继承 `RuntimeException`，兼容既有 `catch (RuntimeException)` 代码。

---

## 完整示例与已知限制

- 可运行示例：`examples.php`（`php src/Office/Excel/examples.php`，覆盖全部核心与高级能力）
- 单元测试：`tests/Unit/ExcelRoundTripTest.php`、`tests/Unit/ExcelSecurityTest.php`（`php tests/run.php --filter=Excel`）

**已知限制（实事求是）**：
1. 不支持老式 `.xls`（BIFF8），请使用 `.xlsx` / `.xlsm` / `.csv`。
2. 内嵌图片模式下每个单元格仅支持一张图片；多图请用 `IMAGE_MODE_DRAWING`。
3. `IMAGE_MODE_EXCEL`（Microsoft 365 richValue）与 `IMAGE_MODE_WPS`（DISPIMG）分别面向各自原生软件；需要在 WPS 与 Microsoft Office 旧版中均可可靠显示图片时，使用 `IMAGE_MODE_DRAWING`。
4. `openpyxl` 3.1 不解析 richValue / DISPIMG，用它打开内嵌图片版文件时 `_images` 为空属正常现象；本库 `Import` 可完整识别三种来源。
5. 流式 `iterate()` 专注单元格数据，图片与合并单元格请通过 `read()` / `getSheetData()` 获取。
