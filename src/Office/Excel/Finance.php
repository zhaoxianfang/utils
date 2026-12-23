<?php

/**
 * ============================================================================
 * 财务建模与复杂报表生成器
 * ============================================================================
 *
 * 基于 Export + FormulaFinancial 构建开箱即用的财务模型：
 *  - loanSchedule()：等额本息贷款还款计划（PMT/IPMT/PPMT/CUMIPMT/CUMPRINC）
 *  - depreciation()：固定资产五种折旧法对比（SLN/SYD/DDB/DB/VDB）
 *  - cashFlow()：投资项目现金流与估值（NPV/IRR/XIRR/MIRR/XNPV/盈利指数）
 *  - incomeStatement()：多期利润表（毛利/净利/所得税/同比/结构分析）
 *  - balanceSheet()：资产负债表（资产=负债+权益自动校验与占比）
 *  - budget()：预算执行分析（差异额/执行率/状态预警/条件格式）
 *  - portfolio()：投资组合风险收益（夏普/Beta/相关性/最大回撤/HHI）
 *  - bondPricing()：债券定价与久期敏感性（PRICE/YIELD/DURATION/COUPNUM）
 *
 * 每个工厂方法返回 Export 实例，可继续链式调用 output() / save() / download()，
 * 所有公式在导出时自动计算 <v> 缓存值，无需 Excel 打开即可读取数值。
 *
 * @package     zxf\Utils\Office\Excel
 */

declare(strict_types=1);

namespace zxf\Utils\Office\Excel;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * 财务模型工厂
 */
final class Finance
{
    /**
     * 创建财务导出基础实例（默认开启公式求值与缓存值写入）。
     *
     * @param  string  $fileName  下载文件名
     * @param  bool  $iterate  是否启用迭代计算
     * @return Export 导出实例
     */
    private static function base(string $fileName, bool $iterate = false): Export
    {
        return Export::make()
            ->setFileName($fileName)
            ->setFormulas(true)
            ->setCalcMode('auto', true, $iterate, 100, 0.0001);
    }

    /**
     * 等额本息贷款还款计划表（含参数定义名称、逐期摊还、累计利息与本金）。
     *
     * @param  array<string,mixed>  $options  可选 principal / annual_rate / years /
     *                                       frequency / type / start_date
     * @return Export 双工作表导出实例
     */
    public static function loanSchedule(array $options = []): Export
    {
        $principal = self::num($options, 'principal', 1000000.0);
        $annualRate = self::num($options, 'annual_rate', 0.048);
        $years = max(1, (int) self::num($options, 'years', 5));
        $frequency = self::frequency($options);
        $type = ! empty($options['type']) ? 1 : 0;
        $startDate = self::date($options, 'start_date', '2026-01-15');
        $periods = $years * $frequency;
        $last = $periods + 1;
        $totalRow = $last + 1;

        $params = [
            ['参数', '数值', '说明'],
            ['贷款本金', $principal, '元'],
            ['名义年利率', $annualRate, '如 0.048 表示 4.8%'],
            ['贷款年限', $years, '年'],
            ['每年还款次数', $frequency, '1 / 2 / 4 / 12'],
            ['付款时点', $type, '0=期末，1=期初'],
            ['首期还款日', $startDate, 'YYYY-MM-DD'],
            ['每期还款额', '=PMT(B3/B5,B4*B5,B2,0,B6)', '等额本息月供'],
            ['累计支付利息', '=CUMIPMT(B3/B5,B4*B5,B2,1,B4*B5,B6)', '全周期利息总额'],
            ['累计偿还本金', '=CUMPRINC(B3/B5,B4*B5,B2,1,B4*B5,B6)', '全周期本金总额'],
            ['总还款额', '=B8*B4*B5', '月供 × 总期数'],
        ];

        $rows = [['期次', '还款日', '期初余额', '每期还款', '偿还本金', '偿还利息', '累计利息', '期末余额']];
        for ($p = 1; $p <= $periods; $p++) {
            $r = $p + 1;
            $rows[] = [
                $p,
                '=EDATE(贷款参数!$B$7,(A'.$r.'-1)*(12/贷款参数!$B$5))',
                $p === 1 ? '=贷款参数!$B$2' : '=H'.($r - 1),
                '=月供',
                '=PPMT(名义年利率/年还款次数,A'.$r.',年限*年还款次数,贷款本金,0,付款时点)',
                '=IPMT(名义年利率/年还款次数,A'.$r.',年限*年还款次数,贷款本金,0,付款时点)',
                $p === 1 ? '=F'.$r : '=G'.($r - 1).'+F'.$r,
                '=C'.$r.'+E'.$r,
            ];
        }
        $rows[] = [
            '合计', '', '', '=SUM(D2:D'.$last.')', '=SUM(E2:E'.$last.')',
            '=SUM(F2:F'.$last.')', '=F'.$totalRow, '=H'.$last,
        ];

        return self::base('贷款还款计划表.xlsx')
            ->setDefinedNames([
                '贷款本金' => '贷款参数!$B$2',
                '名义年利率' => '贷款参数!$B$3',
                '年限' => '贷款参数!$B$4',
                '年还款次数' => '贷款参数!$B$5',
                '付款时点' => '贷款参数!$B$6',
                '月供' => '贷款参数!$B$8',
            ])
            ->addSheet('贷款参数', $params, [
                'header' => true,
                'widths' => ['A' => 18, 'B' => 20, 'C' => 36],
                'numberFormats' => ['B3' => Style::FORMAT_PERCENT, 'B7' => Style::FORMAT_DATE, 'B2' => Style::FORMAT_CURRENCY, 'B8:B11' => Style::FORMAT_CURRENCY],
                'styles' => ['A1:C1' => Style::header(), 'B2:B7' => Style::inputCell(), 'B8:B11' => Style::formulaCell()],
                'dataValidations' => [
                    ['range' => 'B5', 'type' => 'list', 'formula1' => '"1,2,4,12"'],
                    ['range' => 'B2', 'type' => 'decimal', 'operator' => 'greaterThan', 'formula1' => '0'],
                ],
            ])
            ->addSheet('还款计划', $rows, [
                'header' => true,
                'freeze' => 'C2',
                'autofilter' => 'A1:H'.$last,
                'widths' => ['A' => 8, 'B' => 14, 'C:H' => 16],
                'numberFormats' => [
                    'B2:B'.$last => Style::FORMAT_DATE,
                    'C2:H'.$totalRow => Style::FORMAT_ACCOUNTING,
                ],
                'styles' => ['A1:H1' => Style::header(), 'A'.$totalRow.':H'.$totalRow => Style::totalRow()],
                'conditionalFormats' => [
                    ['range' => 'E2:E'.$last, 'type' => 'dataBar', 'color' => '4472C4'],
                    ['range' => 'F2:F'.$last, 'type' => 'colorScale', 'colors' => ['F8696B', 'FFEB84', '63BE7B']],
                ],
                'printOptions' => ['printTitleRows' => '1:1'],
                'pageSetup' => ['orientation' => 'landscape', 'fitToWidth' => 1],
            ]);
    }

