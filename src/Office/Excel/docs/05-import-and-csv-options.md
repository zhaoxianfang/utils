# 导入与 CSV 选项字典（Excel）

## 一、读取 `$options` 全枚举

| 参数键 | 类型 | 默认值 | 含义与取值说明 |
|---|---|---|---|
| `sheets` | `array|null` | `null` | 指定读取的工作表索引或名称数组，null 表示全部 |
| `header` | `bool` | `false` | 是否把首行作为表头并单独返回 header 键 |
| `limit` | `int` | `0` | 每个工作表最多读取行数，0 不限 |
| `max_rows` | `int` | `0` | 最大行数上限（同 limit 的旧别名） |
| `max_read_rows` | `int` | `0` | 读取行数硬上限 |
| `max_grid_cells` | `int` | `5000000` | 读取网格元素总数上限 |
| `row_range` | `array|null` | `null` | 行范围 [起始行, 结束行]（1 起始） |
| `column_range` | `array|null` | `null` | 列范围 [起始列, 结束列]（1 起始） |
| `formulas` | `bool` | `false` | 是否返回公式原文（默认返回值） |
| `include_formulas` | `bool` | `false` | 是否在结果中附带 formulas 与 formula_cells 映射 |
| `evaluate_formulas` | `bool` | `true` | 缓存值缺失或泄漏为公式表达式时，自动按全工作簿数据求值（支持跨表、共享公式） |
| `evaluate_text_formulas` | `bool` | `false` | 是否把 `=` 开头的纯文本单元格也按白名单公式求值（默认关闭防注入） |
| `with_meta` | `bool` | `false` | 是否附带单元格样式、批注、超链接等元数据 |
| `include_styles` | `bool` | `false` | 是否解析样式表 |
| `include_image_data` | `bool` | `true` | 是否在图片清单中携带二进制 data |
| `image_path` | `string|null` | `null` | 图片落盘目录（0444 只读） |
| `image_namer` | `callable|null` | `null` | 自定义图片命名回调 |
| `replace_image_value` | `bool` | `false` | 是否用图片占位文本替换单元格值 |
| `date_format` | `string` | `Y-m-d H:i:s` | 日期序列号格式化模板 |
| `csv` | `array|null` | `null` | CSV 解析选项：delimiter/encoding/bom 等 |
| `attachments` | `bool` | `false` | 是否 opt-in 解析 xl/embeddings 附件 |
| `attachment_binary` | `bool` | `false` | 附件是否携带二进制 |
| `attachment_path` | `string|null` | `null` | 附件落盘目录（0444 只读） |
| `security` | `Security|array|null` | `null` | 安全校验器实例或选项 |

## 二、安全选项（贯通至 Security）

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
| `reject_external_links` | `bool` | `false` | 是否拒绝 externalLinks 外部链接条目 |
| `reject_dangerous_formulas` | `bool` | `true` | 是否拒绝高危公式（DDE/XLM 命令执行类） |
| `reject_external_formulas` | `bool` | `false` | 是否拒绝外带公式（WEBSERVICE/FILTERXML/RTD，默认仅记录） |

## 三、CSV 读写选项全枚举

| 参数键 | 类型 | 默认值 | 含义与取值说明 |
|---|---|---|---|
| `delimiter` | `string` | `','` | 字段分隔符（单字符） |
| `enclosure` | `string` | `"'"` | 文本包围符（单字符，实际默认双引号） |
| `newline` | `string` | `"\r\n"` | 行结束符 |
| `bom` | `bool` | `true` | 是否写入 UTF-8 BOM（Excel 中文兼容） |
| `escape_formula` | `bool` | `true` | 是否为 = + - @ 开头字段加单引号防 CSV 公式注入 |
| `evaluate_formulas` | `bool` | `false` | 写 CSV 时是否先把 `=` 公式求值为和值再输出（危险公式仍走注入转义） |
| `evaluate_text_formulas` | `bool` | `false` | 读 CSV 时是否把 `=` 开头的纯文本单元格按白名单公式求值 |
| `encoding` | `string|null` | `null` | 读取时字符编码，null 自动探测 UTF-8/GBK |
| `max_source_size` | `int` | `52428800` | CSV 源文件最大字节数 |
| `max_rows` | `int` | `1048576` | 最大行数 |
| `max_field_length` | `int` | `1048576` | 单字段最大字符数 |
| `max_grid_cells` | `int` | `5000000` | 网格元素总数上限 |
| `sheet_name` | `string` | `Sheet1` | CSV 转工作表时的工作表名 |

