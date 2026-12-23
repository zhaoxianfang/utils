<?php

declare(strict_types=1);

namespace zxf\Utils\Tests\Unit;

use InvalidArgumentException;
use ReflectionMethod;
use ZipArchive;
use zxf\Utils\Office\Detector;
use zxf\Utils\Office\Excel\Excel;
use zxf\Utils\Office\Excel\Export as ExcelExport;
use zxf\Utils\Office\Excel\Security as ExcelSecurity;
use zxf\Utils\Office\Word\Export as WordExport;
use zxf\Utils\Office\Word\Security as WordSecurity;
use zxf\Utils\Office\Word\Word;
use zxf\Utils\Files\File;
use zxf\Utils\Tests\Assert;
use zxf\Utils\Tests\TestCase;

/**
 * Office 模块 2.1 增强测试：文件类型判定 / DDE 域拦截 / 危险公式闸 / 写侧扩展名白名单
 *
 * 权威依据（对照学习）：
 * - NVISO/SensePost YARA：DDE / DDEAUTO 域指令可无宏执行命令（读取侧拒绝）；
 * - OWASP Formula Injection + XLM 分析：=DDE/=EXEC/=CALL/=RUN、cmd| 管道为高危；
 * - WEBSERVICE+FILTERXML 组合外带为高危，单用为 medium（默认记录不拒绝）。
 */
class OfficeDetectorTest extends TestCase
{
    private const XML_HEAD = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';

    private const NS_MAIN = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

    private const NS_PKG_REL = 'http://schemas.openxmlformats.org/package/2006/relationships';