    /**
     * 固定资产折旧对比表（直线法 / 年数总和法 / 双倍余额递减 / 固定余额递减 / 可变余额递减）。
     *
     * @param  array<string,mixed>  $options  可选 cost / salvage / life / factor
     * @return Export 双工作表导出实例
     */
    public static function depreciation(array $options = []): Export
    {
        $cost = self::num($options, 'cost', 1000000.0);
        $salvage = self::num($options, 'salvage', 100000.0);
        $life = max(1, (int) self::num($options, 'life', 5));
        $factor = self::num($options, 'factor', 2.0);
        $last = $life + 1;
        $totalRow = $last + 1;
        $checkRow = $last + 2;

        $params = [
            ['参数', '数值', '说明'],
            ['资产原值', $cost, '元'],
            ['预计净残值', $salvage, '元'],
            ['使用年限', $life, '年'],
            ['余额递减系数', $factor, '通常为 2（双倍余额递减）'],
        ];

        $rows = [['期次', '直线法 SLN', '年数总和法 SYD', '双倍余额 DDB', '固定余额 DB', '可变余额 VDB', '直线法累计折旧', '直线法期末净值']];
        for ($p = 1; $p <= $life; $p++) {
            $r = $p + 1;
            $rows[] = [
                $p,
                '=SLN(资产原值,预计净残值,使用年限)',
                '=SYD(资产原值,预计净残值,使用年限,A'.$r.')',
                '=DDB(资产原值,预计净残值,使用年限,A'.$r.',余额递减系数)',
                '=DB(资产原值,预计净残值,使用年限,A'.$r.')',
                '=VDB(资产原值,预计净残值,使用年限,A'.$r.'-1,A'.$r.')',
                '=SUM($B$2:B'.$r.')',
                '=资产原值-G'.$r,
            ];
        }
        $rows[] = ['合计', '=SUM(B2:B'.$last.')', '=SUM(C2:C'.$last.')', '=SUM(D2:D'.$last.')', '=SUM(E2:E'.$last.')', '=SUM(F2:F'.$last.')', '', ''];
        $rows[] = ['与残值差额', '=资产原值-B'.$totalRow.'-预计净残值', '', '', '', '', '', ''];

        return self::base('固定资产折旧对比表.xlsx')
            ->setDefinedNames([
                '资产原值' => '折旧参数!$B$2',
                '预计净残值' => '折旧参数!$B$3',
                '使用年限' => '折旧参数!$B$4',
                '余额递减系数' => '折旧参数!$B$5',
            ])
            ->addSheet('折旧参数', $params, [
                'header' => true,
                'widths' => ['A' => 18, 'B' => 18, 'C' => 34],
                'numberFormats' => ['B2:B3' => Style::FORMAT_CURRENCY, 'B5' => '0.0'],
                'styles' => ['A1:C1' => Style::header(), 'B2:B5' => Style::inputCell()],
            ])
            ->addSheet('折旧对比', $rows, [
                'header' => true,
                'freeze' => 'B2',
                'widths' => ['A' => 14, 'B:H' => 18],
                'numberFormats' => ['B2:H'.$checkRow => Style::FORMAT_ACCOUNTING],
                'styles' => [
                    'A1:H1' => Style::header(),
                    'A'.$totalRow.':H'.$totalRow => Style::totalRow(),
                    'A'.$checkRow.':B'.$checkRow => Style::formulaCell(),
                ],
                'conditionalFormats' => [
                    ['range' => 'B2:E'.$last, 'type' => 'dataBar', 'color' => '5B9BD5'],
                    ['range' => 'H2:H'.$last, 'type' => 'colorScale', 'colors' => ['F8696B', 'FFEB84', '63BE7B']],
                ],
            ]);
    }

