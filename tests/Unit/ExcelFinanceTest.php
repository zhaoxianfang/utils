<?php

/**
 * Excel 财务函数、数组常量与复杂财务数据格式回归测试。
 */

declare(strict_types=1);

namespace zxf\Utils\Tests\Unit;

use ZipArchive;
use zxf\Utils\Files\File;
use zxf\Utils\Office\Excel\Export;
use zxf\Utils\Office\Excel\Finance;
use zxf\Utils\Office\Excel\Formula;
use zxf\Utils\Office\Excel\Import;
use zxf\Utils\Office\Excel\Style;
use zxf\Utils\Tests\Assert;
use zxf\Utils\Tests\TestCase;

final class ExcelFinanceTest extends TestCase
{
    /**
     * 资金时间价值与摊还计划函数。
     */
    public function testTimeValueOfMoney(): void
    {
        $f = new Formula();
        Assert::true(abs((float) $f->evaluate('=PV(0.1,10,-100)') - 614.456711) < 1e-5);
        Assert::true(abs((float) $f->evaluate('=FV(0.1,10,-100)') - 1593.74246) < 1e-5);
        Assert::true(abs((float) $f->evaluate('=PMT(0.1,10,1000)') + 162.745395) < 1e-5);
        Assert::true(abs((float) $f->evaluate('=NPER(0.1,150,-1000)') - 11.526705) < 1e-5);
        Assert::true(abs((float) $f->evaluate('=RATE(10,-100,600)') - 0.105580) < 1e-4);
        Assert::true(abs((float) $f->evaluate('=IPMT(0.1/12,1,36,100000)') + 833.333333) < 1e-5);
        Assert::true(abs((float) $f->evaluate('=PPMT(0.1/12,1,36,100000)') + 2393.385386) < 1e-5);
        Assert::true(abs((float) $f->evaluate('=CUMIPMT(0.1/12,36,100000,1,12,0)') + 8646.377592) < 1e-4);
        Assert::true(abs((float) $f->evaluate('=CUMPRINC(0.1/12,36,100000,1,12,0)') + 30074.247041) < 1e-4);
        // 每期利息 + 每期本金必须等于等额月供
        $pmt = (float) $f->evaluate('=PMT(0.1/12,36,100000)');
        $ipmt = (float) $f->evaluate('=IPMT(0.1/12,7,36,100000)');
        $ppmt = (float) $f->evaluate('=PPMT(0.1/12,7,36,100000)');
        Assert::true(abs($ipmt + $ppmt - $pmt) < 1e-8);
        // 累计利息 + 累计本金 == 期数 * 月供
        $cumSum = (float) $f->evaluate('=CUMIPMT(0.1/12,36,100000,1,12,0)')
            + (float) $f->evaluate('=CUMPRINC(0.1/12,36,100000,1,12,0)');
        Assert::true(abs($cumSum - $pmt * 12) < 1e-6);
        Assert::true(abs((float) $f->evaluate('=EFFECT(0.1,12)') - 0.104713067) < 1e-7);
        Assert::true(abs((float) $f->evaluate('=NOMINAL(0.104713067,12)') - 0.1) < 1e-7);
        Assert::true(abs((float) $f->evaluate('=RRI(5,1000,1610.51)') - 0.1) < 1e-5);
        Assert::true(abs((float) $f->evaluate('=PDURATION(0.1,1000,1610.51)') - 5) < 1e-5);
        Assert::true(abs((float) $f->evaluate('=FVSCHEDULE(1000,{0.1,0.1})') - 1210) < 1e-8);
    }

