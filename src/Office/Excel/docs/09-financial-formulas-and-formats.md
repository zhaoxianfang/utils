# Excel 财务复杂公式、功能与数据格式完整参考

> 适用类：`Formula`、`FormulaFinancial`、`Style`、`Export`、`Finance`
> 全部为纯 PHP 确定性实现：不调用 `eval`、不执行 VBA、不访问网络或外部文件。

## 一、能力总览

财务场景的复杂度主要集中在三处：**资金时间价值与迭代求解**、**多维度格式与条件呈现**、**可复用的报表结构**。本模块分别以三层能力覆盖：

| 层级 | 类 | 职责 |
|---|---|---|
| 公式引擎 | `Formula` + `FormulaFinancial` | 180+ 白名单函数、数组常量、跨表引用、定义名称、迭代求解与错误传播 |
| 格式与导出 | `Style` + `Export` | 会计/货币/红字/差异/日期/分数格式、条件格式、数据验证、迭代计算 `calcPr` |
| 高层建模 | `Finance` | 8 类开箱即用财务模型，自动写入公式与 `<v>` 缓存值 |

导出时公式自动计算并写入 `<v>` 缓存值，因此上传解析、WPS、LibreOffice、预览器均可直接看到计算结果，而非公式表达式。

## 二、财务函数完整清单

### 2.1 资金时间价值与现金流

| 函数 | 语法 | 说明 |
|---|---|---|
| `PV` | `PV(rate, nper, pmt, [fv=0], [type=0])` | 现值；`type=0` 期末付款，`1` 期初付款 |
| `FV` | `FV(rate, nper, pmt, [pv=0], [type=0])` | 复利终值 |
| `PMT` | `PMT(rate, nper, pv, [fv=0], [type=0])` | 等额本息每期还款额 |
| `IPMT` | `IPMT(rate, per, nper, pv, [fv=0], [type=0])` | 指定期次利息 |
| `PPMT` | `PPMT(rate, per, nper, pv, [fv=0], [type=0])` | 指定期次本金 |
| `CUMIPMT` | `CUMIPMT(rate, nper, pv, start, end, type)` | 区间累计利息 |
| `CUMPRINC` | `CUMPRINC(rate, nper, pv, start, end, type)` | 区间累计本金 |
| `NPER` | `NPER(rate, pmt, pv, [fv=0], [type=0])` | 达到目标终值所需期数 |
| `RATE` | `RATE(nper, pmt, pv, [fv=0], [type=0], [guess=0.1])` | 反求每期利率（有界割线 + 二分） |
| `NPV` | `NPV(rate, value1, ...)` | 首笔现金流折现 1 期的净现值 |
| `XNPV` | `XNPV(rate, values, dates)` | 按实际天数/365 折现的非周期净现值 |
| `IRR` | `IRR(values, [guess=0.1])` | 周期现金流内部收益率 |
| `XIRR` | `XIRR(values, dates, [guess=0.1])` | 非周期现金流年化内部收益率 |
| `MIRR` | `MIRR(values, finance_rate, reinvest_rate)` | 修正内部收益率（区分融资与再投资利率） |
| `FVSCHEDULE` | `FVSCHEDULE(principal, schedule)` | 按各期变动利率复利 |
| `RRI` | `RRI(nper, pv, fv)` | 等效复利增长率 |
| `PDURATION` | `PDURATION(rate, pv, fv)` | 达到目标金额所需期数 |
| `EFFECT` | `EFFECT(nominal_rate, npery)` | 名义利率转实际年利率 |
| `NOMINAL` | `NOMINAL(effect_rate, npery)` | 实际年利率转名义利率 |

```php
use zxf\Utils\Office\Excel\Formula;

$f = new Formula(['CF' => [[-10000, 3000, 4000, 5000]]]);
$f->evaluate('=PMT(0.05,12,100000)');       // -11282.541002
$f->evaluate('=IRR(CF!A1:D1)');             // 0.088963（迭代求解）
$f->evaluate('=MIRR(CF!A1:D1,0.1,0.12)');   // 0.098157
```

### 2.2 固定资产折旧