    /**
     * 投资项目现金流与估值模型（NPV / IRR / XIRR / XNPV / MIRR / 盈利指数 / 回收期）。
     *
     * @param  array<string,mixed>  $options  可选 cash_flows / dates / discount_rate /
     *                                       finance_rate / reinvest_rate
     * @return Export 双工作表导出实例
     */
    public static function cashFlow(array $options = []): Export
    {
        $flows = $options['cash_flows'] ?? [-1000000, 180000, 240000, 300000, 350000, 400000];
        if (! is_array($flows) || count($flows) < 2) {
            throw new InvalidArgumentException('现金流数组至少需要两期');
        }
        $flows = array_values($flows);
        $dates = $options['dates'] ?? [];
        $hasDates = is_array($dates) && count($dates) === count($flows);
        $discount = self::num($options, 'discount_rate', 0.10);
        $finance = self::num($options, 'finance_rate', 0.08);
        $reinvest = self::num($options, 'reinvest_rate', 0.12);
        $last = count($flows) + 1;

        $rows = [['期次', '日期', '现金流', '折现因子', '折现现金流', '累计现金流']];
        foreach ($flows as $i => $flow) {
            $r = $i + 2;
            $rows[] = [
                $i,
                $hasDates ? self::normalizeDate((string) $dates[$i]) : '',
                (float) $flow,
                '=1/(1+折现率)^A'.$r,
                '=C'.$r.'*D'.$r,
                '=SUM($C$2:C'.$r.')',
            ];
        }

        $flow = '现金流明细!';
        $summary = [
            ['估值指标', '数值', '说明'],
            ['净现值 NPV', '='.$flow.'C2+NPV(折现率,'.$flow.'C3:C'.$last.')', '按折现率折算的净收益'],
            ['内部收益率 IRR', '=IRR('.$flow.'C2:C'.$last.')', '周期现金流内部收益率'],
            ['修正内部收益率 MIRR', '=MIRR('.$flow.'C2:C'.$last.',融资利率,再投资利率)', '区分融资与再投资利率'],
            ['折现率', $discount, '可编辑假设'],
            ['融资利率', $finance, '可编辑假设'],
            ['再投资利率', $reinvest, '可编辑假设'],
            ['盈利指数 PI', '=('.$flow.'C2+NPV(折现率,'.$flow.'C3:C'.$last.'))/-'.$flow.'C2', '大于 1 表示项目可行'],
            ['静态回收期', '=IFERROR(MATCH(0,'.$flow.'F2:F'.$last.',1),"未回收")', '累计现金流转正期次'],
        ];
        if ($hasDates) {
            $summary[] = ['非周期净现值 XNPV', '=XNPV(折现率,'.$flow.'C2:C'.$last.','.$flow.'B2:B'.$last.')', '按实际天数/365 折现'];
            $summary[] = ['非周期内部收益率 XIRR', '=XIRR('.$flow.'C2:C'.$last.','.$flow.'B2:B'.$last.')', '按实际天数年化'];
        }

        return self::base('投资项目估值模型.xlsx', true)
            ->setDefinedNames([
                '折现率' => '估值汇总!$B$5',
                '融资利率' => '估值汇总!$B$6',
                '再投资利率' => '估值汇总!$B$7',
            ])
            ->addSheet('现金流明细', $rows, [
                'header' => true,
                'freeze' => 'C2',
                'widths' => ['A' => 8, 'B' => 14, 'C:F' => 18],
                'numberFormats' => [
                    'B2:B'.$last => Style::FORMAT_DATE,
                    'C2:C'.$last => Style::FORMAT_ACCOUNTING,
                    'D2:D'.$last => '0.0000',
                    'E2:F'.$last => Style::FORMAT_ACCOUNTING,
                ],
                'styles' => ['A1:F1' => Style::header(), 'C2:C'.$last => Style::inputCell()],
                'conditionalFormats' => [
                    ['range' => 'C2:C'.$last, 'type' => 'dataBar', 'color' => '4472C4'],
                    ['range' => 'F2:F'.$last, 'type' => 'colorScale', 'colors' => ['F8696B', 'FFEB84', '63BE7B']],
                ],
            ])
            ->addSheet('估值汇总', $summary, [
                'header' => true,
                'widths' => ['A' => 26, 'B' => 20, 'C' => 44],
                'numberFormats' => ['B2:B2' => Style::FORMAT_ACCOUNTING, 'B3:B4' => Style::FORMAT_PERCENT, 'B5:B7' => Style::FORMAT_PERCENT, 'B8' => '0.00'],
                'styles' => ['A1:C1' => Style::header(), 'B5:B7' => Style::inputCell(), 'A2:B4' => Style::totalRow()],
            ]);
    }

