<?php

declare(strict_types=1);

namespace zxf\Utils\Tests\Unit;

use DateTimeImmutable;
use ZipArchive;
use zxf\Utils\Office\Excel\Cell;
use zxf\Utils\Office\Excel\Csv;
use zxf\Utils\Office\Excel\Excel;
use zxf\Utils\Office\Excel\Exception\ExcelException;
use zxf\Utils\Office\Excel\Exception\LimitExceededException;
use zxf\Utils\Office\Excel\Exception\SecurityViolationException;
use zxf\Utils\Office\Excel\Export;
use zxf\Utils\Office\Excel\Import;
use zxf\Utils\Office\Excel\Response;
use zxf\Utils\Office\Excel\Style;
use zxf\Utils\Files\File;
use zxf\Utils\Tests\Assert;
use zxf\Utils\Tests\TestCase;

/**
 * Excel / WPS 高级能力与通用性回归测试
 *
 * 覆盖：统一门面、坐标工具、流式迭代、筛选、公式与共享公式、
 * 表格对象、高级元数据、CSV、响应适配、语义异常与资源上限。
 */
class ExcelAdvancedTest extends TestCase
{
    /** @var string 临时目录 */
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir().'/zxf_excel_advanced_'.bin2hex(random_bytes(4));
        mkdir($this->tmpDir, 0755, true);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tmpDir)) {
            File::safeDeleteDirectory($this->tmpDir);
        }
    }

    /**
     * 生成一个包含多表、公式、表格对象与高级设置的工作簿
     */
    private function makeWorkbook(): string
    {
        $path = $this->tmpDir.'/advanced.xlsx';
        Excel::write($path, [
            '销售' => [
                'rows' => [
                    ['订单', '数量', '金额', '日期'],
                    ['SO-1', 2, 20.0, new DateTimeImmutable('2026-01-02 10:30:00')],
                    ['SO-2', 3, 30.0, new DateTimeImmutable('2026-01-03')],
                ],
                'formulas' => ['D2' => 'B2*10'],
                'merge' => ['A6:D6'],
                'freeze' => 'A2',
                'autofilter' => 'A1:D3',
                'headerFooter' => ['oddHeader' => '&C销售报表', 'oddFooter' => '&R第 &P 页'],
                'printOptions' => ['horizontalCentered' => true],
                'pageMargins' => ['left' => 0.5],
                'paperSize' => 9,
                'breakRows' => [2],
                'outline' => ['rows' => [['range' => '2:3', 'level' => 1]]],
                'tables' => [['name' => 'SalesTable', 'ref' => 'A1:D3', 'style' => 'TableStyleMedium2']],
                'conditionalFormats' => [
                    ['range' => 'C2:C3', 'type' => 'dataBar', 'color' => '638EC6'],
                    ['range' => 'A2:A3', 'type' => 'colorScale'],
                ],
                'dataValidations' => [[
                    'range' => 'B2:B10', 'type' => 'whole', 'operator' => 'between',
                    'formula1' => '1', 'formula2' => '100', 'errorTitle' => '无效', 'error' => '请输入 1-100',
                ]],
            ],
            '汇总' => [['项目', '值'], ['总数', 2]],
        ], [
            'properties' => ['title' => '高级测试', 'company' => '测试公司'],
            'defined_names' => ['金额列' => '销售!$C$2:$C$3'],
        ]);

        return $path;
    }

    /**
     * 坐标与区域工具：列号互转、区域规范化、越界拒绝与 XML 转义
     */
    public function testCellUtility(): void
    {
        Assert::same(0, Cell::columnToIndex('A'));
        Assert::same(25, Cell::columnToIndex('Z'));
        Assert::same(26, Cell::columnToIndex('AA'));
        Assert::same(16383, Cell::columnToIndex('XFD'));
        Assert::same(-1, Cell::columnToIndex('XFE'));
        Assert::same('A', Cell::indexToColumn(0));
        Assert::same('AB', Cell::indexToColumn(27));
        Assert::same('XFD', Cell::indexToColumn(16383));
        Assert::same('', Cell::indexToColumn(-1));
        Assert::true(Cell::isValidRef('B7'));
        Assert::false(Cell::isValidRef('A0'));
        Assert::false(Cell::isValidRef('XFE1'));
        Assert::same('A1:C3', Cell::normalizeRange('C3:A1'));
        Assert::same('A:B', Cell::parseColumnRange('A:B') === [0, 1] ? 'A:B' : '错误');
        Assert::same('&lt;a&gt;&amp;', Cell::escapeXml('<a>&'));
        Assert::same('0.12345678901234566', Cell::formatNumber(0.12345678901234566));
        Assert::same(3, iterator_count(Cell::rangeCells('A1:C1')));
    }

    /**
     * 统一门面：read / rows / sheetNames / meta 均返回真实数据
     */
    public function testFacadeReadRowsAndMeta(): void
    {
        $path = $this->makeWorkbook();
        $data = Excel::read($path);
        Assert::count(2, $data);
        Assert::same(3, count($data['销售']['rows']));
        Assert::same('SO-1', Excel::rows($path)[1][0]);
        Assert::same('总数', Excel::rows($path, 1)[1][0]);
        Assert::same('总数', Excel::rows($path, '汇总')[1][0]);
        Assert::same(['销售', '汇总'], Excel::sheetNames($path));

        $meta = Excel::meta($path);
        Assert::same(2, $meta['sheet_count']);
        Assert::same('销售', $meta['sheets'][0]['name']);
        Assert::stringContains('A1:D3', $meta['sheets'][0]['autofilter'] ?? '');
        Assert::stringContains('A2', $meta['sheets'][0]['freeze_panes'] ?? '');
        Assert::contains('A6:D6', $meta['sheets'][0]['merges']);
        Assert::stringContains('&C销售报表', $meta['sheets'][0]['header_footer']['oddHeader'] ?? '');
        Assert::same(9, $meta['sheets'][0]['paper_size']);
        Assert::count(1, $meta['sheets'][0]['tables']);
        Assert::same('高级测试', $meta['properties']['title']);
        Assert::count(1, $meta['defined_names']);
    }

    /**
     * 流式迭代、行列范围筛选与最大行数限制
     */
    public function testStreamingIterationAndFilters(): void
    {
        $path = $this->makeWorkbook();

        $rows = iterator_to_array(Excel::iterate($path, [
            'row_range' => '1:2',
            'column_range' => 'A:C',
        ]), false);
        Assert::count(2, $rows);
        Assert::same(['订单', '数量', '金额'], $rows[0]);
        Assert::same(['SO-1', 2, 20], $rows[1]);

        $withMeta = iterator_to_array(Excel::iterate($path, [
            'row_range' => '2:3',
            'with_meta' => true,
            'formulas' => true,
        ]), false);
        Assert::count(2, $withMeta);
        Assert::same(1, $withMeta[0]['row']);
        Assert::stringContains('B2*10', $withMeta[0]['formulas']['D2'] ?? '');

        $limited = iterator_to_array(Excel::iterate($path, ['max_read_rows' => 1]), false);
        Assert::count(1, $limited);

        $filtered = Excel::read($path, ['sheets' => ['汇总'], 'row_range' => '1:2']);
        Assert::count(1, $filtered);
        Assert::same('总数', $filtered['汇总']['rows'][1][0]);
    }

    /**
     * 公式映射、单元格类型与公式注入防护
     */
    public function testFormulasAndCellTypes(): void
    {
        $path = $this->tmpDir.'/typed.xlsx';
        Excel::write($path, [
            '类型' => [
                'rows' => [
                    ['用户输入', '显式公式', '文本', '布尔', '日期'],
                    ['=1+1', null, '+86-13800000000', 'true', '2026-01-02 10:30:00'],
                ],
                'formulas' => ['B2' => ['formula' => 'SUM(1,2)', 'value' => 3]],
                'cellTypes' => ['C2' => 'text', 'D2' => 'boolean', 'E2' => 'date'],
            ],
        ]);

        $sheet = Excel::read($path, ['include_formulas' => true])['类型'];
        Assert::same('=1+1', $sheet['rows'][1][0]);
        Assert::same('SUM(1,2)', $sheet['formula_cells']['B2']['formula'] ?? '');
        Assert::same(3, $sheet['formula_cells']['B2']['value'] ?? null);
        Assert::same('+86-13800000000', $sheet['rows'][1][2]);
        Assert::same(true, $sheet['rows'][1][3]);
        Assert::same('2026-01-02 10:30:00', $sheet['rows'][1][4]);
    }

    /**
     * 共享公式按行列偏移展开（构造真实 OOXML t="shared" + si 结构）
     */
    public function testSharedFormulaExpansion(): void
    {
        $path = $this->createMinimalXlsx('shared.xlsx', [
            'xl/worksheets/sheet1.xml' => '<?xml version="1.0"?>'
                .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'
                .'<row r="1"><c r="A1"><v>1</v></c><c r="B1"><f t="shared" ref="B1:B3" si="0">A1+$C$1</f><v>2</v></c></row>'
                .'<row r="2"><c r="A2"><v>2</v></c><c r="B2"><f t="shared" si="0"/><v>3</v></c></row>'
                .'<row r="3"><c r="A3"><v>3</v></c><c r="B3"><f t="shared" si="0"/></c></row>'
                .'</sheetData></worksheet>',
        ]);

        $data = Excel::read($path, ['include_formulas' => true]);
        Assert::same('A1+$C$1', $data['Sheet1']['formulas']['B1'] ?? '');
        Assert::same('A2+$C$1', $data['Sheet1']['formulas']['B2'] ?? '');
        Assert::same('A3+$C$1', $data['Sheet1']['formulas']['B3'] ?? '');

        $streamed = iterator_to_array(Excel::iterate($path, [
            'with_meta' => true, 'formulas' => true,
        ]), false);
        Assert::same('A2+$C$1', $streamed[1]['formulas']['B2'] ?? '');
    }

    /**
     * 表格对象、条件格式、数据验证与样式的 XML 结构真实写入
     */
    public function testAdvancedXmlParts(): void
    {
        $path = $this->makeWorkbook();
        $zip = new ZipArchive;
        Assert::true($zip->open($path) === true);
        $tableXml = $zip->getFromName('xl/tables/table1.xml');
        $sheetXml = $zip->getFromName('xl/worksheets/sheet1.xml');
        $stylesXml = $zip->getFromName('xl/styles.xml');
        Assert::true(is_string($tableXml));
        Assert::stringContains('name="SalesTable"', $tableXml);
        Assert::stringContains('showRowStripes="1"', $tableXml);
        Assert::stringContains('<tableParts count="1">', $sheetXml);
        Assert::stringContains('<dataBar', $sheetXml);
        Assert::stringContains('<colorScale>', $sheetXml);
        Assert::stringContains('errorTitle="无效"', $sheetXml);
        Assert::stringContains('<rowBreaks', $sheetXml);
        Assert::stringContains('<headerFooter', $sheetXml);
        $zip->close();

        $styledPath = $this->tmpDir.'/styles.xlsx';
        Export::saveAs($styledPath, ['样式' => [
            'rows' => [['A', 'B'], [1, 2]],
            'styles' => [
                'A1' => ['underline' => 'double', 'strike' => true, 'indent' => 1, 'rotation' => 45],
                'B1' => ['border_sides' => ['top' => ['style' => 'thick', 'color' => 'FF0000'], 'bottom' => false]],
            ],
        ]]);
        $zip = new ZipArchive;
        $zip->open($styledPath);
        $styledXml = $zip->getFromName('xl/styles.xml');
        Assert::stringContains('<u val="double"/>', $styledXml);
        Assert::stringContains('<strike/>', $styledXml);
        Assert::stringContains('textRotation="45"', $styledXml);
        Assert::stringContains('style="thick"', $styledXml);
        $zip->close();
        Assert::true(Style::header()['bold']);
    }

    /**
     * CSV 读写、编码探测、公式注入防护与格式互转
     */
    public function testCsvAndConversion(): void
    {
        $path = $this->makeWorkbook();
        $csvPath = $this->tmpDir.'/out.csv';
        Excel::toCsv($path, $csvPath, '销售');
        $rows = Csv::rows($csvPath);
        Assert::count(3, $rows);
        Assert::same('订单', $rows[0][0]);

        $xlsxPath = $this->tmpDir.'/back.xlsx';
        Excel::fromCsv($csvPath, $xlsxPath);
        Assert::count(3, Excel::rows($xlsxPath));
        Assert::same('SO-1', Excel::rows($xlsxPath)[1][0]);

        $gbkPath = $this->tmpDir.'/gbk.csv';
        file_put_contents($gbkPath, mb_convert_encoding("姓名,城市\n张三,北京\n", 'GB18030', 'UTF-8'));
        $gbkRows = Csv::rows($gbkPath);
        Assert::same('姓名', $gbkRows[0][0]);
        Assert::same('张三', $gbkRows[1][0]);

        $csvBinary = Csv::binary([['公式', '=1+1'], ['带引号', "a,b\"c"]], ['escape_formula' => true]);
        Assert::stringContains("'=1+1", $csvBinary);
        Assert::stringContains('"a,b""c"', $csvBinary);

        $download = Excel::download('中文报表.csv', ['Sheet1' => [['列', '=1+1']]]);
        Assert::true($download instanceof Response);
        Assert::stringContains('filename*=UTF-8', $download->headers()['Content-Disposition']);
    }

    /**
     * 语义异常体系与资源上限
     */
    public function testExceptionsAndResourceLimits(): void
    {
        $path = $this->tmpDir.'/limit.xlsx';
        Assert::throws(LimitExceededException::class, static function () use ($path): void {
            Export::make()->setLimits(2)
                ->addSheet('超限', [['A', 'B', 'C']])
                ->save($path);
        });

        Assert::throws(LimitExceededException::class, static function () use ($path): void {
            Export::make()->setLimits(0, 100)
                ->addSheet('超限', [['A', 'B', 'C']])
                ->save($path);
        });

        Assert::throws(\InvalidArgumentException::class, static function (): void {
            Import::make('/不存在的目录/不存在的文件.xlsx');
        });

        Assert::true(is_subclass_of(SecurityViolationException::class, ExcelException::class));
    }

    /**
     * 安全：重复 ZIP 条目与 DOCTYPE 均被拒绝
     */
    public function testSecurityHardening(): void
    {
        $duplicatePath = $this->tmpDir.'/duplicate.xlsx';
        $zip = new ZipArchive;
        Assert::true($zip->open($duplicatePath, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true);
        $zip->addFromString('dummy.txt', 'first');
        $zip->addFromString('DUMMY.TXT', 'second');
        $zip->close();
        Assert::throws(SecurityViolationException::class, static function () use ($duplicatePath): void {
            Import::read($duplicatePath);
        });

        $dtdPath = $this->createMinimalXlsx('dtd.xlsx', [
            'xl/worksheets/sheet1.xml' => '<?xml version="1.0"?>'
                .'<!DOCTYPE worksheet [<!ENTITY xxe SYSTEM "file:///etc/passwd">]>'
                .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData/></worksheet>',
        ]);
        Assert::throws(SecurityViolationException::class, static function () use ($dtdPath): void {
            iterator_to_array(Excel::iterate($dtdPath), false);
        });
    }

    /**
     * 构造最小可解析 xlsx（仅覆盖安全/公式测试所需部件）
     *
     * @param  array<string,string>  $extraEntries
     */
    private function createMinimalXlsx(string $fileName, array $extraEntries): string
    {
        $path = $this->tmpDir.'/'.$fileName;
        $zip = new ZipArchive;
        Assert::true($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true);
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/></Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            .'</Relationships>');
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0"?>'
            .'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<sheets><sheet name="Sheet1" sheetId="1" r:id="rId1"/></sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            .'</Relationships>');
        foreach ($extraEntries as $entryName => $content) {
            $zip->addFromString($entryName, $content);
        }
        $zip->close();

        return $path;
    }
}