| 函数 | 语法 | 说明 |
|---|---|---|
| `SLN` | `SLN(cost, salvage, life)` | 直线法每期折旧 |
| `SYD` | `SYD(cost, salvage, life, per)` | 年数总和法 |
| `DDB` | `DDB(cost, salvage, life, period, [factor=2])` | 双倍余额递减法，不强制截断至残值 |
| `DB` | `DB(cost, salvage, life, period, [month=12])` | 固定余额递减法，折旧率保留 3 位小数 |
| `VDB` | `VDB(cost, salvage, life, start, end, [factor=2], [no_switch=false])` | 可变余额递减法，支持自动切换直线法与小数期次 |

### 2.3 债券、票据与证券计息

| 函数 | 说明 |
|---|---|
| `PRICE(settlement, maturity, rate, yld, redemption, frequency, basis)` | 附息债券干净价格 |
| `YIELD(settlement, maturity, rate, pr, redemption, frequency, basis)` | 反求到期收益率 |
| `DURATION` / `MDURATION` | 麦考利久期 / 修正久期（年） |
| `ACCRINT` / `ACCRINTM` | 定期付息 / 到期一次付息应计利息 |
| `COUPDAYBS` / `COUPDAYS` / `COUPDAYSNC` / `COUPNCD` / `COUPNUM` / `COUPPCD` | 票息周期天数、日期与剩余付息次数 |
| `DISC` / `PRICEDISC` / `YIELDDISC` / `INTRATE` / `RECEIVED` | 贴现率、贴现价、贴现收益率、单利与到期实收 |
| `PRICEMAT` / `YIELDMAT` | 到期一次还本付息债券价格与收益率 |
| `TBILLEQ` / `TBILLPRICE` / `TBILLYIELD` | 国库券等效收益率、价格与收益率（≤182 天） |
| `DOLLARDE` / `DOLLARFR` | 分数报价（`1.02` 表示 1 又 2/16 = `1.125`）与十进制互转 |

`basis` 日计数基准：`0`=US 30/360、`1`=实际/实际、`2`=实际/360、`3`=实际/365、`4`=欧洲 30/360；`frequency` 仅允许 `1/2/4`。

### 2.4 财务统计、回归与风险分析

`STDEV` / `STDEV.S` / `STDEVP` / `STDEV.P`、`VAR` / `VAR.S` / `VARP` / `VAR.P`、`AVEDEV`、`DEVSQ`、`GEOMEAN`、`HARMEAN`、`LARGE`、`SMALL`、`RANK` / `RANK.EQ` / `RANK.AVG`、`PERCENTILE(.INC/.EXC)`、`QUARTILE(.INC/.EXC)`、`MODE.SNGL`、`CORREL`、`RSQ`、`COVARIANCE.P/S`、`SLOPE`（Beta）、`INTERCEPT`（Alpha）、`FORECAST(.LINEAR)`、`MAXIFS`、`MINIFS`。

### 2.5 计息日期、工作日与查找

`DAYS360`、`YEARFRAC`、`NETWORKDAYS(.INTL)`、`WORKDAY(.INTL)`、`WEEKNUM`、`ISOWEEKNUM`、`XLOOKUP`、`LOOKUP`、`SWITCH`、`MROUND`、`FLOOR.MATH`、`CEILING.MATH`、`FIXED`、`DOLLAR`、`NUMBERVALUE`。

`NETWORKDAYS.INTL` 与 `WORKDAY.INTL` 的周末参数支持整数 `1~7` / `11~17`，也支持 7 位 `0/1` 字符串（`1` 表示休息日，从周一开始）。

### 2.6 数组常量与 `Excel 2010+` 函数前缀

公式词法分析支持 `{1,2;3,4}` 二维数组常量（逗号分列、分号分行），并自动剥离 `_xlfn.` 前缀：

```
=SUMPRODUCT({0.2,0.3,0.5},{100,200,300})     → 230
=XLOOKUP("B",{"A","B","C"},{1,2,3})          → 2
=_xlfn.XNPV(0.1,A1:A4,B1:B4)                 → 按 XNPV 求值
```

### 2.7 错误码与迭代安全