    /**
     * 多期利润表（毛利润/毛利率/营业利润/所得税/净利润/净利率/同比增长）。
     *
     * @param  array<string,mixed>  $options  可选 periods / revenue / cost / expense / tax_rate
     * @return Export 双工作表导出实例
     */
    public static function incomeStatement(array $options = []): Export
    {
        $periods = $options['periods'] ?? ['2024年', '2025年', '2026年'];
        $revenue = $options['revenue'] ?? [8200000, 9650000, 11840000];
        $cost = $options['cost'] ?? [4920000, 5560000, 6520000];
        $expense = $options['expense'] ?? [1850000, 2040000, 2380000];
        $taxRate = self::num($options, 'tax_rate', 0.25);
        $count = min(count($periods), count($revenue), count($cost), count($expense));
        if ($count < 1) {
            throw new InvalidArgumentException('利润表至少需要一期数据');
        }
        $labels = ['营业收入', '营业成本', '毛利润', '毛利率', '期间费用', '营业利润', '所得税费用', '净利润', '净利率', '收入同比增长', '净利润同比增长'];
        $rows = [array_merge(['项目'], array_slice($periods, 0, $count))];
        foreach ($labels as $label) {
            $rows[] = array_merge([$label], array_fill(0, $count, ''));
        }
        for ($i = 0; $i < $count; $i++) {
            $col = Cell::indexToColumn($i + 1);
            $prev = $i > 0 ? Cell::indexToColumn($i).($i + 1) : '';
            $rows[1][$i + 1] = (float) $revenue[$i];
            $rows[2][$i + 1] = (float) $cost[$i];
            $rows[3][$i + 1] = '='.$col.'2-'.$col.'3';
            $rows[4][$i + 1] = '=IFERROR('.$col.'4/'.$col.'2,0)';
            $rows[5][$i + 1] = (float) $expense[$i];
            $rows[6][$i + 1] = '='.$col.'4-'.$col.'6';
            $rows[7][$i + 1] = '=MAX(0,'.$col.'7)*所得税率';
            $rows[8][$i + 1] = '='.$col.'7-'.$col.'8';
            $rows[9][$i + 1] = '=IFERROR('.$col.'9/'.$col.'2,0)';
            $rows[10][$i + 1] = $i === 0 ? '' : '=IFERROR(('.$col.'2-'.$prev.'2)/'.$prev.'2,"")';
            $rows[11][$i + 1] = $i === 0 ? '' : '=IFERROR(('.$col.'9-'.$prev.'9)/'.$prev.'9,"")';
        }
        $lastCol = Cell::indexToColumn($count);

        return self::base('多期利润表.xlsx')
            ->setDefinedNames(['所得税率' => '利润表假设!$B$2'])
            ->addSheet('利润表假设', [
                ['假设项', '数值', '说明'],
                ['所得税率', $taxRate, '用于计算所得税费用'],
            ], [
                'header' => true,
                'widths' => ['A' => 18, 'B' => 16, 'C' => 36],
                'numberFormats' => ['B2' => Style::FORMAT_PERCENT],
                'styles' => ['A1:C1' => Style::header(), 'B2' => Style::inputCell()],
            ])
            ->addSheet('利润表', $rows, [
                'header' => true,
                'freeze' => 'B2',
                'widths' => ['A' => 20, 'B:'.$lastCol => 18],
                'numberFormats' => [
                    'B2:'.$lastCol.'3' => Style::FORMAT_ACCOUNTING,
                    'B4:'.$lastCol.'4' => Style::FORMAT_PERCENT,
                    'B6:'.$lastCol.'9' => Style::FORMAT_ACCOUNTING,
                    'B10:'.$lastCol.'10' => Style::FORMAT_PERCENT,
                    'B11:'.$lastCol.'12' => Style::FORMAT_CHANGE_PERCENT,
                ],
                'styles' => [
                    'A1:'.$lastCol.'1' => Style::header(),
                    'A4:'.$lastCol.'4' => Style::totalRow(),
                    'A9:'.$lastCol.'9' => Style::totalRow(),
                    'B2:'.$lastCol.'3' => Style::inputCell(),
                    'B6:'.$lastCol.'6' => Style::inputCell(),
                ],
                'conditionalFormats' => [
                    ['range' => 'B9:'.$lastCol.'9', 'type' => 'dataBar', 'color' => '4472C4'],
                    ['range' => 'B11:'.$lastCol.'12', 'type' => 'cellIs', 'operator' => 'lessThan', 'formula' => '0', 'color' => '008000'],
                ],
            ]);
    }