## 四、`Import::read()` 返回结构全字段

| 顶层键 | 类型 | 含义 |
|---|---|---|
| 工作表名 | array | 每个工作表含 `rows`、`header`、`formulas`、`styles`、`images`、`comments`、`merges`、`autofilter`、`freeze`、`hyperlinks`、`attachments`、`meta` |

### rows 行格式

- `header=false`：`rows[0]` 即首行数据；
- `header=true`：首行拆出为 `header` 键，`rows` 从第二行开始；
- `with_meta=true`：另返回 `cells` 元数据映射（样式、公式、批注、类型）。

### 图片清单字段（三通道统一）

| 字段 | 类型 | 含义 |
|---|---|---|
| `sheet` / `cell` | string | 所在工作表与锚点单元格 |
| `source` | string | 来源通道：`wps_dispimg` / `ms365_incell` / `drawing` |
| `part` | string | 包内媒体路径 |
| `extension` / `mime` / `size` | string/int | magic 校验后的真实格式与字节数 |
| `data` | string | 二进制（仅 `include_image_data=true`） |
| `filename` / `path` | string | 落盘名与路径（仅 `image_path` 设置时，0444 只读） |

## 五、公式求值与缓存值策略（`Formula`）

导出与导入共享 `zxf\Utils\Office\Excel\Formula` 纯 PHP 安全求值引擎（词法分析 + 递归下降语法分析，绝不调用 `eval`）：

- **导出**：`formulas` 映射、`cellTypes => formula`、`formulas => true` 三条入口都会在写入 `<f>` 的同时计算并写入 `<v>` 缓存值，并按结果类型自动设置 `t="str"` / `t="b"` / `t="e"`；Excel / WPS / 预览器及本类库读取器都能直接看到「和值」。
- **导入**：优先采用文件中的有效缓存值（权威且兼容未实现的函数）；当 `<v>` 缺失、为空或退化为 `=SUM(...)` 表达式字符串时，按全工作簿数据求值补全，并自动展开 `t="shared"` 共享公式与跨工作表引用。
- **支持范围**：算术/比较/连接运算符、单元格与区域引用（`A1`、`$A$1`、`'表名'!A1:B5`），以及 80+ 个白名单确定性函数（SUM/AVERAGE/COUNT/SUMIF/SUMIFS/COUNTIF/IF/IFERROR/VLOOKUP/INDEX/MATCH/ROUND/TEXT/CONCAT/DATE 等）。
- **安全边界**：未知函数返回 `#NAME?`；DDE/WEBSERVICE 等特殊公式不参与求值；最大公式长度 8192、最大递归深度 32、最大步数 20000、最大区域 100000 格、循环引用检测全部生效。
- `include_formulas => true` 时返回的 `formula_cells` 同时携带 `formula`（公式原文）与 `value`（计算值），`rows` 始终只放计算结果。

## 六、公式风险分级（`Security::formulaRisk`）

| 级别 | 命中特征 | 默认策略 |
|---|---|---|
| `high` | `DDE(...)`、`DDEAUTO`、`EXEC`/`CALL`/`REGISTER`/`RUN`/`SHELL` 等 XLM 宏函数、系统命令管道、`WEBSERVICE`+`FILTERXML` 组合 | 拒绝（可 `reject_dangerous_formulas=false` 放行） |
| `medium` | `WEBSERVICE`、`FILTERXML`、`RTD`、`MSXML`、`XMLHTTP` 等外带函数 | 仅记录（可 `reject_external_formulas=true` 拒绝） |
| `null` | 安全公式或普通文本 | 放行 |

## 七、代码文件过滤说明

先 `Detector::isCodeFile($path)` 排除 `.php/.js/.py/.sh` 等，再 `Detector::detect($path)` 核验 `xl/workbook.xml` 主部件；`Excel::isExcel()` 内部即按此结构级判定，杜绝扩展名伪装。