- 全部函数错误传播遵循 Excel 错误码：`#DIV/0!` / `#VALUE!` / `#REF!` / `#NAME?` / `#NUM!` / `#N/A` / `#NULL!`。
- 迭代求解（IRR/XIRR/RATE/YIELD）受 `Formula::MAX_STEPS` 步数预算与收敛阈值约束，不收敛返回 `#NUM!`，不会死循环。
- 除 `IF / IFS / IFERROR / IFNA` 外，所有函数参数立即求值；未知函数统一返回 `#NAME?`。

## 三、复杂数据格式

### 3.1 `Style` 财务格式常量

| 常量 | 格式代码 | 用途 |
|---|---|---|
| `FORMAT_CURRENCY` | `"¥"#,##0.00` | 人民币金额 |
| `FORMAT_ACCOUNTING` | `"¥"#,##0.00;[Red]("¥"#,##0.00);"-"` | 会计金额（负数红字括号） |
| `FORMAT_ACCOUNTING_ALIGN` | `_(* #,##0.00_);_(* (#,##0.00);_(* "-"_);_(@_)` | 会计对齐占位符 |
| `FORMAT_CURRENCY_RED` | `"¥"#,##0.00;[Red]-"¥"#,##0.00` | 负数红字减号 |
| `FORMAT_EUR` / `FORMAT_HKD` / `FORMAT_GBP` / `FORMAT_USD` | 欧元 / 港币 / 英镑 / 美元 | 多币种报表 |
| `FORMAT_CHANGE` / `FORMAT_CHANGE_PERCENT` | `+#,##0.00;-#,##0.00;0.00` | 差异额 / 差异率 |
| `FORMAT_PERCENT_ACCOUNTING` | `0.00%;[Red](0.00%);"-"` | 会计百分比 |
| `FORMAT_THOUSANDS` / `FORMAT_MILLION` | `#,##0,"千"` / `#,##0.00,,"百万"` | 千元 / 百万元缩写 |
| `FORMAT_FRACTION_16` / `FORMAT_FRACTION_32` | `# ??/16` / `# ??/32` | 债券分数报价 |
| `FORMAT_DATE_CN` / `FORMAT_QUARTER` | `yyyy"年"m"月"d"日"` / `yyyy"年第"q"季度"` | 中文日期与季度 |
| `FORMAT_BASIS_POINT` | `0" bp"` | 利率基点变动 |

### 3.2 `Style` 工厂方法

- `Style::money(string $symbol = '¥', int $decimals = 2, bool $negativeRed = true, bool $parentheses = true)`：多币种/多精度金额。
- `Style::change(bool $percent = false, bool $colorMark = false)`：差异额与差异率，`colorMark=true` 时红正绿负（符合中文财务习惯）。
- `Style::fixed(int $decimals = 2, bool $thousands = true, bool $negativeRed = false)`：自定义小数位。
- `Style::accounting(bool $usd = false)`、`Style::currency(bool $usd = false)`、`Style::percent()`、`Style::text()`。
- `Style::totalRow()`：汇总行（加粗、浅灰底、上细下双边框）。
- `Style::inputCell()`：可编辑输入区（浅黄底、蓝字、细边框）。
- `Style::formulaCell()`：公式计算区（浅灰蓝底）。

### 3.3 自定义格式安全校验

`Export::registerNumFmt()` 校验格式代码长度 ≤255 且不含非法控制字符，超限抛出 `InvalidArgumentException`，避免写出畸形 `styles.xml`。

### 3.4 条件格式、数据验证与迭代计算

`addSheet()` 支持 `conditionalFormats`（`cellIs` / `containsText` / `top10` / `colorScale` / `dataBar` / `iconSet` / 公式规则）与 `dataValidations`（`list` / `decimal` / `whole` / `date` / `textLength` / `custom`）。

```php
use zxf\Utils\Office\Excel\Export;
use zxf\Utils\Office\Excel\Style;

Export::make()
    ->setCalcMode('auto', true, true, 50, 0.0001) // 启用迭代计算
    ->addSheet('预算执行', $rows, [
        'formulas' => true,
        'numberFormats' => [
            'C2:E20' => Style::money()['format'],
            'F2:F20' => Style::FORMAT_PERCENT,
        ],
        'dataValidations' => [
            ['range' => 'C2:D20', 'type' => 'decimal', 'operator' => 'greaterThanOrEqual', 'formula1' => '0'],
        ],
        'conditionalFormats' => [
            ['range' => 'G2:G20', 'type' => 'containsText', 'text' => '超支', 'fill' => 'FFC7CE', 'color' => '9C0006'],
            ['range' => 'F2:F20', 'type' => 'dataBar', 'color' => '4472C4'],
        ],
    ])
    ->output();
```