    /**
     * 资产负债表（资产与负债权益左右对照，自动计算合计、占比与平衡校验）。
     *
     * @param  array<string,mixed>  $options  可选 assets / liabilities / equity / period
     * @return Export 单工作表导出实例
     */
    public static function balanceSheet(array $options = []): Export
    {
        $assets = $options['assets'] ?? ['货币资金' => 1850000, '应收账款' => 960000, '存货' => 720000, '固定资产' => 3400000, '无形资产' => 450000];
        $liabilities = $options['liabilities'] ?? ['应付账款' => 680000, '短期借款' => 500000, '长期借款' => 1200000];
        $equity = $options['equity'] ?? ['实收资本' => 3000000, '未分配利润' => 2000000];
        if (! is_array($assets) || ! is_array($liabilities) || ! is_array($equity)) {
            throw new InvalidArgumentException('资产、负债与权益必须为关联数组');
        }
        $period = (string) ($options['period'] ?? '2026-12-31');
        $assetKeys = array_keys($assets);
        $liabKeys = array_keys($liabilities);
        $equityKeys = array_keys($equity);
        $currentAssets = max(1, min(3, count($assetKeys)));
        $currentLiab = max(1, min(2, count($liabKeys)));

        // 左栏构建资产明细，右栏构建负债与权益明细；合计仅累加明细行，避免把小计重复计入
        $left = [];
        $assetStart = 3;
        $assetDetailRows = [];
        $currentAssetRows = [];
        foreach ($assetKeys as $i => $name) {
            $excelRow = $assetStart + count($left);
            $left[] = [$name, (float) $assets[$name], ''];
            $assetDetailRows[] = $excelRow;
            $currentAssetRows[] = $excelRow;
            if ($i + 1 === $currentAssets) {
                $sum = implode('+', array_map(static fn (int $r): string => 'B'.$r, $currentAssetRows));
                $left[] = ['流动资产合计', '='.$sum, ''];
            }
        }
        $assetTotalRow = $assetStart + count($left);
        $assetTotalFormula = implode('+', array_map(static fn (int $r): string => 'B'.$r, $assetDetailRows));
        $left[] = ['资产总计', '='.$assetTotalFormula, '=1'];

        $right = [];
        $liabStart = 3;
        $liabDetailRows = [];
        $currentLiabRows = [];
        foreach ($liabKeys as $i => $name) {
            $excelRow = $liabStart + count($right);
            $right[] = [$name, (float) $liabilities[$name], ''];
            $liabDetailRows[] = $excelRow;
            $currentLiabRows[] = $excelRow;
            if ($i + 1 === $currentLiab) {
                $sum = implode('+', array_map(static fn (int $r): string => 'F'.$r, $currentLiabRows));
                $right[] = ['流动负债合计', '='.$sum, ''];
            }
        }
        $liabTotalRow = $liabStart + count($right);
        $liabTotalFormula = implode('+', array_map(static fn (int $r): string => 'F'.$r, $liabDetailRows));
        $right[] = ['负债合计', '='.$liabTotalFormula, ''];
        $equityStart = $liabTotalRow + 1;
        foreach ($equityKeys as $name) {
            $right[] = [$name, (float) $equity[$name], ''];
        }
        $equityTotalRow = $equityStart + count($equityKeys);
        $equitySum = implode('+', array_map(static fn (int $i): string => 'F'.($equityStart + $i), array_keys($equityKeys)));
        $right[] = ['所有者权益合计', '='.$equitySum, ''];
        $bothTotalRow = $equityTotalRow + 1;
        $right[] = ['负债和所有者权益总计', '=F'.$liabTotalRow.'+F'.$equityTotalRow, '=IFERROR(F'.$bothTotalRow.'/$B$'.$assetTotalRow.',0)'];

        $totalLines = max(count($left), count($right));
        $rows = [
            ['资产负债表', '', '', '', '编制日期', $period, ''],
            ['资产项目', '期末余额', '占比', '', '负债和所有者权益项目', '期末余额', '占比'],
        ];
        for ($i = 0; $i < $totalLines; $i++) {
            $excelRow = 3 + $i;
            $l = $left[$i] ?? ['', '', ''];
            $r = $right[$i] ?? ['', '', ''];
            if (isset($left[$i]) && ! str_contains((string) $left[$i][0], '合计') && ! str_contains((string) $left[$i][0], '总计')) {
                $l[2] = '=IFERROR(B'.$excelRow.'/$B$'.$assetTotalRow.',0)';
            }
            if (isset($right[$i]) && ! str_contains((string) $right[$i][0], '合计') && ! str_contains((string) $right[$i][0], '总计')) {
                $r[2] = '=IFERROR(F'.$excelRow.'/$B$'.$assetTotalRow.',0)';
            }
            $rows[] = [$l[0], $l[1], $l[2], '', $r[0], $r[1], $r[2]];
        }
        $checkRow = 3 + $totalLines;
        $rows[] = ['平衡校验（应为 0）', '=B'.$assetTotalRow.'-F'.$bothTotalRow, '', '', '', '', ''];

        return self::base('资产负债表.xlsx')
            ->addSheet('资产负债表', $rows, [
                'widths' => ['A' => 22, 'B' => 18, 'C' => 10, 'D' => 3, 'E' => 26, 'F' => 18, 'G' => 10],
                'styles' => [
                    'A1:G1' => ['bold' => true, 'font_size' => 14, 'align' => 'center', 'fill' => '1F4E78', 'color' => 'FFFFFF'],
                    'A2:C2' => Style::header(),
                    'E2:G2' => Style::header(),
                    'A'.$assetTotalRow.':C'.$assetTotalRow => Style::totalRow(),
                    'E'.$bothTotalRow.':G'.$bothTotalRow => Style::totalRow(),
                    'A'.$checkRow.':B'.$checkRow => Style::formulaCell(),
                ],
                'numberFormats' => [
                    'B3:B'.$assetTotalRow => Style::FORMAT_ACCOUNTING,
                    'C3:C'.$assetTotalRow => Style::FORMAT_PERCENT,
                    'F'.$liabStart.':F'.$bothTotalRow => Style::FORMAT_ACCOUNTING,
                    'G'.$liabStart.':G'.$bothTotalRow => Style::FORMAT_PERCENT,
                    'B'.$checkRow => Style::FORMAT_ACCOUNTING,
                ],
                'conditionalFormats' => [
                    ['range' => 'B'.$checkRow, 'type' => 'cellIs', 'operator' => 'notEqual', 'formula' => '0', 'fill' => 'FFC7CE', 'color' => '9C0006'],
                ],
                'freeze' => 'A3',
            ]);
    }

