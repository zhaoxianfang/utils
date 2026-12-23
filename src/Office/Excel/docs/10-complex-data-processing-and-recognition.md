# Excel 复杂表格数据处理与智能识别完整参考

本文档记录 `DataTable` 类（文件 `src/Office/Excel/DataTable.php`）的全部识别、清洗、加工与转换能力。`DataTable` 基于 `Import` / `Structured` 的读取结果工作，面向真实业务表格中的不规则表头、混合类型、脏数据、多表关联与差异比对场景。纯 PHP 内存实现，无 `eval`、无临时文件、无第三方依赖。

## 一、入口与架构

| 入口 | 说明 |
|---|---|
| `Excel::dataTable(string $filePath, array $options = []): array` | 直接读取 `.xlsx / .xlsm / .csv` 并识别表头、类型与统计画像 |
| `DataTable::fromFile(string $filePath, array $options = []): array` | 同上，独立入口 |
| `DataTable::analyze(array $rows, array $options = []): array` | 对内存二维数组做完整识别与画像 |
| `DataTable::parseTable(array $rows): array` | 统一解析为 `['headers' => [...], 'data' => [关联数组...]]` |

`fromFile()` / `analyze()` 返回结构：

```php
[
    'header_row'   => 1,          // 识别到的表头行（0 起始）
    'headers'      => ['订单号', '客户', '金额', ...],
    'rows'         => [['订单号' => 'O001', ...], ...],
    'types'        => ['金额' => ['type' => 'int', 'confidence' => 1.0, ...], ...],
    'stats'        => ['金额' => ['min' => 300, 'max' => 1500, 'sum' => 3800, 'avg' => 950, 'median' => ..., 'std' => ..., 'outliers' => []], ...],
    'row_count'    => 4,
    'column_count' => 7,
]
```

## 二、识别能力

### 2.1 `detectHeader(array $rows, array $options = []): array`

自动定位表头行，综合评分维度：非空率（25%）、非数值文本比（25%）、列值唯一度（15%）、表头关键词命中（20%）、相邻行填充率（15%）。支持 `header` 显式指定行号、`max_scan`（默认 10，上限 50）、`merged_headers`（默认 true，仅当上一行至少 2 个有值单元格且少于表头列数时合并分组表头，避免误并单行大标题）。返回 `row / headers / confidence / merged / score`。

### 2.2 `inferTypes(array $rows, ?array $columns = null): array`

按列推断 16 种类型：`idcard`、`email`、`url`、`uuid`、`ip`、`phone`、`datetime`、`date`、`time`、`percent`、`currency`、`bool`、`bigint`、`int`、`float`、`text`、`empty`。单一类型占比低于 70% 时降级为 `text`；16 位以上整数保留为 `bigint`，不转成浮点，避免精度丢失。每列返回 `type / confidence / non_empty / counts / samples`。

### 2.3 `summarize(array $rows, ?array $columns = null, ?array $types = null): array`

逐列返回 `total / non_empty / empty / empty_rate / unique / type`；数值列额外返回 `min / max / sum / avg / median / std / outliers`（3σ 离群值）。

### 2.4 `detectDelimiter(string $text, array $candidates = [',', ';', "\t", '|']): string`

忽略引号包裹内容后统计分隔符频次与跨行一致性，自动识别 CSV 分隔符。

## 三、清洗能力 `clean(array $rows, array $options = []): array`

| 选项 | 默认 | 说明 |
|---|---|---|
| `trim` | true | 修剪首尾空白 |
| `skip_empty_rows` | true | 跳过整行无值行 |
| `skip_empty_columns` | false | 删除整列无值列 |
| `dedupe` | false | 按全行或 `dedupe_keys` 去重（保留首见） |
| `dedupe_keys` | [] | 指定去重列名列表 |
| `normalize_width` | false | 全角数字、字母、空格与常用标点归一为半角 |
| `strip_control` | true | 剔除 XML 非法控制字符与零宽字符 |
| `null_as` | null | 空字符串替换值 |
| `fill_empty` | [] | 按列名填充空值 |
| `max_rows` | 0 | 最多保留行数（0 不限） |

## 四、筛选、排序与聚合

### 4.1 `filter(array $rows, array $conditions, string $logic = 'and'): array`

支持 18 种运算符：`eq / ne / gt / gte / lt / lte / between / in / not_in / contains / not_contains / starts_with / ends_with / regex / empty / not_empty`，`$logic` 支持 `and` / `or`。正则长度上限 200 字符且编译失败即抛 `InvalidArgumentException`，防止 ReDoS。

