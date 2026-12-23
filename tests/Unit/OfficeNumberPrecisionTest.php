<?php

declare(strict_types=1);

namespace zxf\Utils\Tests\Unit;

use zxf\Utils\Office\Excel\Csv;
use zxf\Utils\Office\Excel\Excel;
use zxf\Utils\Office\Excel\Export;
use zxf\Utils\Office\Excel\Formula;
use zxf\Utils\Office\Excel\Structured;
use zxf\Utils\Office\OfficeUtil;
use zxf\Utils\Tests\Assert;
use zxf\Utils\Tests\TestCase;

/**
 * 浮点数、精度数、超长数字、超长数字字符串与空数据专项回归测试
 */
class OfficeNumberPrecisionTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir().'/zxf_number_precision_'.bin2hex(random_bytes(4));
        mkdir($this->tmpDir, 0755, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->tmpDir.'/*') ?: [] as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
        @rmdir($this->tmpDir);
    }

    /**
     * 数值文本识别：空数据、整数、浮点、超长数字与非法数值
     */
    public function testParseNumberText(): void
    {
        Assert::null(OfficeUtil::parseNumberText(null), 'null 应返回 null');
        Assert::null(OfficeUtil::parseNumberText(''), '空串应返回 null');
        Assert::null(OfficeUtil::parseNumberText(" \t\r\n "), '纯空白应返回 null');

        Assert::same(0, OfficeUtil::parseNumberText('0'), '零');
        Assert::same(0, OfficeUtil::parseNumberText('-000'), '负零整数');
        Assert::same(42, OfficeUtil::parseNumberText('+42'), '正号整数');
        Assert::same('00123', OfficeUtil::parseNumberText('00123'), '前导零编号保持字符串');
        Assert::same(123, OfficeUtil::parseNumberText('00123', false), '关闭保真时可转为整数');
        Assert::same(9007199254740993, OfficeUtil::parseNumberText('9007199254740993'), '2^53+1 整数不丢精度');
        Assert::same(-9007199254740993, OfficeUtil::parseNumberText('-9007199254740993'), '负 2^53+1 整数不丢精度');
        Assert::same(PHP_INT_MAX, OfficeUtil::parseNumberText((string) PHP_INT_MAX), 'PHP 最大整数');
        Assert::same(PHP_INT_MIN, OfficeUtil::parseNumberText((string) PHP_INT_MIN), 'PHP 最小整数');

        // 19 位仍在 64 位整数范围内，应无损返回 int；20 位及以上超界则保持精确字符串
        Assert::same(6222021234567890123, OfficeUtil::parseNumberText('6222021234567890123'), '19 位整数按 int 无损保留');
        Assert::same('9223372036854775808', OfficeUtil::parseNumberText('9223372036854775808'), '越界正整数保持字符串');
        Assert::same('62220212345678901234', OfficeUtil::parseNumberText('62220212345678901234'), '20 位银行卡号保持字符串');
        Assert::same('123456789012345678901234567890', OfficeUtil::parseNumberText('123456789012345678901234567890'), '30 位超长数字保持字符串');
        Assert::same('0013800123456789', OfficeUtil::parseNumberText('0013800123456789'), '前导零编号保持字符串');

        Assert::same(0.12345678901234566, OfficeUtil::parseNumberText('0.12345678901234566'), '17 位有效数字浮点保真');
        Assert::same('0.12345678901234567890123456789', OfficeUtil::parseNumberText('0.12345678901234567890123456789'), '超精度小数保持字符串');
        Assert::same(1000.0, OfficeUtil::parseNumberText('1E+3'), '科学计数法');
        Assert::same('1e400', OfficeUtil::parseNumberText('1e400'), '超出双精度范围的数值保持字符串');
        Assert::same(0.3, OfficeUtil::parseNumberText('0.30000000000000004', true, true), '按需归一化浮点尾差');

        Assert::same('0x1A', OfficeUtil::parseNumberText('0x1A'), '十六进制保持文本');
        Assert::same('1,000', OfficeUtil::parseNumberText('1,000'), '千分位保持文本');
        Assert::same('12.3kg', OfficeUtil::parseNumberText('12.3kg'), '带单位文本保持文本');
        Assert::same('中文数字', OfficeUtil::parseNumberText('中文数字'), '非数值文本保持文本');
    }

    /**
     * 公式浮点尾差与展示文本格式化
     */
    public function testNormalizeFloatAndDisplay(): void
    {
        Assert::same(0.3, OfficeUtil::normalizeFloat(0.1 + 0.2), '0.1+0.2 消除尾差');
        Assert::same(792.5, OfficeUtil::normalizeFloat(792.5000000000002), '减法尾差消除');
        Assert::same(8505.2, OfficeUtil::normalizeFloat(8505.199999999999), '累加尾差消除');
        Assert::same(0.0, OfficeUtil::normalizeFloat(0.0), '零保持不变');
        Assert::true(is_nan(OfficeUtil::normalizeFloat(NAN)), 'NAN 原样返回');
        Assert::true(is_infinite(OfficeUtil::normalizeFloat(INF)), 'INF 原样返回');

        Assert::same('', OfficeUtil::formatDisplayNumber(null), '空值展示为空串');
        Assert::same('0.3', OfficeUtil::formatDisplayNumber(0.1 + 0.2), '浮点展示消除尾差');
        Assert::same('62220212345678901234', OfficeUtil::formatDisplayNumber('62220212345678901234'), '超长数字字符串展示保真');
    }

    /**
     * Excel 导出 → 导入往返：特殊数值与空数据全量保真
     */
    public function testExcelRoundTripSpecialValues(): void
    {
        $path = $this->tmpDir.'/numbers.xlsx';
        $rows = [
            ['编号', '浮点', '高精度小数', '超长整数', '超长数字字符串', '空值', '科学计数法'],
            ['9007199254740993', 0.1 + 0.2, '0.12345678901234567890123456789',
                '62220212345678901234', '0013800123456789', null, '1e400'],
            [null, 792.5000000000002, 0.12345678901234566,
                9007199254740993, '123456789012345678901234567890', '', 1.0E+20],
        ];
        Export::make()->addSheet('特殊值', $rows)->save($path);

        $data = Excel::read($path);
        $sheet = $data['特殊值'];
        Assert::same('9007199254740993', $sheet['rows'][1][0], '字符串形式大整数导出后按文本精确保留');
        Assert::same(0.1 + 0.2, $sheet['rows'][1][1], '浮点默认无损往返');
        Assert::same('0.12345678901234567890123456789', $sheet['rows'][1][2], '超精度小数精确保留');
        Assert::same('62220212345678901234', $sheet['rows'][1][3], '20 位银行卡号精确保留');
        Assert::same('0013800123456789', $sheet['rows'][1][4], '前导零编号精确保留');
        Assert::null($sheet['rows'][1][5], 'null 空值保持 null');
        Assert::same('1e400', $sheet['rows'][1][6], '越界科学计数法保持文本');
        Assert::null($sheet['rows'][2][0], '第二行空值保持 null');
        Assert::same(792.5000000000002, $sheet['rows'][2][1], '浮点默认无损往返');
        Assert::same(0.12345678901234566, $sheet['rows'][2][2], '17 位有效数字浮点保真');
        Assert::same(9007199254740993, $sheet['rows'][2][3], 'int 大整数精确保留');
        Assert::same('123456789012345678901234567890', $sheet['rows'][2][4], '30 位超长数字精确保留');
        Assert::null($sheet['rows'][2][5], '空字符串单元格保持 null');
        Assert::same(1.0E+20, $sheet['rows'][2][6], '科学计数法浮点保真');

        // 开启 normalize_float 后按 Excel 15 位有效数字消除尾差
        $normalized = Excel::read($path, ['normalize_float' => true]);
        Assert::same(0.3, $normalized['特殊值']['rows'][1][1], '开启归一化后浮点尾差消除');
        Assert::same(792.5, $normalized['特殊值']['rows'][2][1], '开启归一化后减法尾差消除');
        Assert::same('62220212345678901234', $normalized['特殊值']['rows'][1][3], '归一化不影响超长数字字符串');
    }

    /**
     * 结构化解析与自定义列名在特殊数值与空数据下的表现
     */
    public function testStructuredWithSpecialValuesAndEmptyData(): void
    {
        $path = $this->tmpDir.'/structured.xlsx';
        Export::make()->addSheet('数据', [
            ['编号', '金额', '备注'],
            ['62220212345678901234', 0.1 + 0.2, null],
            [null, 792.5000000000002, '空编号'],
        ])->save($path);

        $structured = Structured::fromFile($path, [
            'columns' => [[1 => 'card_no', 2 => 'amount', 3 => 'note']],
            'normalize_float' => true,
        ]);
        $row1 = $structured['sheet1']['rows']['row_2'];
        Assert::same('62220212345678901234', $row1['card_no'], '自定义列名下超长数字字符串不丢精度');
        Assert::same(0.3, $row1['amount'], '自定义列名下浮点尾差消除');
        Assert::false(array_key_exists('note', $row1), '默认跳过 null 单元格');
        $row2 = $structured['sheet1']['rows']['row_3'];
        Assert::false(array_key_exists('card_no', $row2), '空编号单元格被跳过');
        Assert::same(792.5, $row2['amount'], '浮点金额还原');

        // 空工作簿不产生异常
        $emptyPath = $this->tmpDir.'/empty.xlsx';
        Export::make()->addSheet('空表', [])->save($emptyPath);
        Assert::same(['sheet1' => ['title' => '空表', 'rows' => ['row_1' => []]]], Structured::fromFile($emptyPath), '空工作簿返回空行结构');
        Assert::same(['sheet1' => ['title' => '空表', 'rows' => []]], Structured::fromFile($emptyPath, ['skip_empty_rows' => true]), '跳过空行后返回空 rows');
    }

    /**
     * CSV 公式求值与空值场景不破坏超长数字字符串
     */
    public function testCsvNumericStringsAndEmptyCells(): void
    {
        $path = $this->tmpDir.'/numbers.csv';
        $rows = [
            ['编号', '数值', '公式', '空值'],
            ['62220212345678901234', '0.30000000000000004', '=0.1+0.2', null],
            [null, '9007199254740993', '=B2+0.7', ''],
        ];
        Csv::write($path, $rows, ['escape_formula' => false]);
        $parsed = Csv::read($path, ['evaluate_text_formulas' => true]);
        Assert::same('62220212345678901234', $parsed['rows'][1][0], 'CSV 超长数字字符串精确保留');
        Assert::same('0.30000000000000004', $parsed['rows'][1][1], 'CSV 原始文本列保真');
        Assert::same(0.3, $parsed['rows'][1][2], 'CSV 公式 0.1+0.2 结果为 0.3');
        Assert::same('', $parsed['rows'][1][3], 'CSV 空字段保持空字符串');
        Assert::same('9007199254740993', $parsed['rows'][2][1], 'CSV 2^53+1 整数文本精确保留');
        Assert::same(1.0, $parsed['rows'][2][2], 'CSV 浮点公式结果无尾差');
    }

    /**
     * 公式引擎对空单元格与大数的处理
     */
    public function testFormulaEmptyAndFloatPrecision(): void
    {
        $engine = new Formula(
            ['T' => [[null, 0.1, 0.2, '62220212345678901234']]],
            ['T' => ['A1' => 'B1+C1', 'A2' => 'IF(E1="","空",E1)', 'A3' => 'SUM(B1:C1)']]
        );
        $engine->evaluateAll();
        Assert::same(0.3, $engine->value('T', 'A1'), '浮点加法按 15 位有效数字归一化');
        Assert::same('空', $engine->value('T', 'A2'), '空单元格判空正确');
        Assert::same(0.3, $engine->value('T', 'A3'), 'SUM 结果无尾差');
    }
}