    /**
     * 预算执行分析表（差异额、执行率、红黄绿预警与数据验证）。
     *
     * @param  array<string,mixed>  $options  可选 items / warn_rate / over_rate
     * @return Export 单工作表导出实例
     */
    public static function budget(array $options = []): Export
    {
        $items = $options['items'] ?? [
            ['研发中心', '人员薪酬', 1200000, 1156000],
            ['研发中心', '云资源', 480000, 532000],
            ['市场部', '品牌推广', 600000, 540000],
            ['销售部', '差旅费', 220000, 208000],
            ['行政部', '办公采购', 150000, 162000],
        ];
        $warn = self::num($options, 'warn_rate', 0.90);
        $over = self::num($options, 'over_rate', 1.0);
        $last = count($items) + 1;
        $totalRow = $last + 1;

        $rows = [['部门', '费用科目', '预算金额', '实际发生', '差异额', '执行率', '状态']];
        foreach ($items as $i => $item) {
            $r = $i + 2;
            $rows[] = [
                (string) ($item[0] ?? ''),
                (string) ($item[1] ?? ''),
                (float) ($item[2] ?? 0),
                (float) ($item[3] ?? 0),
                '=D'.$r.'-C'.$r,
                '=IFERROR(D'.$r.'/C'.$r.',0)',
                '=IF(F'.$r.'>'.$over.',"超支",IF(F'.$r.'>='.$warn.',"预警","正常"))',
            ];
        }
        $rows[] = [
            '合计', '', '=SUM(C2:C'.$last.')', '=SUM(D2:D'.$last.')',
            '=D'.$totalRow.'-C'.$totalRow, '=IFERROR(D'.$totalRow.'/C'.$totalRow.',0)',
            '=IF(F'.$totalRow.'>'.$over.',"超支",IF(F'.$totalRow.'>='.$warn.',"预警","正常"))',
        ];

        return self::base('预算执行分析表.xlsx')
            ->addSheet('预算执行', $rows, [
                'header' => true,
                'freeze' => 'C2',
                'autofilter' => 'A1:G'.$last,
                'widths' => ['A' => 14, 'B' => 18, 'C:E' => 16, 'F' => 12, 'G' => 10],
                'numberFormats' => [
                    'C2:E'.$totalRow => Style::FORMAT_ACCOUNTING,
                    'F2:F'.$totalRow => Style::FORMAT_PERCENT,
                ],
                'styles' => ['A1:G1' => Style::header(), 'A'.$totalRow.':G'.$totalRow => Style::totalRow(), 'C2:D'.$last => Style::inputCell()],
                'dataValidations' => [
                    ['range' => 'C2:D'.$last, 'type' => 'decimal', 'operator' => 'greaterThanOrEqual', 'formula1' => '0'],
                ],
                'conditionalFormats' => [
                    ['range' => 'G2:G'.$totalRow, 'type' => 'containsText', 'text' => '超支', 'fill' => 'FFC7CE', 'color' => '9C0006', 'bold' => true],
                    ['range' => 'G2:G'.$totalRow, 'type' => 'containsText', 'text' => '预警', 'fill' => 'FFEB9C', 'color' => '9C6500', 'bold' => true],
                    ['range' => 'G2:G'.$totalRow, 'type' => 'containsText', 'text' => '正常', 'fill' => 'C6EFCE', 'color' => '006100'],
                    ['range' => 'F2:F'.$last, 'type' => 'dataBar', 'color' => '4472C4'],
                ],
            ]);
    }

