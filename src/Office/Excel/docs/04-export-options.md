# 导出选项字典（Excel）

## 一、顶层/工作表导出 `$options` 全枚举

| 参数键 | 类型 | 默认值 | 含义与取值说明 |
|---|---|---|---|
| `header` | `bool` | `false` | 首行是否为表头（与 rows 同级配置） |
| `widths` | `array|string` | `[]` | 列宽映射；支持 "auto" 整表自适应或单列 "A"=>"auto" |
| `row_heights` | `array` | `[]` | 行高映射（行号 => 磅值） |
| `rowStyles` | `array` | `[]` | 行级默认样式（键为行范围如 `'1:3'`、`2`），写出 `<row s="..." customFormat="1">` |
| `columnStyles` | `array` | `[]` | 列级默认样式（键为列范围如 `'B:B'`、`'A:C'`），写出 `<col style="..." customFormat="1">` |
| `styles` | `array` | `[]` | 单元格样式映射：按坐标或区域配置字体/填充/边框/对齐 |
| `formulas` | `array\|bool` | `[]` | 工作表级：公式映射（坐标 => 不含 = 的公式），或 `true`/`false` 显式开关「以 = 开头的文本是否写为公式」；工作簿级（`Export::make($sheets, $options)` / `Excel::write()`）：`bool` 统一开关，单表布尔值可覆盖 |
| `merges` | `array` | `[]` | 合并单元格区域数组，如 ["A1:D1"] |
| `freeze` | `string` | `''` | 冻结窗格坐标，如 A2 |
| `autofilter` | `string|bool` | `false` | 自动筛选区域；true 自动取数据区 A1:末列末行 |
| `comments` | `array` | `[]` | 批注映射（单元格坐标 => 文本），自动生成 VML 锚点 |
| `conditional_formats` | `array` | `[]` | 条件格式规则列表 |
| `data_validations` | `array` | `[]` | 数据验证规则列表 |
| `images` | `array` | `[]` | 图片列表，每项含 cell 与 path/data，支持 Excel/WPS 双模式 |
| `image_mode` | `string` | `excel` | 图片承载模式：excel（标准 drawing）/wps（cellimages DISPIMG） |
| `attachments` | `array` | `[]` | 附件列表，每项含 cell 与 path/data/name |
| `image_path` | `string|null` | `null` | 导出时读取本地图片的基准目录 |
| `image_namer` | `callable|null` | `null` | 图片命名回调 |
| `tab_color` | `string|null` | `null` | 工作表标签颜色（6 位十六进制） |
| `show_grid_lines` | `bool` | `true` | 是否显示网格线 |
| `page_setup` | `array` | `[]` | 页面设置：orientation/paperSize/fitToWidth 等 |
| `print_options` | `array` | `[]` | 打印选项：printArea/printTitleRows 等 |
| `protection` | `array|bool` | `false` | 工作表保护配置 |
| `defined_names` | `array` | `[]` | 工作簿定义名称 |
| `calc_mode` | `string` | `auto` | 计算模式：auto/manual |
| `formulas` | `bool` | `false` | 工作簿级公式开关（或调用 `Export::setFormulas(true)`）：开启后各表以 `=` 开头的文本统一写为 `<f>` 公式并生成 `<v>` 缓存值；默认关闭防注入，高危公式仍被拒绝 |
| `evaluate_formulas` | `bool` | `true` | 是否由内置 Formula 引擎自动计算并写入 `<v>` 缓存值（保证阅读器看到和值而非公式表达式） |
| `full_calc_on_load` | `bool` | `true` | 配合 `calc_mode` 设置打开文件时全量重算 |
| `max_cells` | `int` | `0` | 导出单元格总数上限，0 使用默认 |
| `max_bytes` | `int` | `0` | 导出字节上限，0 使用默认 |
| `file_name` | `string|null` | `null` | 下载响应文件名 |
| `csv` | `array|null` | `null` | CSV 子文件选项（转换接口使用） |
| `export` | `array|null` | `null` | 导出子选项（转换接口使用） |

