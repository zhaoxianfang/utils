<?php

declare(strict_types=1);

namespace zxf\Utils\Tests\Unit;

use DateTimeImmutable;
use DOMDocument;
use ErrorException;
use ZipArchive;
use zxf\Utils\Office\Excel\Csv;
use zxf\Utils\Office\Excel\Excel;
use zxf\Utils\Office\Excel\Exception\InvalidFormatException;
use zxf\Utils\Office\Excel\Export;
use zxf\Utils\Office\Excel\Formula;
use zxf\Utils\Office\Excel\Import;
use zxf\Utils\Office\Excel\Macro;
use zxf\Utils\Office\Excel\Structured;
use zxf\Utils\Office\FileGuard;
use zxf\Utils\Office\OfficeUtil;
use zxf\Utils\Office\Word\Export as WordExport;
use zxf\Utils\Office\Word\Word;
use zxf\Utils\Office\ZipWriter;
use zxf\Utils\Tests\Assert as TestAssert;
use zxf\Utils\Tests\TestCase as BaseTestCase;

abstract class OfficeHardeningCase extends BaseTestCase
{
    /** @var string 本次测试专用临时目录 */
    protected string $workDir;

    protected function setUp(): void
    {
        $this->workDir = sys_get_temp_dir().'/zxf_harden_'.bin2hex(random_bytes(4));
        mkdir($this->workDir, 0755, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->workDir.'/*') ?: [] as $file) {
            if (is_file($file)) {
                @chmod($file, 0644);
                @unlink($file);
            }
        }
        @rmdir($this->workDir);
    }

    /**
     * 构造一个最小合法的 OOXML 工作簿 ZIP（用于畸形部件测试）
     *
     * @param  array<string,string>  $parts  包内部件
     * @return string ZIP 二进制
     */
    protected function makeWorkbookZip(array $parts): string
    {
        $zip = new ZipWriter;
        $zip->add('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            .'<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            .'</Types>');
        $zip->add('_rels/.rels', '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            .'</Relationships>');
        $zip->add('xl/workbook.xml', '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .'<sheets><sheet name="S" sheetId="1" r:id="rId1"/></sheets></workbook>');
        $zip->add('xl/_rels/workbook.xml.rels', '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            .'</Relationships>');
        foreach ($parts as $name => $data) {
            $zip->add($name, $data);
        }

        return $zip->archive();
    }

    /**
     * 在严格错误转异常模式下执行回调，捕获任何 PHP Warning/Notice/Deprecated
     *
     * @param  callable  $callback  待执行回调
     * @return mixed 回调返回值
     */
    protected function strict(callable $callback): mixed
    {
        set_error_handler(static function (int $no, string $str, string $file, int $line): bool {
            throw new ErrorException($str, 0, $no, $file, $line);
        });
        try {
            return $callback();
        } finally {
            restore_error_handler();
        }
    }
}

class OfficeHardeningTest extends OfficeHardeningCase
{
    /**
     * 公式词法分析遇到未加引号的中文/全角字符不得游标停滞导致内存耗尽
     */
    public function testFormulaTokenizerNonAsciiDoesNotHang(): void
    {
        $formula = new Formula;
        foreach (['=SUM(不存在表!A1:A3)', '=中文函数(1)', '=1+中文', '＝１＋１'] as $expr) {
            $value = $this->strict(static fn (): mixed => $formula->evaluate($expr));
            TestAssert::true(is_string($value) || is_numeric($value), '公式 '.$expr.' 应返回标量或错误值');
            TestAssert::false(is_string($value) && str_starts_with($value, '='), '公式 '.$expr.' 不得泄漏表达式');
        }
        TestAssert::same('中文文本', $formula->evaluate('="中文文本"&A1'), '引号内中文文本应正常求值');
    }

    /**
     * 公式日期函数在极端序列号下应返回 #NUM!，且 TEXT 分钟与 DATE 月份回退正确
     */
    public function testFormulaDateBoundaryAndTextMinuteFormat(): void
    {
        $formula = new Formula;
        foreach (['=YEAR(1E+20)', '=TEXT(1E+20,"yyyy-mm-dd")', '=WEEKDAY(-1E+20)', '=EDATE(1E+20,12)'] as $expr) {
            TestAssert::same('#NUM!', $this->strict(static fn (): mixed => $formula->evaluate($expr)), $expr.' 必须返回 #NUM!');
        }
        TestAssert::same('2025-12-09 00:00:00', $formula->evaluate('=TEXT(46000,"yyyy-mm-dd hh:mm:ss")'), 'TEXT 的 mm 在 hh 后应表示分钟');
        TestAssert::same(45992.0, $formula->evaluate('=DATE(2026,0,1)'), 'DATE 月份 0 应回退到上一年 12 月');
    }

    /**
     * 公式空参数、循环引用、除零与非法数字格式不得抛出未捕获异常或 PHP Warning
     */
    public function testFormulaSafeOnEmptyAndInvalidArgs(): void
    {
        $formula = new Formula(['S' => [['=B1', '=A1']]], ['S' => ['A1' => '=B1', 'B1' => '=A1']]);
        foreach (['=SUM()', '=IFERROR(1/0,"OK")', '=VLOOKUP(1,A1:C3,5,FALSE)', '=MOD(10,0)', '=SQRT(-1)', '=ROUND(1.5,1000)'] as $expr) {
            $value = $this->strict(static fn (): mixed => $formula->evaluate($expr));
            TestAssert::false(is_string($value) && str_starts_with($value, '='), $expr.' 不得泄漏表达式');
        }
        TestAssert::same('OK', $formula->evaluate('=IFERROR(1/0,"OK")'), 'IFERROR 应惰性捕获除零错误');
    }

    /**
     * 图片尺寸解析对截断、零尺寸、OS/2 DIB12 与非法字节必须安全
     */
    public function testImageSizeTruncatedAndDib12(): void
    {
        $this->strict(static function (): void {
            TestAssert::null(OfficeUtil::imageSize(''), '空数据应返回 null');
            TestAssert::null(OfficeUtil::imageSize("\x89PNG\r\n\x1A\n".pack('N', 13).'IHDR'), '截断 PNG 应返回 null');
            TestAssert::null(OfficeUtil::imageSize("GIF89a\x00\x00\x00\x00"), '零尺寸 GIF 应返回 null');
            $pngZero = "\x89PNG\r\n\x1A\n".pack('N', 13).'IHDR'.pack('NN', 0, 0).pack('C5', 8, 2, 0, 0, 0).str_repeat("\0", 12);
            TestAssert::null(OfficeUtil::imageSize($pngZero), '零尺寸 PNG 应返回 null');
            $bmp12 = 'BM'.str_repeat("\0", 12).pack('V', 12).pack('v', 2).pack('v', 3).str_repeat("\0", 20);
            TestAssert::same([2, 3], OfficeUtil::imageSize($bmp12), 'OS/2 DIB12 BMP 应正确解析宽高');
        });
    }

    /**
     * Excel/Word 图片尺寸统一复用 OfficeUtil，损坏图片不产生 PHP Warning
     */
    public function testExcelExportReusesSharedImageSize(): void
    {
        $file = $this->workDir.'/broken_image.xlsx';
        $this->strict(static function () use ($file): void {
            $export = new Export;
            $export->addSheet('图', [[1, null, 3]]);
            $export->addImageData('B1', "\x89PNG\r\n\x1A\n".pack('N', 13).'IHDR', 20, 20);
            $export->save($file);
        });
        $data = Excel::read($file);
        TestAssert::count(1, $data['图']['images'], '损坏图片仍应保留 1 个媒体引用');
    }

    /**
     * CSV 分隔符与包围符冲突时应显式拒绝，避免静默生成不可解析的文件
     */
    public function testCsvDelimiterEnclosureConflict(): void
    {
        TestAssert::throws(InvalidFormatException::class, static fn (): string => Csv::binary(
            [['a', 'b']],
            ['delimiter' => '"', 'enclosure' => '"']
        ), '分隔符与包围符相同必须抛出异常');
    }

    /**
     * Word 日期域含双引号字面量时映射为单引号，不破坏域开关与 XML
     */
    public function testWordDateFieldQuotedLiteral(): void
    {
        $file = $this->workDir.'/date_header.docx';
        $export = new WordExport;
        $export->setHeader(['text' => '报表', 'date' => 'Y "年" m "月" d "日"']);
        $export->addParagraph('正文');
        $export->save($file);

        $zip = new ZipArchive;
        $zip->open($file);
        $xml = $zip->getFromName('word/header1.xml');
        $zip->close();
        $decoded = html_entity_decode((string) $xml, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        TestAssert::stringContains("DATE \\@ \"yyyy '年' MM '月' dd '日'\" ", $decoded, '日期域字面量应转为单引号');
        TestAssert::true((new DOMDocument)->loadXML((string) $xml), '页眉 XML 必须良构');
        TestAssert::stringContains('正文', Word::read($file)['paragraphs'][0]['text']);
    }

    /**
     * Excel ISO 8601 日期单元格带时区后缀时按墙上时间解析，不受默认时区影响
     */
    public function testExcelIsoDateTimezoneNeutral(): void
    {
        $file = $this->workDir.'/iso_dates.xlsx';
        file_put_contents($file, $this->makeWorkbookZip([
            'xl/worksheets/sheet1.xml' => '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
                .'<sheetData><row r="1">'
                .'<c r="A1" t="d"><v>2026-01-02T22:00:00Z</v></c>'
                .'<c r="B1" t="d"><v>2026-01-02T22:00:00+08:00</v></c>'
                .'<c r="C1" t="d"><v>not-a-date</v></c>'
                .'</row></sheetData></worksheet>',
        ]));
        $row = Excel::read($file)['S']['rows'][0];
        TestAssert::same(['2026-01-02 22:00:00', '2026-01-02 22:00:00', 'not-a-date'], $row, 'ISO 日期不得跨日偏移或崩溃');
    }

    /**
     * 畸形 CFB 目录树循环引用不得导致无限递归，且宏仍可安全剥离
     */
    public function testMacroCyclicCfbTreeAndStrip(): void
    {
        $file = $this->workDir.'/cyclic.xlsm';
        $header = str_repeat("\0", 512);
        $header = substr_replace($header, "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1", 0, 8);
        $header = substr_replace($header, pack('v', 9), 30, 2);
        $header = substr_replace($header, pack('v', 6), 32, 2);
        $header = substr_replace($header, pack('V', 1), 44, 4);
        $header = substr_replace($header, pack('V', 1), 48, 4);
        $header = substr_replace($header, pack('V', 4096), 56, 4);
        $header = substr_replace($header, pack('V', 0), 76, 4);
        $entry = str_repeat("\0", 128);
        $entry = substr_replace($entry, pack('v', 4), 64, 2);
        $entry[66] = chr(5);
        $entry = substr_replace($entry, pack('v', 0), 68, 2);
        $entry = substr_replace($entry, pack('v', 0), 70, 2);
        $entry = substr_replace($entry, pack('v', 0), 72, 2);
        $cfb = $header.pack('V*', ...array_fill(0, 128, 0xFFFFFFFE)).str_repeat("\0", 512).$entry;

        $zip = new ZipWriter;
        $zip->add('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.ms-excel.sheet.macroEnabled.main+xml"/>'
            .'<Override PartName="/xl/vbaProject.bin" ContentType="application/vnd.ms-office.vbaProject"/></Types>');
        $zip->add('_rels/.rels', '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
        $zip->add('xl/workbook.xml', '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .'<sheets><sheet name="S" sheetId="1" r:id="rId1"/></sheets></workbook>');
        $zip->add('xl/worksheets/sheet1.xml', '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData/></worksheet>');
        $zip->add('xl/vbaProject.bin', $cfb);
        file_put_contents($file, $zip->archive());

        $this->strict(static function () use ($file): void {
            TestAssert::true(Macro::inspect($file)['has_macro'], '应识别 vbaProject.bin');
            $target = dirname($file).'/cyclic_clean.xlsx';
            Macro::strip($file, $target);
            TestAssert::false(Macro::inspect($target)['has_macro'], '剥离后不应含宏');
        });
    }

    /**
     * NULL、空行与极端日期在导出/导入/结构化解析链路中保持数据语义
     */
    public function testNullEmptyAndExtremeDateRoundTrip(): void
    {
        $file = $this->workDir.'/nulls_dates.xlsx';
        $this->strict(static function () use ($file): void {
            Excel::write($file, [
                'A' => [['a', 'b'], [], [null, null, null], ['尾行']],
                '日期' => [[
                    new \DateTimeImmutable('1900-01-01'),
                    new \DateTimeImmutable('1900-02-28'),
                    new \DateTimeImmutable('1900-03-01'),
                    new \DateTimeImmutable('9999-12-31 23:59:59'),
                    null,
                    '非法日期文本',
                ]],
            ]);
        });
        $data = Excel::read($file);
        TestAssert::count(4, $data['A']['rows'], '空行与全 null 行不得造成行号错位');
        TestAssert::null($data['A']['rows'][2][0] ?? null, '全 null 行应回读为 null 单元格');
        TestAssert::same('尾行', $data['A']['rows'][3][0], '空行之后的数据不得错位');
        TestAssert::same('1900-01-01 00:00:00', $data['日期']['rows'][0][0], '1900 闰日补偿前日期');
        TestAssert::same('1900-03-01 00:00:00', $data['日期']['rows'][0][2], '1900 闰日补偿后日期');
        TestAssert::same('9999-12-31 23:59:59', $data['日期']['rows'][0][3], '极端日期不应溢出');
        TestAssert::same('非法日期文本', $data['日期']['rows'][0][5], '非法日期应降级为文本');

        $structured = Structured::fromFile($file, [
            'columns' => [[1 => 'first', 2 => 'second', 3 => 'third']],
            'skip_empty_rows' => true,
        ]);
        TestAssert::true(isset($structured['sheet1']['rows']['row_1']), '结构化首表应存在');
        TestAssert::false(isset($structured['sheet1']['rows']['row_3']), 'skip_empty_rows 应跳过空行');
    }

    /**
     * Word 危险域扫描须解码 XML 实体并折叠空白，防止 DDE&#x9;AUTO 等绕过
     */
    public function testWordDdeDirectiveObfuscationBlocked(): void
    {
        foreach ([' DDE&#x9;AUTO ', ' &#68;DEAUTO ', ' INCLUDE&#x54;EXT '] as $payload) {
            $file = $this->workDir.'/dde_'.bin2hex(random_bytes(3)).'.docx';
            $zip = new ZipWriter;
            $zip->add('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
                .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
                .'<Default Extension="xml" ContentType="application/xml"/>'
                .'<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>');
            $zip->add('_rels/.rels', '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>');
            $zip->add('word/document.xml', '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>'
                .'<w:p><w:r><w:instrText xml:space="preserve">'.$payload.'</w:instrText></w:r></w:p>'
                .'</w:body></w:document>');
            file_put_contents($file, $zip->archive());

            TestAssert::throws(
                \zxf\Utils\Office\Word\Exception\SecurityViolationException::class,
                static fn (): array => Word::read($file),
                '混淆危险域 '.$payload.' 必须被拒绝'
            );
        }
    }

    /**
     * Word 同一域内相邻 w:instrText 按原语义直接拼接，拆分 "DD"+"EAUTO" 仍须拦截
     */
    public function testWordSplitInstrTextDdeBlocked(): void
    {
        $file = $this->workDir.'/split_dde.docx';
        $zip = new ZipWriter;
        $zip->add('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>');
        $zip->add('_rels/.rels', '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>');
        $zip->add('word/document.xml', '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>'
            .'<w:p><w:r><w:instrText>DD</w:instrText><w:instrText>EAUTO "cmd"</w:instrText></w:r></w:p>'
            .'</w:body></w:document>');
        file_put_contents($file, $zip->archive());

        TestAssert::throws(
            \zxf\Utils\Office\Word\Exception\SecurityViolationException::class,
            static fn (): array => Word::read($file),
            '相邻 instrText 拆分 DDEAUTO 必须被拒绝'
        );
    }

    /**
     * 公式通配符须逐字符转义正则元字符并支持 ~ 转义；CHAR 越界不得触发 PHP 弃用警告
     */
    public function testFormulaWildcardInjectionAndCharBounds(): void
    {
        $sheet = ['S' => [['a(b)+', 'a/b', 'a*b', 'a?b', str_repeat('a', 120).'b']]];
        $formula = new Formula($sheet);
        TestAssert::same(1, $formula->evaluate('=COUNTIF(A1:E1,"a(b)*")'), '括号不得被解释为正则分组');
        TestAssert::same(1, $formula->evaluate('=COUNTIF(A1:E1,"a/b*")'), '分隔符 / 不得触发 Unknown modifier');
        TestAssert::same(0, $formula->evaluate('=COUNTIF(A1:E1,"[a-z]*")'), '方括号不得被解释为字符类');
        TestAssert::same(1, $formula->evaluate('=COUNTIF(A1:E1,"a~*b")'), '~* 应匹配字面星号');
        TestAssert::same(1, $formula->evaluate('=COUNTIF(A1:E1,"a~?b")'), '~? 应匹配字面问号');
        TestAssert::same('#VALUE!', $formula->evaluate('=CHAR(-1)'), 'CHAR 越界返回 #VALUE!');
        TestAssert::same('#VALUE!', $formula->evaluate('=CHAR(100000)'), 'CHAR 超 255 返回 #VALUE!');
        TestAssert::same('A', $formula->evaluate('=CHAR(65)'), 'CHAR 正常范围保持正确');
        TestAssert::same(1, $formula->evaluate('=SEARCH("a~*b",C1)'), 'SEARCH 应支持 ~ 转义');
    }

    /**
     * XML 1.0 禁止的 Unicode 非字符必须被清洗，否则生成的 OOXML 会被 Office 判定损坏
     */
    public function testXmlNonCharactersProduceWellFormedOoxml(): void
    {
        $dirty = "a\0b\x01\xEF\xBF\xBEc\xEF\xBF\xBFd\xF3\xB0\x80\xBEe<f&g\xFF\xFEh";
        $xlsx = $this->workDir.'/nonchar.xlsx';
        $docx = $this->workDir.'/nonchar.docx';
        Excel::write($xlsx, ['S' => [[$dirty]]]);
        Word::write($docx, [['type' => 'paragraph', 'text' => $dirty]]);

        foreach ([$xlsx => ['xl/worksheets/sheet1.xml'], $docx => ['word/document.xml']] as $file => $parts) {
            $zip = new ZipArchive;
            TestAssert::true($zip->open($file) === true, '生成压缩包应可打开');
            foreach ($parts as $part) {
                $xml = (string) $zip->getFromName($part);
                $dom = new DOMDocument;
                $previous = libxml_use_internal_errors(true);
                $ok = $dom->loadXML($xml);
                libxml_clear_errors();
                libxml_use_internal_errors($previous);
                TestAssert::true($ok, $part.' 不得含 XML 1.0 非法字符');
            }
            $zip->close();
        }
        TestAssert::true(str_contains((string) Excel::read($xlsx)['S']['rows'][0][0], 'e<f&g'), '正常文本与实体转义不得损坏');
    }

    /**
     * CSV 自动编码探测须采样首行之后的非 ASCII 内容，并清洗 NUL 等控制字符
     */
    public function testCsvEncodingProbeAndControlChars(): void
    {
        $gb = (string) mb_convert_encoding("姓名,年龄\n张三,12\n", 'GB18030', 'UTF-8');
        $gbFile = $this->workDir.'/gb_auto.csv';
        file_put_contents($gbFile, "name,age\n".$gb);
        $rows = Csv::read($gbFile)['rows'];
        TestAssert::same('姓名', $rows[1][0], '首行纯 ASCII + GB18030 正文应正确探测编码');
        TestAssert::same('张三', $rows[2][0], 'GB18030 中文数据不得乱码');

        $nulFile = $this->workDir.'/nul.csv';
        file_put_contents($nulFile, "a\0b,c\x01d\n");
        TestAssert::same(['ab', 'cd'], Csv::read($nulFile)['rows'][0], 'NUL 与控制字符应被清洗');
    }

    /**
     * 共享字符串越界或空索引不得静默复用第 0 项或伪装为空字符串
     */
    public function testSharedStringIndexOutOfBounds(): void
    {
        $sst = '<?xml version="1.0"?><sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" count="1" uniqueCount="1">'
            .'<si><t>首项</t></si></sst>';
        $sheet = '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'
            .'<row r="1"><c r="A1" t="s"><v>0</v></c><c r="B1" t="s"><v>999</v></c>'
            .'<c r="C1" t="s"><v>-1</v></c><c r="D1" t="s"><v></v></c></row></sheetData></worksheet>';
        $file = $this->workDir.'/sst_oob.xlsx';
        file_put_contents($file, $this->makeWorkbookZip([
            'xl/sharedStrings.xml' => $sst,
            'xl/worksheets/sheet1.xml' => $sheet,
        ]));
        $row = Excel::read($file)['S']['rows'][0];
        TestAssert::same('首项', $row[0], '合法索引 0 应正常解析');
        TestAssert::null($row[1], '越界索引应返回 null');
        TestAssert::null($row[2], '负索引应返回 null');
        TestAssert::null($row[3], '空索引应返回 null 而非复用首项');
    }

    /**
     * 原子只读写入：覆盖重复导出、权限 0444、拒绝软链目标
     */
    public function testAtomicWriteReadOnly(): void
    {
        $target = $this->workDir.'/atomic.xlsx';
        TestAssert::same(5, FileGuard::writeReadOnly($target, 'hello'), '首次写入字节数应正确');
        TestAssert::same(0444, fileperms($target) & 0777, '落盘文件应为 0444 只读');
        TestAssert::same(7, FileGuard::writeReadOnly($target, 'world!!'), '覆盖写入应正确替换内容');
        TestAssert::same('world!!', (string) file_get_contents($target), '覆盖后内容应完整');
        TestAssert::same(0444, fileperms($target) & 0777, '覆盖后仍为 0444 只读');

        $link = $this->workDir.'/link.xlsx';
        symlink($target, $link);
        TestAssert::throws(
            \RuntimeException::class,
            static fn (): int => FileGuard::writeReadOnly($link, 'evil'),
            '写入符号链接目标必须被拒绝'
        );
    }

    /**
     * Structured::format() 须防畸形 max_row 百万级空循环，且列索引不得越过 XFD
     */
    public function testStructuredMaliciousMaxRowAndColumnLimit(): void
    {
        $result = Structured::format([
            'S' => ['name' => 'S', 'max_row' => 1048576, 'rows' => [['a', 'b']]],
        ], [[1 => 'first', 16384 => 'too_far', 99999 => 'invalid', 'XFD' => 'last']]);
        TestAssert::count(1, $result['sheet1']['rows'], '不得因畸形 max_row 生成百万空行');
        TestAssert::same('a', $result['sheet1']['rows']['row_1']['first'], '合法列名映射生效');
        TestAssert::false(isset($result['sheet1']['rows']['row_1']['invalid']), '超出 XFD 的列配置应被忽略');
    }

    /**
     * 工作簿级公式开关与财务链式公式：必须写入 <f> 与真实 <v> 缓存值，导入侧回读为数值
     */
    public function testWorkbookFormulaSwitchAndFinancialChain(): void
    {
        $file = $this->workDir.'/financial.xlsx';
        $rows = [
            ['编号', '业务板块', '营业收入', '成本', '毛利润', '毛利率', '日期', '审核状态'],
            [1, '云服务', 8420.50, 4534.20, '=C2-D2', '=E2/C2', new DateTimeImmutable('2026-03-31'), '通过'],
            [2, '企业软件', 5190.20, 1982.70, '=C3-D3', '=E3/C3', new DateTimeImmutable('2026-06-30'), '通过'],
            [3, '智能硬件', 2780.80, 1988.30, '=C4-D4', '=E4/C4', new DateTimeImmutable('2026-09-30'), '待审'],
            ['合计', '', '=SUM(C2:C4)', '=SUM(D2:D4)', '=SUM(E2:E4)', '=E5/C5', new DateTimeImmutable('2026-12-31'), '通过'],
        ];
        $export = Export::make()
            ->setCalcMode('auto', true)
            ->setFormulas(true)
            ->addSheet('经营明细', $rows, ['numberFormats' => ['C2:E5' => '#,##0.00', 'G2:G5' => 'yyyy-mm-dd']])
            ->addSheet('原文表', [['说明', '=1+1']], ['formulas' => false]);
        $export->save($file);

        $zip = new ZipArchive;
        $zip->open($file);
        $sheetXml = $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        foreach (['E2' => 'C2-D2', 'F2' => 'E2/C2', 'C5' => 'SUM(C2:C4)', 'E5' => 'SUM(E2:E4)', 'F5' => 'E5/C5'] as $ref => $expr) {
            TestAssert::true(str_contains((string) $sheetXml, '<c r="'.$ref.'"'), $ref.' 应为公式单元格');
            TestAssert::true(str_contains((string) $sheetXml, '<f>'.$expr.'</f>'), $ref.' 必须写入 <f> 公式');
        }
        TestAssert::true(str_contains((string) $sheetXml, '<f>C2-D2</f><v>3886.3</v>'), 'E2 缓存值应为 3886.3');
        TestAssert::true(str_contains((string) $sheetXml, '<f>SUM(C2:C4)</f><v>16391.5</v>'), 'C5 缓存值应为 16391.5');
        TestAssert::true(str_contains((string) $sheetXml, '<f>SUM(E2:E4)</f><v>7886.3</v>'), 'E5 缓存值应为 7886.3');

        $data = Import::read($file, ['include_formulas' => true]);
        $cells = $data['经营明细']['formula_cells'];
        TestAssert::count(10, $cells, '应识别出 10 个公式单元格');
        TestAssert::true(abs((float) $cells['E2']['value'] - 3886.3) < 0.0001, '回读 E2 应为数值 3886.3');
        TestAssert::true(abs((float) $cells['C5']['value'] - 16391.5) < 0.0001, '回读 C5 应为数值 16391.5');
        TestAssert::true(abs((float) $cells['E5']['value'] - 7886.3) < 0.0001, '回读 E5 应为数值 7886.3');
        TestAssert::true(abs((float) $cells['F5']['value'] - 7886.3 / 16391.5) < 0.0001, '回读 F5 应为数值毛利率');
        TestAssert::same('=1+1', $data['原文表']['rows'][0][1], '单表 formulas=false 应可覆盖全局开关，保留文本防注入');
    }

    /**
     * 定义名称、日期参与公式计算、显式权威缓存值与中文标识符边界
     */
    public function testDefinedNamesDateFormulaAndExplicitCache(): void
    {
        $formula = new Formula(
            ['销售' => [[100, 200], [300, new DateTimeImmutable('2026-03-31')]]],
            [],
            ['税率' => '销售!B1', '销售额' => '销售!A1:A2', '循环名称' => '循环名称+1']
        );
        TestAssert::true(abs((float) $formula->evaluate('=SUM(销售额)*税率') - 80000.0) < 0.0001, '中文定义名称应参与算术与区域求和');
        TestAssert::same(46112.0, $formula->evaluate('=B2+0'), 'DateTimeInterface 单元格应按 Excel 1900 序列号参与计算');
        TestAssert::same(2026, $formula->evaluate('=YEAR(B2)'), '日期单元格应支持 YEAR 等日期函数');
        TestAssert::same(46112.0, $formula->evaluate('=DATEVALUE("2026-03-31")'), 'ISO 日期文本应支持 DATEVALUE 转换');
        TestAssert::same('#NAME?', $formula->evaluate('=循环名称'), '循环定义名称必须返回 #NAME? 而非无限递归');
        TestAssert::same('#NAME?', $formula->evaluate('=未定义名称'), '未知定义名称应返回 #NAME?');

        $explicitFile = $this->workDir.'/explicit_cache.xlsx';
        Export::make()
            ->setFormulas(true)
            ->addSheet('S', [
                [10, '=A1+1'],
                [null, '=A2*2'],
            ], [
                'formulas' => [
                    'A2' => ['formula' => 'CUSTOMFUNC(1)', 'value' => 25],
                ],
            ])
            ->save($explicitFile);
        $explicitData = Import::read($explicitFile)['S']['rows'];
        TestAssert::same(25.0, (float) $explicitData[1][0], '显式给定的缓存值应写入 <v>');
        TestAssert::same(50.0, (float) $explicitData[1][1], '依赖显式缓存值的公式应基于权威结果 25 计算');
    }
}