    /**
     * 投资组合风险收益分析（持仓权重、夏普比率、Beta、相关性、最大回撤、HHI 集中度）。
     *
     * @param  array<string,mixed>  $options  可选 holdings / returns / benchmark / risk_free
     * @return Export 三工作表导出实例
     */
    public static function portfolio(array $options = []): Export
    {
        $holdings = $options['holdings'] ?? [
            ['沪深300ETF', 500000, 565000, 0.18],
            ['中证500ETF', 300000, 324000, 0.22],
            ['国债ETF', 400000, 412000, 0.04],
            ['黄金ETF', 200000, 238000, 0.16],
        ];
        $returns = $options['returns'] ?? [0.032, -0.018, 0.045, 0.021, -0.026, 0.038, 0.015, -0.012, 0.041, 0.028, -0.009, 0.036];
        $benchmark = $options['benchmark'] ?? [0.025, -0.022, 0.038, 0.016, -0.031, 0.029, 0.011, -0.016, 0.034, 0.020, -0.014, 0.028];
        $riskFree = self::num($options, 'risk_free', 0.02);
        $hLast = count($holdings) + 1;
        $rLast = count($returns) + 1;

        $holdRows = [['资产名称', '期初市值', '期末市值', '盈亏', '收益率', '权重', '年化波动率']];
        foreach ($holdings as $i => $item) {
            $r = $i + 2;
            $holdRows[] = [
                (string) ($item[0] ?? ''),
                (float) ($item[1] ?? 0),
                (float) ($item[2] ?? 0),
                '=C'.$r.'-B'.$r,
                '=IFERROR(D'.$r.'/B'.$r.',0)',
                '=IFERROR(C'.$r.'/SUM($C$2:$C$'.$hLast.'),0)',
                (float) ($item[3] ?? 0),
            ];
        }
        $holdRows[] = ['合计', '=SUM(B2:B'.$hLast.')', '=SUM(C2:C'.$hLast.')', '=C'.($hLast + 1).'-B'.($hLast + 1), '=IFERROR(D'.($hLast + 1).'/B'.($hLast + 1).',0)', '=SUM(F2:F'.$hLast.')', '=SUMPRODUCT(F2:F'.$hLast.',G2:G'.$hLast.')'];

        $histRows = [['月份', '组合收益率', '基准收益率', '组合累计净值', '回撤']];
        foreach ($returns as $i => $ret) {
            $r = $i + 2;
            $histRows[] = [
                'M'.($i + 1),
                (float) $ret,
                (float) ($benchmark[$i] ?? 0),
                $i === 0 ? '=1+B'.$r : '=D'.($r - 1).'*(1+B'.$r.')',
                '=D'.$r.'/MAX($D$2:D'.$r.')-1',
            ];
        }

        $analysis = [
            ['组合指标', '数值', '说明'],
            ['组合期初总市值', '=持仓明细!B'.($hLast + 1), '元'],
            ['组合期末总市值', '=持仓明细!C'.($hLast + 1), '元'],
            ['组合总收益率', '=持仓明细!E'.($hLast + 1), '按市值变动计算'],
            ['加权收益率', '=SUMPRODUCT(持仓明细!E2:E'.$hLast.',持仓明细!F2:F'.$hLast.')', '按期末权重加权'],
            ['组合加权波动率', '=持仓明细!G'.($hLast + 1), '按期末权重加权'],
            ['无风险利率', $riskFree, '可编辑假设（年化）'],
            ['夏普比率', '=IFERROR((B5-B7)/B6,0)', '超额收益 / 波动率'],
            ['Beta（相对基准）', '=SLOPE(历史收益!B2:B'.$rLast.',历史收益!C2:C'.$rLast.')', '系统性风险系数'],
            ['Alpha（月度）', '=INTERCEPT(历史收益!B2:B'.$rLast.',历史收益!C2:C'.$rLast.')', '超额收益截距'],
            ['与基准相关系数', '=CORREL(历史收益!B2:B'.$rLast.',历史收益!C2:C'.$rLast.')', '皮尔逊相关系数'],
            ['历史年化波动率', '=STDEV.S(历史收益!B2:B'.$rLast.')*SQRT(12)', '样本标准差 × √12'],
            ['最大回撤', '=MIN(历史收益!E2:E'.$rLast.')', '区间内最大净值回落'],
            ['集中度 HHI', '=SUMSQ(持仓明细!F2:F'.$hLast.')', '权重平方和，越接近 1 越集中'],
        ];

        return self::base('投资组合分析报告.xlsx')
            ->addSheet('持仓明细', $holdRows, [
                'header' => true,
                'freeze' => 'B2',
                'widths' => ['A' => 18, 'B:D' => 16, 'E:G' => 14],
                'numberFormats' => [
                    'B2:D'.($hLast + 1) => Style::FORMAT_ACCOUNTING,
                    'E2:F'.($hLast + 1) => Style::FORMAT_PERCENT,
                    'G2:G'.($hLast + 1) => Style::FORMAT_PERCENT,
                ],
                'styles' => ['A1:G1' => Style::header(), 'A'.($hLast + 1).':G'.($hLast + 1) => Style::totalRow()],
                'conditionalFormats' => [
                    ['range' => 'F2:F'.$hLast, 'type' => 'dataBar', 'color' => '4472C4'],
                ],
            ])
            ->addSheet('历史收益', $histRows, [
                'header' => true,
                'freeze' => 'B2',
                'widths' => ['A' => 10, 'B:E' => 16],
                'numberFormats' => ['B2:C'.$rLast => Style::FORMAT_PERCENT, 'D2:D'.$rLast => '0.0000', 'E2:E'.$rLast => Style::FORMAT_PERCENT],
                'styles' => ['A1:E1' => Style::header()],
                'conditionalFormats' => [
                    ['range' => 'E2:E'.$rLast, 'type' => 'cellIs', 'operator' => 'lessThan', 'formula' => '0', 'color' => '008000'],
                ],
            ])
            ->addSheet('组合分析', $analysis, [
                'header' => true,
                'widths' => ['A' => 24, 'B' => 18, 'C' => 40],
                'numberFormats' => ['B2:B3' => Style::FORMAT_ACCOUNTING, 'B4:B7' => Style::FORMAT_PERCENT, 'B8:B10' => '0.0000', 'B11:B13' => Style::FORMAT_PERCENT, 'B14' => '0.0000'],
                'styles' => ['A1:C1' => Style::header(), 'B7' => Style::inputCell(), 'A2:B5' => Style::totalRow()],
            ]);
    }