## 二、`addSheet()` 行数组格式要点

| 形式 | 示例 | 说明 |
|---|---|---|
| 索引数组 | `[["姓名","金额"],["张三",120]]` | 首行即数据；配合 `header=>true` 把首行当表头 |
| 关联数组 | `[["姓名"=>"张三","金额"=>120]]` | 键名自动汇总为表头，列顺序按首次出现 |
| 单元格坐标映射 | 通过 `formulas`/`styles`/`comments` 等键 | 坐标为 Excel 表示（如 `B2`、`A1:C3`） |

## 三、样式字段全枚举（`styles` 与单元格样式配置）

| 字段 | 类型 | 含义 |
|---|---|---|
| `font` / `font_size` / `bold` / `italic` / `underline` / `strike` | string/int/bool | 字体名、字号、字形 |
| `vert_align` / `font_outline` / `font_shadow` | string/bool | 上标/下标/基线、字体轮廓、字体阴影 |
| `color` / `fill` / `fill_pattern` / `bg` / `fgColor` | string | 字体色/填充色（6 位 RGB）、填充图案（solid/gray125/lightGray 等） |
| `align` / `valign` / `wrap` / `shrinkToFit` / `indent` / `rotation` | string/bool/int | 对齐与换行 |
| `quote_prefix` / `justify_last_line` / `reading_order` | bool/int | 强制文本前缀、末行两端对齐、阅读顺序 |
| `border` / `border_style` / `border_color` / `border_sides` | string/array | 边框样式、颜色、边 |
| `format` / `numFmt` | string | 数字/日期格式代码 |
| `protection` | array | 单元格保护 `['locked'=>bool, 'hidden'=>bool]` |

样式优先级：单元格 `styles` > 行 `rowStyles` > 列 `columnStyles`；导入侧 `include_styles=true` 会按同一优先级继承并还原全部新增字段。

## 四、条件格式 / 数据验证 / 图片 / 附件结构

| 配置键 | 子字段 | 含义 |
|---|---|---|
| `conditional_formats` | `range`, `type`(cellIs/containsText/colorScale/iconSet), `operator`, `formula`/`formula1`/`formula2`, `color`/`fill`, `cfvo`, `iconSet` | 条件格式规则数组 |
| `data_validations` | `range`, `type`(list/whole/decimal/date/time/textLength/custom), `operator`, `formula1`, `formula2`, `allowBlank`, `showErrorMessage`, `errorStyle`, `error`/`errorTitle`, `prompt`/`promptTitle`, `showDropDown` | 数据验证规则数组 |
| `images` | `cell`, `path` 或 `data`, `width`, `height`, `offset_x`, `offset_y`, `name` | 图片锚点列表；配合 `image_mode` 切换双厂商模式 |
| `attachments` | `cell`, `path` 或 `data`, `name` | OLE 附件列表（≤20MB、SHA-256 去重） |
| `comments` | `cell => text` | 批注映射，自动生成 VML 锚点 |
| `formulas` | `cell => "SUM(A1:A3)"` | 公式映射（不含前导 `=`） |
| `merges` / `freeze` / `autofilter` | `["A1:D1"]` / `"A2"` / `true` 或 `"A1:D10"` | 合并、冻结、筛选 |

## 五、读取/安全选项（转换接口贯通）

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
| `include_formulas` | `bool` | `false` | 是否在结果中附带 formulas 映射 |
| `evaluate_formulas` | `bool` | `true` | 导入时缓存缺失或泄漏为公式表达式时自动求值补全 |
| `evaluate_text_formulas` | `bool` | `false` | 是否把 `=` 开头纯文本按白名单公式求值（默认防注入） |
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

## 六、安全校验选项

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

## 七、CSV 选项