    /**
     * NPV / XNPV / IRR / XIRR / MIRR 现金流估值函数。
     */
    public function testCashFlowValuation(): void
    {
        $f = new Formula([
            'CF' => [
                [-10000, 3000, 4000, 5000],
                [-120000, 39000, 30000, 21000, 37000, 46000],
            ],
            'D' => [
                [45658, 45789, 45962, 46113],
            ],
        ]);
        Assert::true(abs((float) $f->evaluate('=NPV(0.1,CF!B1:D1)') - ($f->evaluate('=NPV(0.1,3000,4000,5000)'))) < 1e-8);
        $npv = (float) $f->evaluate('=NPV(0.1,-1000,300,400,500)');
        Assert::true(abs($npv + 19.124377) < 1e-5);
        $irr = (float) $f->evaluate('=IRR(CF!A1:D1)');
        Assert::true(abs((float) $f->evaluate('=NPV('.$irr.',CF!A1:D1)')) < 1e-6);
        $xirr = (float) $f->evaluate('=XIRR(CF!A1:D1,D!A1:D1)');
        Assert::true($xirr > 0.08 && $xirr < 0.30);
        $xnpv = (float) $f->evaluate('=XNPV(0.1,CF!A1:D1,D!A1:D1)');
        Assert::true(is_finite($xnpv));
        Assert::true(abs((float) $f->evaluate('=XNPV('.$xirr.',CF!A1:D1,D!A1:D1)')) < 1e-4);
        // 官方 MIRR 示例：13% / -5% / 13%
        Assert::true(abs((float) $f->evaluate('=MIRR(CF!A2:F2,0.1,0.12)') - 0.126094) < 1e-5);
        Assert::true(abs((float) $f->evaluate('=MIRR({-120000,39000,30000,21000},0.1,0.12)') + 0.048045) < 1e-5);
        Assert::same('#NUM!', $f->evaluate('=IRR(CF!B1:D1)'));
        Assert::same('#DIV/0!', $f->evaluate('=MIRR(CF!B1:D1,0.1,0.12)'));
    }

    /**
     * 固定资产五种折旧函数。
     */
    public function testDepreciation(): void
    {
        $f = new Formula();
        Assert::equals(18000.0, $f->evaluate('=SLN(100000,10000,5)'));
        Assert::equals(30000.0, $f->evaluate('=SYD(100000,10000,5,1)'));
        Assert::equals(6000.0, $f->evaluate('=SYD(100000,10000,5,5)'));
        Assert::equals(40000.0, $f->evaluate('=DDB(100000,10000,5,1)'));
        Assert::equals(24000.0, $f->evaluate('=DDB(100000,10000,5,2)'));
        Assert::equals(369000.0, $f->evaluate('=DB(1000000,100000,5,1)'));
        Assert::equals(40000.0, $f->evaluate('=VDB(100000,10000,5,0,1)'));
        Assert::equals(90000.0, $f->evaluate('=VDB(100000,10000,5,0,5)'));
        Assert::equals(90000.0, (float) $f->evaluate('=VDB(100000,10000,5,0,5,2,TRUE)'));
        Assert::same('#NUM!', $f->evaluate('=SLN(100000,10000,0)'));
    }