    /**
     * 债券定价、应计利息与收益率敏感性分析。
     *
     * @param  array<string,mixed>  $options  可选 settlement / maturity / issue / rate /
     *                                       yld / redemption / frequency / basis
     * @return Export 三工作表导出实例
     */
    public static function bondPricing(array $options = []): Export
    {
        $settlement = self::date($options, 'settlement', '2026-06-15');
        $maturity = self::date($options, 'maturity', '2029-06-15');
        $issue = self::date($options, 'issue', '2026-01-01');
        $rate = self::num($options, 'rate', 0.045);
        $yld = self::num($options, 'yld', 0.05);
        $redemption = self::num($options, 'redemption', 100.0);
        $frequency = self::frequency($options, 2);
        $basis = max(0, min(4, (int) self::num($options, 'basis', 0)));

        $params = [
            ['债券参数', '数值', '说明'],
            ['结算日', $settlement, 'YYYY-MM-DD'],
            ['到期日', $maturity, 'YYYY-MM-DD'],
            ['发行日', $issue, 'YYYY-MM-DD'],
            ['票面利率', $rate, '年化'],
            ['到期收益率', $yld, '年化'],
            ['赎回价格', $redemption, '通常为 100'],
            ['年付息次数', $frequency, '1 / 2 / 4'],
            ['日计数基准', $basis, '0=30/360，1=实际/实际，2=实际/360，3=实际/365，4=欧洲30/360'],
        ];

        $quoted = '结算日,到期日,票面利率,到期收益率,赎回价格,年付息次数,日计数基准';
        $metrics = [
            ['估值指标', '数值', '说明'],
            ['债券干净价格', '=PRICE('.$quoted.')', '每 100 元面额'],
            ['反推到期收益率', '=YIELD(结算日,到期日,票面利率,B2,赎回价格,年付息次数,日计数基准)', '对 B2 价格校验'],
            ['麦考利久期', '=DURATION('.$quoted.')', '年'],
            ['修正久期', '=MDURATION('.$quoted.')', '利率变动 1% 的价格弹性'],
            ['应计利息', '=ACCRINT(发行日,结算日,结算日,票面利率,赎回价格,年付息次数,日计数基准)', '按结算日至利息日估算'],
            ['剩余付息次数', '=COUPNUM(结算日,到期日,年付息次数,日计数基准)', '期'],
            ['本周期计息天数', '=COUPDAYS(结算日,到期日,年付息次数,日计数基准)', '天'],
            ['距下次付息天数', '=COUPDAYSNC(结算日,到期日,年付息次数,日计数基准)', '天'],
            ['贴现收益率', '=YIELDDISC(结算日,到期日,B2,赎回价格,日计数基准)', '按干净价格折算'],
            ['价格利率弹性估算', '=-B5*B2*0.01', '修正久期 × 价格 × -1%'],
        ];

        $sensitivity = [['收益率', '债券价格', '较基准价格变动', '修正久期']];
        for ($i = -4; $i <= 4; $i++) {
            $r = $i + 6;
            $stepYield = $yld + $i * 0.0025;
            $sensitivity[] = [
                $stepYield,
                '=PRICE(结算日,到期日,票面利率,A'.$r.',赎回价格,年付息次数,日计数基准)',
                '=IFERROR(B'.$r.'/$B$6-1,0)',
                '=MDURATION(结算日,到期日,票面利率,A'.$r.',赎回价格,年付息次数,日计数基准)',
            ];
        }

        return self::base('债券定价与敏感性分析.xlsx')
            ->setDefinedNames([
                '结算日' => '债券参数!$B$2',
                '到期日' => '债券参数!$B$3',
                '发行日' => '债券参数!$B$4',
                '票面利率' => '债券参数!$B$5',
                '到期收益率' => '债券参数!$B$6',
                '赎回价格' => '债券参数!$B$7',
                '年付息次数' => '债券参数!$B$8',
                '日计数基准' => '债券参数!$B$9',
            ])
            ->addSheet('债券参数', $params, [
                'header' => true,
                'widths' => ['A' => 18, 'B' => 18, 'C' => 56],
                'numberFormats' => ['B2:B4' => Style::FORMAT_DATE, 'B5:B6' => Style::FORMAT_PERCENT, 'B7' => '0.00'],
                'styles' => ['A1:C1' => Style::header(), 'B2:B9' => Style::inputCell()],
                'dataValidations' => [
                    ['range' => 'B8', 'type' => 'list', 'formula1' => '"1,2,4"'],
                    ['range' => 'B9', 'type' => 'whole', 'operator' => 'between', 'formula1' => '0', 'formula2' => '4'],
                ],
            ])
            ->addSheet('估值指标', $metrics, [
                'header' => true,
                'widths' => ['A' => 22, 'B' => 18, 'C' => 44],
                'numberFormats' => ['B2:B3' => '0.0000', 'B4:B5' => '0.0000', 'B6' => Style::FORMAT_CURRENCY, 'B7:B8' => '0', 'B9:B10' => '0.0000', 'B11' => Style::FORMAT_CHANGE],
                'styles' => ['A1:C1' => Style::header(), 'A2:B5' => Style::totalRow()],
            ])
            ->addSheet('收益率敏感性', $sensitivity, [
                'header' => true,
                'widths' => ['A' => 14, 'B' => 16, 'C' => 20, 'D' => 14],
                'numberFormats' => ['A2:A10' => Style::FORMAT_PERCENT, 'B2:B10' => '0.0000', 'C2:C10' => Style::FORMAT_CHANGE_PERCENT, 'D2:D10' => '0.0000'],
                'styles' => ['A1:D1' => Style::header(), 'A6:D6' => Style::totalRow()],
                'conditionalFormats' => [
                    ['range' => 'B2:B10', 'type' => 'colorScale', 'colors' => ['F8696B', 'FFEB84', '63BE7B']],
                ],
            ]);
    }

    /**
     * 读取数值型选项并给出默认值。
     *
     * @param  array<string,mixed>  $options  选项数组
     * @param  string  $key  参数键
     * @param  float  $default  默认值
     * @return float 数值
     */
    private static function num(array $options, string $key, float $default): float
    {
        return isset($options[$key]) && is_numeric($options[$key]) ? (float) $options[$key] : $default;
    }

    /**
     * 读取并规范化付息/还款频率（仅允许 1/2/4/12）。
     *
     * @param  array<string,mixed>  $options  选项数组
     * @param  int  $default  默认频率
     * @return int 合法频率
     */
    private static function frequency(array $options, int $default = 12): int
    {
        $value = (int) self::num($options, 'frequency', $default);

        return in_array($value, [1, 2, 4, 12], true) ? $value : $default;
    }

    /**
     * 读取并校验 ISO 日期（统一为 YYYY-MM-DD）。
     *
     * @param  array<string,mixed>  $options  选项数组
     * @param  string  $key  参数键
     * @param  string  $default  默认日期
     * @return string 规范化日期
     */
    private static function date(array $options, string $key, string $default): string
    {
        $raw = isset($options[$key]) ? (string) $options[$key] : $default;
        if ($raw instanceof DateTimeImmutable) {
            return $raw->format('Y-m-d');
        }

        return self::normalizeDate($raw);
    }

    /**
     * 将日期文本或 DateTime 转为 YYYY-MM-DD。
     *
     * @param  string  $value  日期文本
     * @return string 规范化日期
     */
    private static function normalizeDate(string $value): string
    {
        $trimmed = trim($value);
        if (preg_match('/^\d{4}-\d{1,2}-\d{1,2}$/', $trimmed) === 1) {
            try {
                return (new DateTimeImmutable($trimmed))->format('Y-m-d');
            } catch (\Throwable) {
                return $trimmed;
            }
        }

        return $trimmed;
    }
}