    /** @var string 临时目录 */
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir().'/zxf_office_det_'.bin2hex(random_bytes(4));
        mkdir($this->tmpDir, 0755, true);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tmpDir)) {
            File::safeDeleteDirectory($this->tmpDir);
        }
    }

    /* ------------------------------------------------------------ Detector 判定 */

    /**
     * 真实生成的 docx/xlsx 结构级识别（扩展名正确路径）
     */
    public function testDetectRealPackages(): void
    {
        $docx = $this->tmpDir.'/real.docx';
        WordExport::write($docx, [['type' => 'paragraph', 'text' => '甲']]);
        $xlsx = $this->tmpDir.'/real.xlsx';
        ExcelExport::saveAs($xlsx, ['S' => [['a']]]);

        Assert::same('docx', Detector::detect($docx)['kind']);
        Assert::same('xlsx', Detector::detect($xlsx)['kind']);
        Assert::true(Word::isWord($docx));
        Assert::false(Word::isWord($xlsx), '表格不是文档');
        Assert::true(Excel::isExcel($xlsx));
        Assert::false(Excel::isExcel($docx), '文档不是表格');
    }

    /**
     * 扩展名伪造：docx 改名 .xlsx 后仍按内容识别为文档；判定方法不信任扩展名
     */
    public function testDetectDefeatsExtensionSpoofing(): void
    {
        $docx = $this->tmpDir.'/real.docx';
        WordExport::write($docx, [['type' => 'paragraph', 'text' => '甲']]);
        copy($docx, $this->tmpDir.'/lie.xlsx');

        $info = Detector::detect($this->tmpDir.'/lie.xlsx');
        Assert::same('docx', $info['kind'], '内容优先于扩展名');
        Assert::false(Excel::isExcel($this->tmpDir.'/lie.xlsx', false), '伪造成 xlsx 不算表格');
        Assert::true(Word::isWord($this->tmpDir.'/lie.xlsx'), '改名后仍是文档');
    }

    /**
     * 无扩展名的合法包：detect 判型 + 门面 detectFormat 兜底读取
     */
    public function testDetectWithoutExtension(): void
    {
        $xlsx = $this->tmpDir.'/real.xlsx';
        ExcelExport::saveAs($xlsx, ['S' => [['名', 1]]]);
        copy($xlsx, $this->tmpDir.'/noext');

        Assert::same('xlsx', Detector::detect($this->tmpDir.'/noext')['kind']);
        Assert::same('xlsx', Excel::detectFormat($this->tmpDir.'/noext'));
        $data = Excel::read($this->tmpDir.'/noext');
        Assert::same('名', $data['S']['rows'][0][0] ?? null);
    }

    /**
     * 旧实现可绕过点：伪造 PK 头（无中央目录）不再通过 canRead
     */
    public function testCanReadRejectsFakeZipHeader(): void
    {
        file_put_contents($this->tmpDir.'/fakepk.docx', "PK\x03\x04".random_bytes(64));
        Assert::false(Word::canRead($this->tmpDir.'/fakepk.docx'), '旧实现（仅看头）为 true，新实现按结构拒绝');
        Assert::false(Word::isWord($this->tmpDir.'/fakepk.docx'));
    }

    /**
     * 宏变体、加密包、旧 OLE、RTF、普通 zip 与各类异常输入
     */
    public function testDetectVariantsAndEdgeInputs(): void
    {
        // xlsm（含 vbaProject.bin）
        $xlsm = $this->tmpDir.'/macro.xlsm';
        $zip = new ZipArchive;
        $zip->open($xlsm, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml', self::XML_HEAD.'<Types/>');
        $zip->addFromString('xl/workbook.xml', self::XML_HEAD.'<workbook/>');
        $zip->addFromString('xl/vbaProject.bin', 'macrobin');
        $zip->close();
        Assert::same('xlsm', Detector::detect($xlsm)['kind']);

        // 加密包
        $enc = $this->tmpDir.'/enc.docx';
        $zip = new ZipArchive;
        $zip->open($enc, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('EncryptedPackage', 'blob');
        $zip->addFromString('encryptioninfo', 'info');
        $zip->close();
        $encInfo = Detector::detect($enc);
        Assert::same('encrypted', $encInfo['kind']);
        Assert::true($encInfo['encrypted']);

        // OLE2 旧格式
        file_put_contents($this->tmpDir.'/legacy.doc', "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1".str_repeat("\0", 500));
        Assert::same('ole', Detector::detect($this->tmpDir.'/legacy.doc')['kind']);

        // RTF
        file_put_contents($this->tmpDir.'/old.rtf', '{\\rtf1\\ansi hello}');
        Assert::same('rtf', Detector::detect($this->tmpDir.'/old.rtf')['kind']);

        // 普通 zip / 空文件 / 缺失 / 目录 / NUL 路径（永不抛异常）
        $plain = $this->tmpDir.'/plain.zip';
        $zip = new ZipArchive;
        $zip->open($plain, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('a.txt', 'x');
        $zip->close();
        Assert::same('zip', Detector::detect($plain)['kind']);
        Assert::false(Excel::isExcel($plain));

        file_put_contents($this->tmpDir.'/empty.docx', '');
        Assert::same('empty', Detector::detect($this->tmpDir.'/empty.docx')['kind']);
        Assert::same('missing', Detector::detect($this->tmpDir.'/none.docx')['kind']);
        Assert::same('directory', Detector::detect($this->tmpDir)['kind']);
        Assert::same('invalid', Detector::detect("/tmp/\0bad")['kind']);
    }

    /**
     * polyglot/伪装：PE 头改名 .docx 判 binary + dangerous，isWord 拒绝
     */
    public function testDetectForeignCarriers(): void
    {
        file_put_contents($this->tmpDir.'/evil.docx', "MZ\x90\x03".random_bytes(64));
        $info = Detector::detect($this->tmpDir.'/evil.docx');
        Assert::same('binary', $info['kind']);
        Assert::true($info['obfuscated']);
        Assert::true($info['dangerous'], '可执行载体 + Office 扩展名 → 高危');
        Assert::false(Word::isWord($this->tmpDir.'/evil.docx'));

        file_put_contents($this->tmpDir.'/pdf.docx', "%PDF-1.4\n".random_bytes(48));
        Assert::true(Detector::detect($this->tmpDir.'/pdf.docx')['obfuscated'], 'PDF 改名也算伪装');
    }

    /**
     * CSV/TSV 判定：扩展名路径 + 无扩展名的分隔符一致性嗅探；散文不误判
     */
    public function testDetectCsvText(): void
    {
        file_put_contents($this->tmpDir.'/data.csv', "a,b,c\n1,2,3\n4,5,6\n");
        Assert::true(Excel::isExcel($this->tmpDir.'/data.csv'));
        Assert::same('text', Detector::detect($this->tmpDir.'/data.csv')['kind']);
        // Excel::read 走 CSV 通道
        $rows = Excel::rows($this->tmpDir.'/data.csv');
        Assert::same('b', $rows[0][1] ?? null);

        copy($this->tmpDir.'/data.csv', $this->tmpDir.'/noextcsv');
        Assert::true(Excel::isExcel($this->tmpDir.'/noextcsv'), '一致分隔符无扩展名 → 表格');

        copy($this->tmpDir.'/data.csv', $this->tmpDir.'/other.tsv');
        Assert::true(Excel::isExcel($this->tmpDir.'/other.tsv'), 'tsv 扩展名计入文本表格');

        file_put_contents($this->tmpDir.'/prose.txt', "hello world this is prose\nsecond line here\n");
        Assert::false(Excel::isExcel($this->tmpDir.'/prose.txt'), '散文不是表格');
        // allowCsv=false 时 CSV 不计入
        Assert::false(Excel::isExcel($this->tmpDir.'/data.csv', false));
    }

    /* ------------------------------------------------------------ Word DDE 拦截 */

    /**
     * 构造含域指令的 docx（$instr 可为数组，模拟 rsid 拆段）
     *
     * @param  array<int,string>|string  $instr
     */
    private function buildDocxWithFields(string $path, array|string $instr, bool $fldSimple = false): void
    {
        if ($fldSimple) {
            $body = '<w:p><w:fldSimple w:instr="'.$instr[0].'"/></w:p>';
        } else {
            $runs = '';
            foreach ((array) $instr as $piece) {
                $runs .= '<w:r><w:instrText xml:space="preserve">'.$piece.'</w:instrText></w:r>';
            }
            $body = '<w:p>'.$runs.'</w:p>';
        }
        $document = self::XML_HEAD
            .'<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>'
            .$body.'</w:body></w:document>';
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml', self::XML_HEAD.'<Types/>');
        $zip->addFromString('word/document.xml', $document);
        $zip->close();
    }

    /**
     * DDEAUTO 域默认拒绝；reject_dde_fields=false 放行并透出 dangerous_fields
     */
    public function testWordDdeFieldRejected(): void
    {
        $path = $this->tmpDir.'/dde.docx';
        $this->buildDocxWithFields($path, ' DDEAUTO c:\\windows\\system32\\cmd.exe &quot;/k calc&quot; ');
        Assert::throws(
            \zxf\Utils\Office\Word\Exception\SecurityViolationException::class,
            fn () => Word::read($path),
            'DDEAUTO 域默认拒绝'
        );
        // 结构判定不受影响：仍是文档（读取拒绝由 Security 负责）
        Assert::same('docx', Detector::detect($path)['kind']);

        $allowed = Word::read($path, ['reject_dde_fields' => false]);
        Assert::same(1, $allowed['dangerous_fields']['DDEAUTO'] ?? 0);
    }

    /**
     * rsid 拆段绕过（"DDE"+"AUTO" 分两个 instrText）经拼接后仍能命中
     */
    public function testWordDdeSplitBypassBlocked(): void
    {
        $path = $this->tmpDir.'/dde_split.docx';
        $this->buildDocxWithFields($path, [' DDE', 'AUTO c:\\cmd.exe "/k calc" ']);
        Assert::throws(
            \zxf\Utils\Office\Word\Exception\SecurityViolationException::class,
            fn () => Word::read($path),
            '拆段 DDEAUTO 拼接检测拒绝'
        );
    }

    /**
     * fldSimple 属性形式（INCLUDETEXT 远程取数）默认拒绝
     */
    public function testWordFldSimpleIncludeTextRejected(): void
    {
        $path = $this->tmpDir.'/fld.docx';
        $this->buildDocxWithFields($path, [' INCLUDETEXT &quot;http://evil/x.txt&quot; '], true);
        Assert::throws(
            \zxf\Utils\Office\Word\Exception\SecurityViolationException::class,
            fn () => Word::read($path),
            'fldSimple INCLUDETEXT 拒绝'
        );
    }

    /**
     * 合法域不受影响：PAGE / TOC 导出后正常回读（回归防线）
     */
    public function testLegitimateFieldsUnaffected(): void
    {
        $path = $this->tmpDir.'/toc.docx';
        $export = new WordExport();
        $export->addToc();
        $export->setFooter(['text' => '', 'page_number' => 'X/Y']);
        $export->save($path);

        $data = Word::read($path);
        Assert::false(isset($data['dangerous_fields']), 'PAGE/TOC 不应触发危险域');
        Assert::true($data['text'] !== '' || $data['paragraphs'] !== []);
    }

    /**
     * 写侧纵深防御：renderField 拒绝危险域指令（反射覆盖未来误用路径）
     */
    public function testWordExportRejectsDangerousFieldInstruction(): void
    {
        $export = new WordExport();
        $method = new ReflectionMethod($export, 'renderField');
        Assert::throws(
            \zxf\Utils\Office\Word\Exception\WriteException::class,
            fn () => $method->invoke($export, ' DDEAUTO c:\\cmd ', []),
            '写出侧 DDE 指令拒绝'
        );
        // 合法 PAGE 正常渲染
        $xml = $method->invoke($export, ' PAGE ', []);
        Assert::stringContains('instrText', $xml);
    }

    /* ------------------------------------------------------------ Excel 危险公式 */

    /**
     * formulaRisk 静态分类：high/medium/安全 + 绕过变体（引号伪装、空白注入、大小写）
     */
    public function testFormulaRiskClassification(): void
    {
        Assert::same('high', ExcelSecurity::formulaRisk('=DDE auto "cmd" "/c calc"')['level'] ?? '');
        Assert::same('high', ExcelSecurity::formulaRisk("=RUN(\"calc\")")['level'] ?? '');
        Assert::same('high', ExcelSecurity::formulaRisk("=EXEC(\"notepad\")")['level'] ?? '');
        Assert::same('high', ExcelSecurity::formulaRisk("=CALL(\"urlmon\")")['level'] ?? '');
        Assert::same('high', ExcelSecurity::formulaRisk('=HYPERLINK("cmd| /c calc")')['level'] ?? '');
        Assert::same('high', ExcelSecurity::formulaRisk('=powershell -enc AAA')['level'] ?? '');
        Assert::same('high', ExcelSecurity::formulaRisk('=FILTERXML(WEBSERVICE(A1),"//x")')['level'] ?? '');
        Assert::same('medium', ExcelSecurity::formulaRisk('=WEBSERVICE(A1)')['level'] ?? '');
        Assert::same('medium', ExcelSecurity::formulaRisk('=RTD("x",null,"y")')['level'] ?? '');

        // 伪装绕过
        Assert::same('high', ExcelSecurity::formulaRisk("'=DDE auto \"cmd\"")['level'] ?? '', '前导单引号伪装');
        Assert::same('high', ExcelSecurity::formulaRisk("=D\tDE auto \"cmd\"")['level'] ?? '', '制表符拆词');
        Assert::same('high', ExcelSecurity::formulaRisk('  =dde auto "cmd"')['level'] ?? '', '前导空白+小写');

        // 安全公式不误伤
        Assert::null(ExcelSecurity::formulaRisk('=SUM(A1:A9)'));
        Assert::null(ExcelSecurity::formulaRisk('=IF(A1>0,"OK","NG")'));
        Assert::null(ExcelSecurity::formulaRisk('=CONCATENATE("ADDED","x")'), '"ADDED" 不触发 DDE 锚定');
        Assert::null(ExcelSecurity::formulaRisk('纯文本'));
        Assert::null(ExcelSecurity::formulaRisk(null));
    }

    /**
     * 读侧闸：含 DDE 公式的 xlsx 默认整体拒绝；放行后 dangerous_formulas 逐格报告
     */
    public function testExcelReadFormulaGate(): void
    {
        $path = $this->tmpDir.'/eviformula.xlsx';
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml', self::XML_HEAD.'<Types/>');
        $zip->addFromString('xl/workbook.xml', self::XML_HEAD
            .'<workbook xmlns="'.self::NS_MAIN.'" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .'<sheets><sheet name="S1" sheetId="1" r:id="rId1"/></sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', self::XML_HEAD
            .'<Relationships xmlns="'.self::NS_PKG_REL.'">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            .'</Relationships>');
        $zip->addFromString('xl/worksheets/sheet1.xml', self::XML_HEAD
            .'<worksheet xmlns="'.self::NS_MAIN.'"><sheetData>'
            .'<row r="1"><c r="A1"><f>DDE auto &quot;cmd&quot; &quot;/k calc&quot;</f><v>x</v></c></row>'
            .'</sheetData></worksheet>');
        $zip->close();

        Assert::throws(
            \zxf\Utils\Office\Excel\Exception\SecurityViolationException::class,
            fn () => Excel::read($path),
            '高危公式默认拒绝读取'
        );

        $soft = Excel::read($path, ['security' => ['reject_dangerous_formulas' => false]]);
        Assert::same('high', $soft['S1']['dangerous_formulas']['A1']['level'] ?? '');
    }

    /**
     * medium 外带函数：默认放行并报告；reject_external_formulas=true 时拒绝
     */
    public function testExcelMediumFormulaPolicy(): void
    {
        $path = $this->tmpDir.'/webformula.xlsx';
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml', self::XML_HEAD.'<Types/>');
        $zip->addFromString('xl/workbook.xml', self::XML_HEAD
            .'<workbook xmlns="'.self::NS_MAIN.'" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .'<sheets><sheet name="S1" sheetId="1" r:id="rId1"/></sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', self::XML_HEAD
            .'<Relationships xmlns="'.self::NS_PKG_REL.'">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            .'</Relationships>');
        $zip->addFromString('xl/worksheets/sheet1.xml', self::XML_HEAD
            .'<worksheet xmlns="'.self::NS_MAIN.'"><sheetData>'
            .'<row r="1"><c r="A1"><f>WEBSERVICE(&quot;http://x&quot;)</f><v>ok</v></c></row>'
            .'</sheetData></worksheet>');
        $zip->close();

        $data = Excel::read($path);
        Assert::same('medium', $data['S1']['dangerous_formulas']['A1']['level'] ?? '');
        Assert::same('ok', $data['S1']['rows'][0][0] ?? null);

        Assert::throws(
            \zxf\Utils\Office\Excel\Exception\SecurityViolationException::class,
            fn () => Excel::read($path, ['security' => ['reject_external_formulas' => true]]),
            '严格模式拒绝 medium'
        );
    }

    /**
     * 流式 iterate 路径同样过闸
     */
    public function testExcelIterateFormulaGate(): void
    {
        $path = $this->tmpDir.'/eviformula.xlsx';
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml', self::XML_HEAD.'<Types/>');
        $zip->addFromString('xl/workbook.xml', self::XML_HEAD
            .'<workbook xmlns="'.self::NS_MAIN.'" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .'<sheets><sheet name="S1" sheetId="1" r:id="rId1"/></sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', self::XML_HEAD
            .'<Relationships xmlns="'.self::NS_PKG_REL.'">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            .'</Relationships>');
        $zip->addFromString('xl/worksheets/sheet1.xml', self::XML_HEAD
            .'<worksheet xmlns="'.self::NS_MAIN.'"><sheetData>'
            .'<row r="1"><c r="A1"><f>DDE auto &quot;cmd&quot;</f><v>x</v></c></row>'
            .'</sheetData></worksheet>');
        $zip->close();

        Assert::throws(
            \zxf\Utils\Office\Excel\Exception\SecurityViolationException::class,
            static function () use ($path): void {
                foreach (Excel::iterate($path) as $row) {
                    // 消费迭代器触发流式解析
                    unset($row);
                }
            },
            'iterate 流式路径同样过闸'
        );
    }

    /**
     * 写侧闸：显式公式 / cellTypes=formula / formulas=true 三条路径全部拒绝高危
     */
    public function testExcelExportGuardsFormulas(): void
    {
        // formulas 映射（工作表级选项：与 rows 平级）
        Assert::throws(
            \zxf\Utils\Office\Excel\Exception\WriteException::class,
            fn () => ExcelExport::binary(['S' => ['rows' => [['a'], ['b']], 'formulas' => ['A1' => '=DDE auto "cmd" "/c calc"']]]),
            'formulas 映射写出 DDE 拒绝'
        );
        // cellTypes=formula
        Assert::throws(
            \zxf\Utils\Office\Excel\Exception\WriteException::class,
            fn () => ExcelExport::binary(['S' => ['rows' => [['=DDE auto "cmd"']], 'cellTypes' => ['A1' => 'formula']]]),
            'cellTypes=formula 写出 DDE 拒绝'
        );
        // formulas=true 值转公式
        Assert::throws(
            \zxf\Utils\Office\Excel\Exception\WriteException::class,
            fn () => ExcelExport::binary(['S' => ['rows' => [['=DDE auto "cmd"']], 'formulas' => true]]),
            'formulas=true 值转公式写出 DDE 拒绝'
        );
        // medium 写出成功（默认放行）
        $binary = ExcelExport::binary(['S' => ['rows' => [['a'], ['b']], 'formulas' => ['A1' => 'WEBSERVICE("http://x")']]]);
        Assert::stringContains('PK', substr($binary, 0, 4));
    }

    /* ------------------------------------------------------------ 写侧扩展名白名单 */

    /**
     * 保存路径非白名单扩展名安全改写：绝不以 .php 等危险扩展名落盘，返回值/属性同步实际路径
     */
    public function testWriteExtensionWhitelist(): void
    {
        $phpWord = $this->tmpDir.'/shell.php';
        $returned = Word::write($phpWord, [['type' => 'paragraph', 'text' => 'x']]);
        Assert::false(file_exists($phpWord), '危险扩展名原始路径不得落盘');
        Assert::same($phpWord.'.docx', $returned, 'Word::write 返回实际改写路径');
        Assert::true(file_exists($returned));

        $phpExcel = $this->tmpDir.'/shell2.php';
        $saved = Excel::write($phpExcel, ['S' => [['a']]]);
        Assert::false(file_exists($phpExcel));
        Assert::same($phpExcel.'.xlsx', $saved);
        Assert::true(file_exists($saved));

        // 正常扩展名不受影响
        $ok = Word::write($this->tmpDir.'/ok.docx', [['type' => 'paragraph', 'text' => 'x']]);
        Assert::same($this->tmpDir.'/ok.docx', $ok);
        // 改写后的产物可正常回读
        Assert::stringContains('x', Word::text($returned));
    }

    /**
     * Word Security 无扩展名放行 + 危险域选项贯通（securityFrom 键完整性回归）
     */
    public function testWordSecurityNoExtensionAndOptionPassthrough(): void
    {
        $docx = $this->tmpDir.'/real.docx';
        WordExport::write($docx, [['type' => 'paragraph', 'text' => 'x']]);
        $noext = $this->tmpDir.'/noextdoc';
        copy($docx, $noext);
        // 无扩展名可读（主部件校验兜底）
        Assert::stringContains('x', Word::text($noext));
        // 危险扩展名仍拒绝
        $bad = $this->tmpDir.'/bad.exe';
        copy($docx, $bad);
        Assert::throws(
            InvalidArgumentException::class,
            fn () => Word::read($bad)
        );

        // securityFrom 贯通回归：reject_dde_fields 键必须生效
        $dde = $this->tmpDir.'/dde2.docx';
        $this->buildDocxWithFields($dde, ' DDEAUTO c:\\cmd ');
        Assert::throws(
            \zxf\Utils\Office\Word\Exception\SecurityViolationException::class,
            fn () => Word::read($dde)
        );
        $info = Word::read($dde, ['reject_dde_fields' => false]);
        Assert::contains('DDEAUTO', array_keys($info['dangerous_fields'] ?? []));

        // Security 直接构造同样生效
        $security = new WordSecurity(['reject_dde_fields' => false]);
        $import = new \zxf\Utils\Office\Word\Import($dde, $security);
        $direct = $import->parse(['images' => false]);
        $import->close();
        Assert::contains('DDEAUTO', array_keys($direct['dangerous_fields'] ?? []));
    }
}