    /**
     * 债券计息、票息日期、贴现与分数报价函数。
     */
    public function testBondAndInterestFunctions(): void
    {
        $f = new Formula();
        Assert::true(abs((float) $f->evaluate('=ACCRINT(39508,39691,39569,0.1,1000,2,0)') - 16.666667) < 1e-5);
        Assert::true(abs((float) $f->evaluate('=ACCRINT(39512,39691,39569,0.1,1000,2,0,FALSE)') - 15.555556) < 1e-5);
        Assert::true(abs((float) $f->evaluate('=ACCRINT(39543,39691,39569,0.1,1000,2,0,TRUE)') - 7.222222) < 1e-5);
        Assert::true(abs((float) $f->evaluate('=ACCRINTM(DATE(2025,1,1),DATE(2026,1,1),0.05,1000,3)') - 50.0) < 1e-5);
        Assert::equals(4.0, $f->evaluate('=COUPNUM(DATE(2026,1,15),DATE(2028,1,15),2,0)'));
        Assert::equals(0.0, $f->evaluate('=COUPDAYBS(DATE(2026,1,15),DATE(2028,1,15),2,0)'));
        Assert::equals(180.0, $f->evaluate('=COUPDAYS(DATE(2026,1,15),DATE(2028,1,15),2,0)'));
        Assert::equals(180.0, $f->evaluate('=COUPDAYSNC(DATE(2026,1,15),DATE(2028,1,15),2,0)'));
        $price = (float) $f->evaluate('=PRICE(DATE(2026,1,15),DATE(2028,1,15),0.05,0.06,100,2,0)');
        Assert::true(abs($price - 98.141451) < 1e-5);
        $yield = (float) $f->evaluate('=YIELD(DATE(2026,1,15),DATE(2028,1,15),0.05,'.$price.',100,2,0)');
        Assert::true(abs($yield - 0.06) < 1e-6);
        $duration = (float) $f->evaluate('=DURATION(DATE(2026,1,15),DATE(2028,1,15),0.05,0.06,100,2,0)');
        $modified = (float) $f->evaluate('=MDURATION(DATE(2026,1,15),DATE(2028,1,15),0.05,0.06,100,2,0)');
        Assert::true(abs($modified - $duration / 1.03) < 1e-8);
        Assert::true(abs((float) $f->evaluate('=TBILLPRICE(DATE(2026,1,1),DATE(2026,4,1),0.05)') - 98.75) < 1e-8);
        Assert::true(abs((float) $f->evaluate('=TBILLYIELD(DATE(2026,1,1),DATE(2026,4,1),98.75)') - 0.050632911) < 1e-8);
        Assert::true(abs((float) $f->evaluate('=DOLLARDE(1.02,16)') - 1.125) < 1e-8);
        Assert::true(abs((float) $f->evaluate('=DOLLARDE(1.1,32)') - 1.3125) < 1e-8);
        Assert::true(abs((float) $f->evaluate('=DOLLARFR(1.125,16)') - 1.02) < 1e-8);
        Assert::true(abs((float) $f->evaluate('=DISC(DATE(2026,1,1),DATE(2027,1,1),95,100,3)') - 0.05) < 1e-8);
        Assert::true(abs((float) $f->evaluate('=INTRATE(DATE(2026,1,1),DATE(2027,1,1),1000,1050,3)') - 0.05) < 1e-8);
    }

