<?php

/**
 * Excel 公式求值、缓存值生成与样式往返回归测试。
 *
 * 覆盖用户反馈的核心缺陷：
 *  - 导出公式单元格必须写入真实计算缓存值，而非 <v></v> 或公式表达式字符串
 *  - 导入缺少缓存值 / 缓存值泄漏为公式表达式的文件时，应自动求值展示「和值」
 *  - 各类常用函数、跨工作表引用、共享公式、错误值与循环引用均需正确处理
 *  - CSV 公式求值与注入防护并存
 *  - 单元格样式（字体、字号、下划线、删除线、四边边框、缩进、旋转）导出/导入不丢失
 */

declare(strict_types=1);

namespace zxf\Utils\Tests\Unit;

use ZipArchive;
use zxf\Utils\Files\File;
use zxf\Utils\Office\Excel\Csv;
use zxf\Utils\Office\Excel\Export;
use zxf\Utils\Office\Excel\Formula;
use zxf\Utils\Office\Excel\Import;
use zxf\Utils\Office\Excel\Style;
use zxf\Utils\Office\Word\Import as WordImport;
use zxf\Utils\Office\Word\Word;
use zxf\Utils\Tests\Assert;
use zxf\Utils\Tests\TestCase;

final class ExcelFormulaEngineTest extends TestCase
{
    /** @var string 测试临时目录 */
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir().'/zxf_formula_test_'.bin2hex(random_bytes(4));
        mkdir($this->tmpDir, 0755, true);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tmpDir)) {
            File::safeDeleteDirectory($this->tmpDir);
        }
    }

    /**
     * 公式引擎：聚合、条件、查找、文本与跨表函数。
     */
    public function testFormulaEvaluatorFunctions(): void
    {
        $engine = new Formula(
            [
                '明细' => [
                    ['区域', '产品', '数量', '单价', '销售额'],
                    ['华东', '云服务', 12, 500, null],
                    ['华南', '企业软件', 8, 1200, null],
                    ['华东', '智能硬件', 20, 180, null],
                ],
                '参数' => [['产品', '返点'], ['云服务', 0.08], ['企业软件', 0.10], ['智能硬件', 0.05]],
            ],
            [
                '明细' => [
                    'E2' => 'C2*D2', 'E3' => 'C3*D3', 'E4' => 'C4*D4',
                    'E5' => 'SUM(E2:E4)', 'C5' => 'SUM(C2:C4)', 'D5' => 'AVERAGE(D2:D4)',
                    'F5' => 'SUMIF(A2:A4,"华东",E2:E4)', 'G5' => 'COUNTIF(A2:A4,"华东")',
                    'H5' => 'IF(E5>10000,"达标","未达标")',
                    'I5' => 'ROUND(E5/C5,2)',
                    'J5' => 'VLOOKUP("企业软件",\'参数\'!A2:B4,2,FALSE)',
                    'K5' => 'CONCAT("总额=",TEXT(E5,"#,##0"))',
                    'L5' => 'INDEX(C2:C4,MATCH("智能硬件",B2:B4,0))',
                    'M5' => 'SUMIFS(E2:E4,A2:A4,"华东",C2:C4,">10")',
                ],
            ]
        );
        $result = $engine->evaluateAll()['明细'];
        Assert::equals(19200.0, (float) $result['E5'], 0.0001, 'SUM(E2:E4) 求正确和值 19200');
        Assert::equals(40.0, (float) $result['C5'], 0.0001, 'SUM(C2:C4)=40');
        Assert::equals(626.6667, (float) $result['D5'], 0.0001, 'AVERAGE(D2:D4)');
        Assert::equals(9600.0, (float) $result['F5'], 0.0001, 'SUMIF 华东小计=9600');
        Assert::same(2, $result['G5'], 'COUNTIF 华东 2 条');
        Assert::same('达标', $result['H5'], 'IF 条件分支');
        Assert::equals(480.0, (float) $result['I5'], 0.0001, 'ROUND 两位小数');
        Assert::equals(0.10, (float) $result['J5'], 0.0001, '跨表 VLOOKUP');
        Assert::same('总额=19,200', $result['K5'], 'CONCAT + TEXT');
        Assert::equals(20.0, (float) $result['L5'], 0.0001, 'INDEX + MATCH');
        Assert::equals(9600.0, (float) $result['M5'], 0.0001, 'SUMIFS 多条件求和');
    }

    /**
     * 公式引擎：运算符、错误值、循环引用与危险函数防护。
     */
    public function testFormulaSafetyAndErrors(): void
    {
        $engine = new Formula(['S' => [[1, 2, 3]]], ['S' => ['A1' => 'B1+1', 'B1' => 'A1+1']]);
        Assert::equals(3.0, (float) $engine->evaluate('1+2*3/3', 'S'), 0.0001, '运算符优先级');
        Assert::equals(5.0, (float) $engine->evaluate('10%*50', 'S'), 0.0001, '百分号');
        Assert::same('OK', $engine->evaluate('IFERROR(1/0,"OK")', 'S'), 'IFERROR 捕获除零');
        Assert::same('#DIV/0!', $engine->evaluate('1/0', 'S'), '除零错误码');
        Assert::same('#VALUE!', $engine->evaluate('"abc"+1', 'S'), '非法算术错误码');
        Assert::same('#NAME?', $engine->evaluate('UNKNOWN_FUNC(1)', 'S'), '未知函数返回 #NAME?');
        Assert::null($engine->evaluate('DDEAUTO("cmd","/c calc")', 'S'), '危险函数不参与求值');
        Assert::same('high', \zxf\Utils\Office\Excel\Security::formulaRisk('DDEAUTO("cmd","/c calc")')['level'] ?? '', 'DDE 危险公式仍被安全闸识别');
        Assert::same('#REF!', $engine->evaluate('B1+1', 'S'), '循环引用被拦截');
        Assert::same('#REF!', $engine->evaluate('SUM('.$this->hugeRange().')', 'S'), '超大区域展开被拦截');
        Assert::null($engine->evaluate('_xlfn.DISPIMG("ID",1)', 'S'), '图片特殊公式不参与求值');
    }

    /**
     * 导出：三条公式入口均写入正确缓存值，且依赖链可跨单元格/跨工作表求值。
     */
    public function testExportWritesComputedCachedValues(): void
    {
        $binary = Export::binary([
            '明细' => [
                'rows' => [
                    ['项目', '数量', '单价', '金额', '评级'],
                    ['A', 2, 30, '=B2*C2', null],
                    ['B', 3, 40, '=B3*C3', null],
                    ['合计', '=SUM(B2:B3)', '', '=SUM(D2:D3)', '=IF(D4>100,"高","低")'],
                ],
                'formulas' => true,
            ],
            '汇总' => [
                'rows' => [['总额', '说明'], ['=SUM(\'明细\'!D2:D3)', '=SUM(\'明细\'!D2:D3)*2']],
                'formulas' => ['B2' => ['formula' => 'SUM(\'明细\'!D2:D3)*2']],
                'cellTypes' => ['A2' => 'formula'],
            ],
        ]);
        $zip = new \ZipArchive;
        $tmp = $this->tmpDir.'/formula_cached.xlsx';
        file_put_contents($tmp, $binary);
        Assert::true($zip->open($tmp) === true, '导出 ZIP 可打开');
        $sheetXml = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        Assert::stringContains('<f>SUM(D2:D3)</f><v>180</v>', $sheetXml, 'SUM 公式写入真实缓存值 180');
        Assert::stringContains('<c r="E4" t="str"><f>IF(D4&gt;100,&quot;高&quot;,&quot;低&quot;)</f><v>高</v>', $sheetXml, '字符串结果使用 t="str"');

        $data = Import::read($tmp, ['include_formulas' => true]);
        Assert::equals(180.0, (float) $data['明细']['rows'][3][3], 0.0001, '导入回读合计 180');
        Assert::same('高', $data['明细']['rows'][3][4], '导入回读 IF 计算结果');
        Assert::equals(360.0, (float) $data['汇总']['rows'][1][1], 0.0001, '跨表公式缓存值 360');
    }

    /**
     * 导入：模拟缺失 <v> / 缓存值泄漏为公式表达式，验证自动求值补全。
     */
    public function testImportFallbackEvaluatesMissingOrLeakedCache(): void
    {
        $source = Export::binary([
            'S' => [
                'rows' => [
                    ['项目', '金额'], ['A', 10], ['B', 20], ['C', 30],
                    ['合计', '=SUM(B2:B4)'], ['平均', '=AVERAGE(B2:B4)'],
                ],
                'formulas' => true,
            ],
        ]);
        $tmp = $this->tmpDir.'/formula_empty_cache.xlsx';
        $zip = new \ZipArchive;
        $in = $this->tmpDir.'/formula_base.xlsx';
        file_put_contents($in, $source);
        Assert::true($zip->open($in) === true);
        $xml = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        // 仅移除公式单元格的 <v>...</v> 缓存，保留普通数据单元格，模拟 WPS/程序生成文件缺失缓存值
        $emptyCacheXml = preg_replace('#(<f>[^<]*</f>)<v>[^<]*</v>#', '$1<v></v>', $xml) ?? $xml;

        $writer = new ZipArchive;
        Assert::true($writer->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true);
        $readZip = new ZipArchive;
        Assert::true($readZip->open($in) === true);
        for ($i = 0; $i < $readZip->numFiles; $i++) {
            $name = (string) $readZip->getNameIndex($i);
            $writer->addFromString($name, $name === 'xl/worksheets/sheet1.xml' ? $emptyCacheXml : (string) $readZip->getFromIndex($i));
        }
        $readZip->close();
        $writer->close();

        $data = Import::read($tmp, ['include_formulas' => true]);
        Assert::equals(60.0, (float) $data['S']['rows'][4][1], 0.0001, '缺失缓存值导入时自动求值 SUM=60');
        Assert::equals(20.0, (float) $data['S']['rows'][5][1], 0.0001, '缺失缓存值导入时自动求值 AVERAGE=20');
        Assert::same('SUM(B2:B4)', $data['S']['formula_cells']['B5']['formula'] ?? '', '公式原文仍保留在元数据');
        Assert::equals(60.0, (float) ($data['S']['formula_cells']['B5']['value'] ?? 0), 0.0001, '公式详情携带计算值');

        $raw = Import::read($tmp, ['evaluate_formulas' => false]);
        Assert::null($raw['S']['rows'][4][1], '显式关闭求值时保留空缓存行为');
    }

    /**
     * 导入：缓存值泄漏为 "=SUM(...)" 表达式时仍应计算为和值。
     */
    public function testImportLeakedExpressionCache(): void
    {
        $base = Export::binary([
            'S' => [
                'rows' => [['金额'], [10], [20], ['=SUM(A2:A3)']],
                'formulas' => true,
            ],
        ]);
        $in = $this->tmpDir.'/leak_in.xlsx';
        $tmp = $this->tmpDir.'/leak_expr.xlsx';
        file_put_contents($in, $base);
        $zip = new \ZipArchive;
        Assert::true($zip->open($in) === true);
        $xml = str_replace('<f>SUM(A2:A3)</f><v>30</v>', '<f>SUM(A2:A3)</f><v t="str">=SUM(A2:A3)</v>', (string) $zip->getFromName('xl/worksheets/sheet1.xml'));
        $zip->close();
        $writer = new \ZipArchive;
        $reader = new \ZipArchive;
        Assert::true($reader->open($in) === true);
        Assert::true($writer->open($tmp, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) === true);
        for ($i = 0; $i < $reader->numFiles; $i++) {
            $name = (string) $reader->getNameIndex($i);
            $writer->addFromString($name, $name === 'xl/worksheets/sheet1.xml' ? (string) $xml : (string) $reader->getFromIndex($i));
        }
        $reader->close();
        $writer->close();
        $data = Import::read($tmp);
        Assert::equals(30.0, (float) $data['S']['rows'][3][0], 0.0001, '泄漏的表达式缓存被修复为和值 30');
    }

    /**
     * CSV：显式开启公式求值时写出计算结果，危险公式仍受注入防护。
     */
    public function testCsvFormulaEvaluationAndInjectionGuard(): void
    {
        $rows = [['项目', '金额'], ['A', 10], ['B', 20], ['合计', '=SUM(B2:B3)'], ['危险', '=HYPERLINK("http://evil.test","点")']];
        $evaluated = Csv::binary($rows, ['evaluate_formulas' => true]);
        Assert::stringContains('合计,30', $evaluated, 'CSV 公式被替换为和值 30');
        Assert::stringNotContains('=SUM(B2:B3)', $evaluated, 'CSV 不泄漏公式表达式');
        Assert::stringContains("'=HYPERLINK", $evaluated, '危险公式仍被前导单引号转义');

        $tmp = $this->tmpDir.'/formula.csv';
        file_put_contents($tmp, $evaluated);
        $data = Csv::read($tmp);
        Assert::same('30', $data['rows'][3][1], 'CSV 回读得到和值字符串');
        Assert::same('\'=HYPERLINK("http://evil.test","点")', $data['rows'][4][1], '危险公式原文保留为文本');

        $textFormula = Csv::binary($rows, ['escape_formula' => false]);
        file_put_contents($tmp, $textFormula);
        $computed = Csv::read($tmp, ['evaluate_text_formulas' => true]);
        Assert::equals(30.0, (float) $computed['rows'][3][1], 0.0001, 'CSV 导入可选求值 = 开头文本公式');
        Assert::same('SUM(B2:B3)', $computed['formulas']['B4'] ?? '', '记录已求值的公式原文');
    }

    /**
     * 样式往返：单元格样式完整保留，且 Word 解析文本不混入行号/样式标签。
     */
    public function testStyleRoundTripAndWordContentPurity(): void
    {
        $binary = Export::binary([
            '样式' => [
                'rows' => [['示例', 1234.5]],
                'styles' => [
                    'A1' => [
                        'bold' => true, 'italic' => true, 'strike' => true,
                        'underline' => 'double', 'font' => 'Arial', 'font_size' => 14,
                        'color' => 'C00000', 'fill' => 'D9E2F3', 'align' => 'center',
                        'valign' => 'center', 'wrap' => true, 'indent' => 2, 'rotation' => 45,
                        'border' => true, 'border_style' => 'medium', 'border_color' => 'FF0000',
                        'format' => Style::FORMAT_CURRENCY,
                    ],
                ],
            ],
        ]);
        $tmp = $this->tmpDir.'/style_full.xlsx';
        file_put_contents($tmp, $binary);
        $sheet = Import::read($tmp, ['include_styles' => true])['样式'];
        $style = $sheet['cell_styles']['A1'] ?? [];
        Assert::true($style['bold'], '加粗保留');
        Assert::true($style['italic'], '斜体保留');
        Assert::true($style['strike'], '删除线保留');
        Assert::same('double', $style['underline'] ?? '', '双下划线保留');
        Assert::same('Arial', $style['font'] ?? '', '字体名保留');
        Assert::equals(14.0, (float) ($style['font_size'] ?? 0), 0.0001, '字号保留');
        Assert::same('FFC00000', $style['color'] ?? '', '字体颜色保留');
        Assert::same(2, $style['indent'] ?? 0, '缩进保留');
        Assert::same(45, $style['rotation'] ?? 0, '旋转角度保留');
        Assert::same('medium', $style['border_sides']['left']['style'] ?? '', '四边边框样式保留');
        Assert::same('FFFF0000', $style['border_sides']['left']['color'] ?? '', '边框颜色保留');
        Assert::same('"¥"#,##0.00', $style['format'] ?? '', '数字格式保留');

        $word = Word::binary([
            ['type' => 'paragraph', 'text' => '这是真实正文内容', 'align' => 'center', 'bold' => true],
        ]);
        $wordTmp = $this->tmpDir.'/word_purity.docx';
        file_put_contents($wordTmp, $word);
        $paragraphs = WordImport::read($wordTmp)['paragraphs'];
        Assert::same('这是真实正文内容', $paragraphs[0]['text'], 'Word 解析正文纯净无 P001 / [对齐=center]');
        Assert::same('center', $paragraphs[0]['style']['align'] ?? '', '对齐信息独立保存在 style 字段');
        Assert::true($paragraphs[0]['runs'][0]['bold'], '加粗信息独立保存在 runs 字段');
    }

    /**
     * 构造超出区域上限的引用表达式。
     */
    private function hugeRange(): string
    {
        return 'A1:A'.(Formula::MAX_RANGE_CELLS + 2);
    }
}