## 八、结构化二维数组解析与自定义列名（`Structured`）

直接把上传/导入的表格解析为业务友好的三级结构，不再需要自行处理 0 起始稠密数组：

- 不传 `columns`：`sheet1 => ['title' => '表1', 'rows' => ['row_1' => ['A1' => '...的体测报告单'], 'row_2' => ['A2' => '序号', 'B2' => '姓名', ...], 'row_3' => ['A3' => '1001', 'B3' => '张三', 'C3' => 'file_path/1.jpg', ...]]]`
- 传入按工作表顺序的列名列表 `columns`：上述 `A1/A2/B2/A3/B3/C3` 坐标键依次替换为 `index/index/name/index/name/avatar`，图片单元格自动回填为存储地址。

```php
use zxf\Utils\Office\Excel\Excel;

$data = Excel::structured('/path/体测报告.xlsx', [
    'image_path' => '/path/uploads/excel',      // 单元格图片落盘 0444，并自动回填路径
    'image_url_prefix' => '/uploads/excel',     // 可选：把落盘路径转换为对外 URL
    'columns' => [                              // 按工作表顺序配置列名（1 起始序号或列字母）
        [1 => 'index', 2 => 'name', 3 => 'avatar', 4 => 'gender', 5 => 'age',
         6 => 'height', 7 => 'body_weight', 8 => 'vital_capacity', 9 => 'result'],
        ['A' => 'item', 'B' => 'value'],
    ],
]);
// $data['sheet1']['title'] === '表1'
// $data['sheet1']['rows']['row_3']['avatar'] === '/uploads/excel/表1_3_3.png'
```

| 选项 | 类型/默认 | 含义 |
|---|---|---|
| `columns` | `array` / `[]` | 外层按顺序列表（对应第 1、2… 张表），也支持 `'sheet1'` / `'sheet_1'` 或工作表标题作键；内层键为 1 起始列序号或列字母，值为自定义列名 |
| `image_path` | `string\|null` / `null` | 图片落盘目录；设置后自动启用 `replace_image_value`，把图片路径写入对应单元格 |
| `image_namer` | `callable\|null` / `null` | 自定义图片文件名回调 |
| `image_url_prefix` | `string` / `''` | 把落盘绝对路径转换为对外访问 URL 的前缀 |
| `sheet_prefix` / `row_prefix` / `title_key` | `string` | 默认 `'sheet'`、`'row_'`、`'title'` |
| `skip_empty_rows` | `bool` / `false` | 是否跳过整行无值的行 |
| `keep_null_cells` | `bool` / `false` | 是否保留空单元格的 `null` 值 |
| `cell_key_mode` | `string` / `'auto'` | `auto` 有列名映射时用列名否则用坐标；`coord` 强制坐标；`name` 强制列名 |

未配置列名的单元格回退到 Excel 坐标键（如 `A1`、`C3`）；公式单元格始终输出计算值而非公式表达式。

## 九、VBA 宏静态分析与安全剥离（`Macro`）

默认 `reject_macros=true` 拒绝含 `vbaProject.bin` 的文档；需要审阅或清理 .xlsm 时：

```php
use zxf\Utils\Office\Excel\Excel;
use zxf\Utils\Office\Excel\Macro;

$report = Excel::macroInfo('/path/report.xlsm', ['include_source' => true]);
// has_macro / risk_level(none|low|medium|high) / vba_project / modules / indicators / summary

Excel::stripMacros('/path/report.xlsm', '/path/report_clean.xlsx'); // 输出 0444 只读
```

- 纯只读解析 OLE2 CFB 目录与 MS-OVBA 压缩流，绝不执行 VBA、COM 或 shell。
- 静态特征分级：`high`（Shell/CreateObject/WScript/FileSystemObject/网络外带/动态执行）、`medium`（Auto_Open/Workbook_Open 等自动触发入口、文件读写）、`low`（存在宏项目但无命中特征）。
- `strip()` 同步清理 `vbaProject.bin`、`vbaProjectSignature.bin`、`[Content_Types].xml` 与 `xl/_rels/workbook.xml.rels` 中的宏引用，并改写工作簿主内容类型为标准 `.xlsx`。