    /**
     * 财务统计、回归、工作日与查找函数。
     */
    public function testStatisticsDatesAndLookup(): void
    {
        $f = new Formula([
            'M' => [
                ['华东', 'A', 100, 0.1],
                ['华南', 'A', 200, 0.2],
                ['华东', 'B', 300, 0.3],
            ],
        ]);
        Assert::true(abs((float) $f->evaluate('=STDEV.S(2,4,4,4,5,5,7,9)') - 2.13809) < 1e-5);
        Assert::true(abs((float) $f->evaluate('=VAR.P(2,4,4,4,5,5,7,9)') - 4.0) < 1e-8);
        Assert::true(abs((float) $f->evaluate('=CORREL({1,2,3},{2,4,6})') - 1.0) < 1e-10);
        Assert::true(abs((float) $f->evaluate('=SLOPE({3,5,7},{1,2,3})') - 2.0) < 1e-10);
        Assert::true(abs((float) $f->evaluate('=INTERCEPT({3,5,7},{1,2,3})') - 1.0) < 1e-10);
        Assert::true(abs((float) $f->evaluate('=FORECAST.LINEAR(4,{3,5,7},{1,2,3})') - 9.0) < 1e-10);
        Assert::equals(30.0, $f->evaluate('=LARGE({10,20,30},1)'));
        Assert::equals(10.0, $f->evaluate('=SMALL({10,20,30},1)'));
        Assert::equals(2.5, $f->evaluate('=RANK.AVG(5,{1,5,5,9},0)'));
        Assert::true(abs((float) $f->evaluate('=PERCENTILE.INC({1,2,3,4},0.5)') - 2.5) < 1e-10);
        Assert::true(abs((float) $f->evaluate('=QUARTILE.EXC({1,2,3,4,5},2)') - 3.0) < 1e-10);
        Assert::equals(300.0, $f->evaluate('=MAXIFS(M!C1:C3,M!A1:A3,"华东")'));
        Assert::equals(100.0, $f->evaluate('=MINIFS(M!C1:C3,M!A1:A3,"华东")'));
        Assert::equals(180.0, $f->evaluate('=DAYS360(DATE(2026,1,1),DATE(2026,7,1))'));
        Assert::true(abs((float) $f->evaluate('=YEARFRAC(DATE(2026,1,1),DATE(2027,1,1),3)') - 365 / 365) < 1e-8);
        Assert::equals(23, $f->evaluate('=NETWORKDAYS(DATE(2026,1,1),DATE(2026,1,31))'));
        Assert::equals(22, $f->evaluate('=NETWORKDAYS(DATE(2026,1,1),DATE(2026,1,31),DATE(2026,1,2))'));
        Assert::equals(46037.0, $f->evaluate('=WORKDAY(DATE(2026,1,1),10)'));
        Assert::equals(2.0, $f->evaluate('=XLOOKUP("B",{"A","B","C"},{1,2,3})'));
        Assert::same('偏高', $f->evaluate('=SWITCH("B","A","正常","B","偏高","未知")'));
        Assert::equals(250.0, $f->evaluate('=MROUND(249,10)'));
        Assert::same('1,234.50', $f->evaluate('=FIXED(1234.5,2)'));
        Assert::equals(1234.5, $f->evaluate('=NUMBERVALUE("1.234,50",",",".")'));
        Assert::equals(-8.0, $f->evaluate('=FLOOR.MATH(-6.7,2)'));
        Assert::equals(-6.0, $f->evaluate('=FLOOR.MATH(-6.7,2,1)'));
        Assert::same('#NAME?', $f->evaluate('=UNKNOWN_FIN_FUNC(1,2)'));
        Assert::same('#NUM!', $f->evaluate('=EFFECT(-0.1,12)'));
    }