| 参数键 | 类型 | 默认值 | 含义与取值说明 |
|---|---|---|---|
| `delimiter` | `string` | `','` | 字段分隔符（单字符） |
| `enclosure` | `string` | `"'"` | 文本包围符（单字符，实际默认双引号） |
| `newline` | `string` | `"\r\n"` | 行结束符 |
| `bom` | `bool` | `true` | 是否写入 UTF-8 BOM（Excel 中文兼容） |
| `escape_formula` | `bool` | `true` | 是否为 = + - @ 开头字段加单引号防 CSV 公式注入 |
| `encoding` | `string|null` | `null` | 读取时字符编码，null 自动探测 UTF-8/GBK |
| `max_source_size` | `int` | `52428800` | CSV 源文件最大字节数 |
| `max_rows` | `int` | `1048576` | 最大行数 |
| `max_field_length` | `int` | `1048576` | 单字段最大字符数 |
| `max_grid_cells` | `int` | `5000000` | 网格元素总数上限 |
| `sheet_name` | `string` | `Sheet1` | CSV 转工作表时的工作表名 |

## 八、资源上限与自动清理

| 参数键 | 类型 | 默认值 | 含义与取值说明 |
|---|---|---|---|
| `max_cells` | `int` | `0（默认 5000000）` | 导出单元格总数上限 |
| `max_bytes` | `int` | `0（默认 100MB）` | 导出文件字节上限 |
| `MAX_IMAGE_BYTES` | `int` | `10485760 (10MB)` | 单张图片字节上限（常量） |
| `MAX_IMAGE_COUNT` | `int` | `100` | 导出图片数量上限（常量） |

| 参数键 | 类型 | 默认值 | 含义与取值说明 |
|---|---|---|---|
| `max_age` | `int` | `86400` | 文件保留秒数，0 表示不按时间清理 |
| `max_files` | `int` | `500` | 最多保留文件数，0 不限 |
| `max_bytes` | `int` | `524288000` | 目录最大占用字节数，0 不限 |
| `max_delete` | `int` | `200` | 单次最多删除文件数（硬上限 1000） |
| `extensions` | `array<int,string>` | `[]` | 仅清理指定后缀（不区分大小写），空数组表示全部 |
| `dry_run` | `bool` | `false` | 仅统计不实际删除 |
| `recursive` | `bool` | `false` | 是否递归子目录，默认仅顶层 |

## 九、公式写入三种入口与常见陷阱

| 入口 | 写法 | 说明 |
|---|---|---|
| 单元格文本转公式 | 工作表选项 `'formulas' => true`（或工作簿级 `Export::setFormulas(true)` / `Excel::write(..., ['formulas' => true])`），行数据中直接写 `'=SUM(C2:C4)'` | 默认关闭以防公式注入；单表可设 `'formulas' => false` 覆盖全局开关 |
| 公式映射 | 工作表选项 `'formulas' => ['E2' => 'C2-D2', 'E5' => ['formula' => 'SUM(E2:E4)', 'value' => 7886.3]]` | 映射优先于同坐标的值；`['formula'=>..., 'value'=>...]` 可指定权威缓存值，依赖它的公式以该值为输入 |
| 单元格类型 | 工作表选项 `'cellTypes' => ['E2' => 'formula']` | 显式声明该格为公式 |

**重要**：若未开启上述任一入口，`=C2-D2`、`=SUM(C2:C4)` 会被当作普通文本写入共享字符串（`t="s"`），Excel/WPS 中看到的就是公式表达式原文而非计算结果。三条入口统一由内置 `Formula` 引擎计算并写入 `<v>` 缓存值；也可配合 `setDefinedNames()` 使用中文定义名称（如 `=SUM(收入区域)*税率`），日期单元格（`DateTimeInterface`）与 ISO 日期文本亦可参与 `=G5-G2`、`=YEAR(G5)` 等日期公式。高危公式（DDE/XLM 等）在任何入口下都会被安全策略拒绝写出。