```php
DataTable::filter($rows, [
    ['column' => '金额', 'op' => 'gte', 'value' => 800],
    ['column' => '客户', 'op' => 'contains', 'value' => '甲'],
]);
```

### 4.2 `sort(array $rows, array $criteria): array`

多列排序，每项可为 `'列名' => 'asc'|'desc'` 或 `'列名' => ['direction' => 'desc', 'numeric' => true, 'nulls' => 'first'|'last']`。数值列自动按浮点比较，文本列使用自然排序（大小写不敏感），超长数字字符串不转浮点。

### 4.3 `groupBy(array $rows, array $groupColumns, array $aggregates): array`

9 种聚合函数：`sum / avg / count / count_distinct / min / max / first / last / median`，输出首行为表头。

### 4.4 `pivot()` / `unpivot()`

- `pivot(array $rows, int|string $rowField, int|string $columnField, int|string $valueField, string $aggregate = 'sum'): array`：行维度 × 列维度交叉汇总。
- `unpivot(array $rows, array $keepColumns, string $fieldName = '字段', string $valueName = '值'): array`：宽表转长表。

## 五、多表处理

### 5.1 `merge(array $left, array $right, array $options = []): array`

内连接 / 左连接 / 右连接 / 全连接，支持多键与左右键名不同：

```php
$joined = DataTable::merge($orders, $customers, [
    'keys' => ['customer_id' => 'id'],
    'type' => 'left',
    'right_prefix' => '客户_',
]);
```

右表非关联列默认加前缀 `右_`，避免同名列覆盖；重复键按笛卡尔展开。

### 5.2 `compare(array $left, array $right, array $options = []): array`

按主键比对两表，返回 `added / removed / changed / unchanged / summary`。`changed` 每项含 `key / diff（旧值、新值）/ before / after`；支持 `ignore` 忽略列与 `case_sensitive` 大小写开关。

### 5.3 `transpose()` / `split()`

- `transpose(array $rows): array`：行列转置。
- `split(array $rows, array $options = []): array`：按 `group_by` 分组拆表，或按 `chunk_size` 分块，每组自动带表头。

## 六、结构化互转与 CSV 输出

| 方法 | 说明 |
|---|---|
| `toStructured(array $rows, array $options = []): array` | 输出 `sheet1 => ['title' => '表1', 'rows' => ['row_1' => ['A1' => ...]]]`，支持 `columns`（1 起始列序号或列字母）自定义列名、`sheet_prefix`、`row_prefix`、`title`、`keep_null_cells` |
| `fromStructured(array $structured, string $sheetKey = 'sheet1'): array` | 从 `Structured::format()` 结果还原普通二维表 |
| `toCsv(array $rows, array $options = []): string` | RFC 4180 CSV 内存字符串，默认对 `= + - @ Tab CR` 开头文本补 `'` 防公式注入，支持 `bom`、`delimiter`、`escape_formula` |

## 七、安全与资源上限

- `MAX_ROWS = 100000`、`MAX_CELLS = 500000`：超过即抛出 `InvalidArgumentException`，防止恶意大表耗尽内存。
- `MAX_REGEX_LENGTH = 200`：正则筛选长度硬限制。
- 不使用 `eval` / `preg_replace /e` / 反序列化；所有文本以字符串安全比较，超长整数保持字符串精度。
- 输出 CSV 默认开启公式注入防护；导出落盘仍经 `FileGuard::writeReadOnly()` 设置 `0444`。

## 八、完整示例

```php
use zxf\Utils\Office\Excel\DataTable;
use zxf\Utils\Office\Excel\Excel;

// 1. 文件导入 → 表头识别 + 类型推断 + 清洗
$info = Excel::dataTable('/data/orders.csv', ['clean' => true, 'normalize_width' => true]);
print_r($info['header_row']);
print_r($info['types']);
print_r($info['stats']);

// 2. 筛选 + 排序 + 分组聚合
$rows = DataTable::parseTable($info['rows']);
$filtered = DataTable::filter($rows['data'], [
    ['column' => '金额', 'op' => 'gte', 'value' => 800],
]);
$sorted = DataTable::sort($filtered, ['金额' => 'desc']);
$pivot = DataTable::pivot($rows['data'], '客户', '地区', '金额', 'sum');

// 3. 两表差异比对
$diff = DataTable::compare($oldRows, $newRows, ['keys' => ['id' => 'id']]);
echo '新增 '.$diff['summary']['added'].' / 变更 '.$diff['summary']['changed']."\n";

// 4. 转结构化二维数组并导出 CSV
$structured = DataTable::toStructured($sorted, ['columns' => [1 => '订单号', 2 => '客户', 4 => '金额']]);
$csv = DataTable::toCsv($sorted, ['bom' => true]);
```