## 四、Finance 高层财务模型工厂

每个方法返回 `Export` 实例，可继续链式调用 `setFileName()` / `addSheet()` / `output()` / `save()` / `download()`；`save()` 落盘权限为 `0444`。

| 工厂方法 | 输出工作表 | 核心公式 | 主要选项 |
|---|---|---|---|
| `Finance::loanSchedule($options)` | 贷款参数、还款计划 | `PMT/IPMT/PPMT/CUMIPMT/CUMPRINC/EDATE` + 定义名称 | `principal` / `annual_rate` / `years` / `frequency` / `type` / `start_date` |
| `Finance::depreciation($options)` | 折旧参数、折旧对比 | `SLN/SYD/DDB/DB/VDB` | `cost` / `salvage` / `life` / `factor` |
| `Finance::cashFlow($options)` | 现金流明细、估值汇总 | `NPV/IRR/XNPV/XIRR/MIRR/MATCH` | `cash_flows` / `dates` / `discount_rate` / `finance_rate` / `reinvest_rate` |
| `Finance::incomeStatement($options)` | 利润表假设、利润表 | 毛利/毛利率/所得税/净利/同比 | `periods` / `revenue` / `cost` / `expense` / `tax_rate` |
| `Finance::balanceSheet($options)` | 资产负债表 | 资产/负债/权益合计、占比、平衡校验 | `assets` / `liabilities` / `equity` / `period` |
| `Finance::budget($options)` | 预算执行 | 差异额、执行率、三态预警 | `items` / `warn_rate` / `over_rate` |
| `Finance::portfolio($options)` | 持仓明细、历史收益、组合分析 | `SUMPRODUCT/SLOPE/INTERCEPT/CORREL/STDEV.S/SUMSQ` | `holdings` / `returns` / `benchmark` / `risk_free` |
| `Finance::bondPricing($options)` | 债券参数、估值指标、收益率敏感性 | `PRICE/YIELD/DURATION/MDURATION/ACCRINT/COUPNUM` | `settlement` / `maturity` / `issue` / `rate` / `yld` / `redemption` / `frequency` / `basis` |

### 完整示例：生成贷款计划并回读缓存值

```php
use zxf\Utils\Office\Excel\Finance;
use zxf\Utils\Office\Excel\Import;

$file = Finance::loanSchedule([
    'principal'   => 1000000,
    'annual_rate' => 0.048,
    'years'       => 5,
    'frequency'   => 12,
])->save('/data/exports/贷款还款计划表.xlsx');

$data = Import::read($file);
// 期末余额已在导出时计算并写入 <v>，最后一期约为 0
echo $data['还款计划']['rows'][60][7];
```

### 完整示例：债券定价与 ±100bp 敏感性

```php
use zxf\Utils\Office\Excel\Finance;

Finance::bondPricing([
    'settlement' => '2026-06-15',
    'maturity'   => '2029-06-15',
    'rate'       => 0.045,
    'yld'        => 0.05,
    'frequency'  => 2,
    'basis'      => 0,
])->download('债券定价分析.xlsx');
```

## 五、安全与精度约定

1. 公式注入防护仍生效：默认不把 `=` 开头字符串写为公式，需通过 `setFormulas(true)` 或单表 `formulas => true` 显式开启；`DDE` / `WEBSERVICE` / `RTD` / `DISPIMG` 等特殊公式由安全守卫处理。
2. 金额建议以元为单位存储为数值并配合 `FORMAT_ACCOUNTING` 展示；超高精度金额或银行卡号请使用字符串并配 `FORMAT_TEXT`，避免 IEEE 754 精度丢失。
3. 误差传播与除零统一以 Excel 标准错误码写入 `<v>`，不会中断整表导出。
4. 所有 `Finance` 模板的公式均有 `<v>` 缓存，支持无 Excel 环境直接读取与浏览器直出下载。