    /**
     * 财务数字格式、迭代计算配置与公式缓存值导出/回读。
     */
    public function testFinancialFormatsAndIterativeCalc(): void
    {
        $dir = sys_get_temp_dir().'/zxf_finance_test_'.bin2hex(random_bytes(4));
        mkdir($dir, 0755, true);
        $path = $dir.'/finance.xlsx';
        try {
            $binary = Export::make()
                ->setFileName('财务模型.xlsx')
                ->setCalcMode('auto', true, true, 50, 0.0001)
                ->addSheet('财务', [
                    ['项目', '金额', '增长率', '结算日'],
                    ['营业收入', 123456.78, '=PMT(0.05,12,100000)', new \DateTimeImmutable('2026-12-23')],
                    ['合计', '=SUM(B2:B2)', '=B3/B2', new \DateTimeImmutable('2026-12-31')],
                ], [
                    'formulas' => true,
                    'header' => true,
                    'numberFormats' => [
                        'B2:B3' => Style::money()['format'],
                        'C3' => Style::FORMAT_PERCENT_ACCOUNTING,
                        'D2:D3' => Style::FORMAT_DATE_CN,
                    ],
                    'styles' => ['A3:C3' => Style::totalRow(), 'C2' => Style::inputCell()],
                    'conditionalFormats' => [
                        ['range' => 'B2:B3', 'type' => 'dataBar', 'color' => '4472C4'],
                        ['range' => 'C3', 'type' => 'cellIs', 'operator' => 'lessThan', 'formula' => '0', 'color' => '008000'],
                    ],
                    'dataValidations' => [
                        ['range' => 'C2', 'type' => 'decimal', 'operator' => 'between', 'formula1' => '0', 'formula2' => '1'],
                    ],
                ])
                ->output();
            Assert::true(str_contains($binary, 'PK'));
            file_put_contents($path, $binary);
            $zip = new ZipArchive();
            Assert::same(true, $zip->open($path));
            $workbook = $zip->getFromName('xl/workbook.xml');
            Assert::true(is_string($workbook));
            Assert::true(str_contains($workbook, 'iterate="1"') && str_contains($workbook, 'iterateCount="50"'));
            $zip->close();
            $read = Import::read($path, ['with_meta' => true, 'include_styles' => true]);
            $rows = $read['财务']['rows'];
            Assert::true(abs((float) $rows[1][2] - (-11282.541)) < 0.01);
            Assert::true(abs((float) $rows[2][1] - 123456.78) < 0.01);
            Assert::true(str_contains((string) $read['财务']['cell_styles']['B2']['format'], '¥'));
            Assert::same(Style::FORMAT_DATE_CN, $read['财务']['cell_styles']['D2']['format']);
            Assert::true(count($read['财务']['conditional_formats']) >= 2);
            Assert::true(count($read['财务']['validations']) >= 1);

            // 非法自定义数字格式应被拒绝
            $rejected = false;
            try {
                Export::make()->addSheet('S', [['A']], ['numberFormats' => ['A1' => str_repeat('#', 300)]])->output();
            } catch (\InvalidArgumentException) {
                $rejected = true;
            }
            Assert::true($rejected);
        } finally {
            if (is_dir($dir)) {
                File::safeDeleteDirectory($dir);
            }
        }
    }

    /**
     * 八类财务模型模板：公式缓存值正确、无错误值、落盘只读。
     */
    public function testFinanceTemplates(): void
    {
        $dir = sys_get_temp_dir().'/zxf_finance_models_'.bin2hex(random_bytes(4));
        mkdir($dir, 0755, true);
        try {
            $templates = [
                'loanSchedule', 'depreciation', 'cashFlow', 'incomeStatement',
                'balanceSheet', 'budget', 'portfolio', 'bondPricing',
            ];
            foreach ($templates as $name) {
                $path = $dir.'/'.$name.'.xlsx';
                $export = Finance::$name();
                Assert::same($path, $export->save($path));
                Assert::same(0444, fileperms($path) & 0777);
                $read = Import::read($path);
                foreach ($read as $sheet) {
                    foreach ($sheet['rows'] as $row) {
                        foreach ($row as $value) {
                            Assert::false(is_string($value) && in_array($value, Formula::ERROR_CODES, true));
                        }
                    }
                }
            }
            $loan = Import::read($dir.'/loanSchedule.xlsx');
            Assert::true(abs((float) $loan['还款计划']['rows'][60][7]) < 0.001);
            Assert::true(abs((float) $loan['贷款参数']['rows'][8][1] + 126784.5206) < 0.01);
            $balance = Import::read($dir.'/balanceSheet.xlsx');
            Assert::equals(7380000.0, (float) $balance['资产负债表']['rows'][8][1]);
            Assert::equals(0.0, (float) $balance['资产负债表']['rows'][11][1]);
            $cash = Import::read($dir.'/cashFlow.xlsx');
            Assert::true(abs((float) $cash['估值汇总']['rows'][1][1] - 74801.1499) < 0.01);
            Assert::true((float) $cash['估值汇总']['rows'][2][1] > 0.1);
            $bond = Import::read($dir.'/bondPricing.xlsx');
            Assert::true(abs((float) $bond['估值指标']['rows'][1][1] - 98.622969) < 0.001);
            Assert::true(abs((float) $bond['估值指标']['rows'][2][1] - 0.05) < 1e-6);
        } finally {
            if (is_dir($dir)) {
                File::safeDeleteDirectory($dir);
            }
        }
    }
}
