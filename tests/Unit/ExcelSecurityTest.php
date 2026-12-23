<?php

declare(strict_types=1);

namespace zxf\Utils\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;
use ZipArchive;
use zxf\Utils\Office\Excel\Export;
use zxf\Utils\Office\Excel\Import;
use zxf\Utils\Office\Excel\Security;
use zxf\Utils\Files\File;
use zxf\Utils\Tests\Assert;
use zxf\Utils\Tests\TestCase;

/**
 * Excel 安全校验与微软单元格内嵌图片测试
 *
 * 覆盖 ZIP 炸弹、路径穿越、XXE、宏、危险扩展名、伪装图片等攻击样本，
 * 以及微软 Excel 新版「置于单元格中」富值图片、日期时区、浮点精度、富文本注音等正确性回归。
 */
class ExcelSecurityTest extends TestCase
{
    private const XML_HEAD = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';

    private const NS_MAIN = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

    private const NS_REL = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    private const NS_PKG_REL = 'http://schemas.openxmlformats.org/package/2006/relationships';

    /** @var string 临时目录 */
    private string $tmpDir;

    /** @var string 图片保存目录 */
    private string $imageDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir().'/zxf_excel_sec_'.bin2hex(random_bytes(4));
        $this->imageDir = $this->tmpDir.'/images';
        mkdir($this->tmpDir, 0755, true);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tmpDir)) {
            File::safeDeleteDirectory($this->tmpDir);
        }
    }

    /**
     * Microsoft 365「置于单元格中」富值图片：
     * vm → metadata.xml → rdRichValue → rdRichValueStructure(_localImage) → richValueRel → media
     *
     * 样本严格按真实 OOXML 结构构造，验证精确识别（而非猜测 r:id 属性）。
     */
    public function testMicrosoftIncellImage(): void
    {
        $xlsx = $this->tmpDir.'/incell.xlsx';
        $this->addRichValueSample($xlsx);

        $sheet = Import::make($xlsx)->setImageSavePath($this->imageDir)->getSheetData(0);
        Assert::count(1, $sheet['images']);
        $image = $sheet['images'][0];
        Assert::same('ms_richvalue', $image['source']);
        Assert::same('A1', $image['cell']);
        Assert::same(1, $image['row']);
        Assert::same(1, $image['col']);
        Assert::same('Sheet1_1_1.png', $image['filename']);
        Assert::true(is_file($this->imageDir.'/Sheet1_1_1.png'));
    }

    /**
     * 超链接的 r:id 不得被误判为图片（旧实现用宽泛属性匹配会误识别）
     */
    public function testHyperlinkNotMistakenForImage(): void
    {
        $xlsx = $this->tmpDir.'/hyperlink.xlsx';
        $sheetXml = $this->xmlHead()
            .'<worksheet xmlns="'.self::NS_MAIN.'" xmlns:r="'.self::NS_REL.'"><sheetData>'
            .'<row r="1"><c r="A1" t="s"><v>0</v></c></row></sheetData>'
            .'<hyperlinks><hyperlink ref="A1" r:id="rIdLink"/></hyperlinks></worksheet>';
        $this->addMinimalParts($xlsx, $sheetXml, [
            'xl/sharedStrings.xml' => $this->xmlHead()
                .'<sst xmlns="'.self::NS_MAIN.'" count="1" uniqueCount="1"><si><t>链接</t></si></sst>',
            'xl/worksheets/_rels/sheet1.xml.rels' => $this->xmlHead()
                .'<Relationships xmlns="'.self::NS_PKG_REL.'">'
                .'<Relationship Id="rIdLink" Type="'.self::NS_REL.'/hyperlink" Target="https://example.com" TargetMode="External"/>'
                .'</Relationships>',
        ]);

        $sheet = Import::make($xlsx)->getSheetData(0);
        Assert::count(0, $sheet['images']);
        Assert::same('链接', $sheet['rows'][0][0]);
    }

    /**
     * 恶意超大单元格坐标必须被拒绝，防止二维结果数组撑爆内存
     */
    public function testHugeCellCoordinateRejected(): void
    {
        $xlsx = $this->tmpDir.'/huge.xlsx';
        $sheetXml = $this->xmlHead()
            .'<worksheet xmlns="'.self::NS_MAIN.'"><sheetData>'
            .'<row r="99999999"><c r="ZZZ99999999" t="n"><v>1</v></c></row>'
            .'</sheetData></worksheet>';
        $this->addMinimalParts($xlsx, $sheetXml);

        $exception = Assert::throws(RuntimeException::class, static fn () => Import::make($xlsx)->getSheetData(0));
        Assert::stringContains('超出允许的行列上限', $exception->getMessage());
    }

    /**
     * ZIP 炸弹：高压缩比条目被拒绝
     */
    public function testZipBombRejected(): void
    {
        $xlsx = $this->tmpDir.'/bomb.xlsx';
        // 解压后 2MB 的单一重复字节，压缩比远超 200:1 且超过绝对体积门槛，构成真实内存威胁
        $this->addMinimalParts($xlsx, null, [
            'xl/bomb.xml' => str_repeat('A', 2 * 1024 * 1024),
        ]);

        $exception = Assert::throws(RuntimeException::class, static fn () => Import::make($xlsx));
        Assert::stringContains('压缩比异常', $exception->getMessage());
    }

    /**
     * 压缩包内路径穿越与绝对路径被拒绝
     */
    public function testPathTraversalRejected(): void
    {
        $xlsx = $this->tmpDir.'/traversal.xlsx';
        $this->addMinimalParts($xlsx, null, ['xl/../../../evil.txt' => 'x']);

        $exception = Assert::throws(RuntimeException::class, static fn () => Import::make($xlsx));
        Assert::stringContains('路径穿越', $exception->getMessage());
    }

    /**
     * XXE / Billion Laughs：DOCTYPE 与 ENTITY 声明被拒绝
     */
    public function testXxeRejected(): void
    {
        $xlsx = $this->tmpDir.'/xxe.xlsx';
        $evilWorkbook = self::XML_HEAD
            .'<!DOCTYPE root [<!ENTITY xxe SYSTEM "file:///etc/passwd">]>'
            .'<workbook xmlns="'.self::NS_MAIN.'" xmlns:r="'.self::NS_REL.'">'
            .'<sheets><sheet name="Sheet1" sheetId="1" r:id="rId1"/></sheets></workbook>';
        $this->addMinimalParts($xlsx, null, ['xl/workbook.xml' => $evilWorkbook]);

        $exception = Assert::throws(RuntimeException::class, static fn () => Import::make($xlsx));
        Assert::stringContains('DOCTYPE', $exception->getMessage());
    }

    /**
     * 宏文件与危险扩展名被拒绝
     */
    public function testMacroAndDangerousExtensionRejected(): void
    {
        $macro = $this->tmpDir.'/macro.xlsx';
        $this->addMinimalParts($macro, null, ['xl/vbaProject.bin' => 'binary']);
        $exception = Assert::throws(RuntimeException::class, static fn () => Import::make($macro));
        Assert::stringContains('宏代码', $exception->getMessage());

        $script = $this->tmpDir.'/script.xlsx';
        $this->addMinimalParts($script, null, ['xl/webshell.php' => '<?php system($_GET["c"]);']);
        $exception = Assert::throws(RuntimeException::class, static fn () => Import::make($script));
        Assert::stringContains('危险条目', $exception->getMessage());
    }

    /**
     * 伪装图片：magic bytes 不匹配的媒体被跳过，绝不落盘
     */
    public function testFakeImageSkipped(): void
    {
        $xlsx = $this->tmpDir.'/fakeimage.xlsx';
        $this->addWpsSample($xlsx, '<?php echo "pwned"; ?>');

        $sheet = Import::make($xlsx)->setImageSavePath($this->imageDir)->getSheetData(0);
        Assert::count(0, $sheet['images']);
        Assert::false(is_dir($this->imageDir));
    }

    /**
     * 安全限制可通过配置放宽或收紧
     */
    public function testSecurityOptions(): void
    {
        $xlsx = $this->tmpDir.'/limited.xlsx';
        $this->addMinimalParts($xlsx);

        // 源文件大小上限设为 1 字节，应被拒绝
        $security = new Security(['max_source_size' => 1]);
        Assert::throws(RuntimeException::class, static fn () => Import::make($xlsx, $security));

        // 默认配置可正常读取
        $sheet = Import::make($xlsx)->getSheetData(0);
        Assert::same('Sheet1', $sheet['name']);
    }

    /**
     * 1904 日期系统偏移正确（历史实现曾错误地沿用 1900 偏移导致日期偏差约 8 年）
     */
    public function testDate1904System(): void
    {
        $xlsx = $this->tmpDir.'/date1904.xlsx';
        $head = self::XML_HEAD;
        $main = self::NS_MAIN;
        $rel = self::NS_REL;
        $pkg = self::NS_PKG_REL;

        $workbook = $head
            .'<workbook xmlns="'.$main.'" xmlns:r="'.$rel.'">'
            .'<workbookPr date1904="1"/>'
            .'<sheets><sheet name="Sheet1" sheetId="1" r:id="rId1"/></sheets></workbook>';
        // 样式 0 使用 numFmtId=14（内置日期时间格式）
        $styles = $head
            .'<styleSheet xmlns="'.$main.'">'
            .'<cellXfs count="1"><xf numFmtId="14" fontId="0" fillId="0" borderId="0" xfId="0"/></cellXfs>'
            .'</styleSheet>';
        // 1904 系统：序列号 0 = 1904-01-01
        $sheet = $head
            .'<worksheet xmlns="'.$main.'"><sheetData>'
            .'<row r="1"><c r="A1" s="0" t="n"><v>0</v></c></row>'
            .'</sheetData></worksheet>';

        $this->addMinimalParts($xlsx, $sheet);
        $this->overwriteEntry($xlsx, 'xl/workbook.xml', $workbook);
        $this->overwriteEntry($xlsx, 'xl/styles.xml', $styles);

        $data = Import::make($xlsx)->setDateFormat('Y-m-d')->getSheetData(0);
        Assert::same('1904-01-01', $data['rows'][0][0]);
    }

    /**
     * 单元格总数上限生效，阻止海量单元格撑爆内存
     */
    public function testCellCountLimit(): void
    {
        $xlsx = $this->tmpDir.'/manycells.xlsx';
        $sheetXml = $this->xmlHead()
            .'<worksheet xmlns="'.self::NS_MAIN.'"><sheetData><row r="1">'
            .'<c r="A1" t="n"><v>1</v></c><c r="B1" t="n"><v>2</v></c><c r="C1" t="n"><v>3</v></c>'
            .'</row></sheetData></worksheet>';
        $this->addMinimalParts($xlsx, $sheetXml);

        $security = new Security;
        $exception = Assert::throws(RuntimeException::class, static fn () => Import::make($xlsx, $security)
            ->setLimits(1048576, 16384, 2)
            ->getSheetData(0));
        Assert::stringContains('单元格数量超过上限', $exception->getMessage());
    }

    /**
     * 导出时非法 XML 控制字符被清洗、超长文本被截断，保证生成文件合法
     */
    public function testExportSanitizesControlCharsAndLongText(): void
    {
        $xlsx = $this->tmpDir.'/sanitize_value.xlsx';
        $long = str_repeat('长', 40000);
        Export::make()->sheet('V', [
            ["line1\x01\x02line2", $long],
        ])->save($xlsx);

        // 所有 XML 部件必须能被解析（控制字符若残留会导致 loadXML 失败）
        $zip = new ZipArchive;
        Assert::true($zip->open($xlsx) === true);
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if (str_ends_with($name, '.xml') || str_ends_with($name, '.rels')) {
                $dom = new \DOMDocument;
                Assert::true($dom->loadXML($zip->getFromIndex($i)), "XML 部件非法：{$name}");
            }
        }
        $zip->close();

        $data = Import::read($xlsx);
        Assert::same('line1line2', $data['V']['rows'][0][0]);
        Assert::same(32767, mb_strlen($data['V']['rows'][0][1], 'UTF-8'));
    }

    /**
     * 导出文件名清洗：路径分隔符、控制字符与引号不得进入 HTTP 头
     */
    public function testExportFileNameSanitized(): void
    {
        $xlsx = $this->tmpDir.'/sanitized.xlsx';
        Export::make()
            ->setFileName("../../evil\r\nInjection:\"name.xlsx")
            ->sheet('S', [['a']])
            ->save($xlsx);

        $zip = new ZipArchive;
        Assert::true($zip->open($xlsx) === true);
        $zip->close();
        Assert::true(is_file($xlsx));
    }

    /**
     * NAN / INF 被降级为错误值，不生成损坏的 xlsx
     */
    public function testNonFiniteNumbersHandled(): void
    {
        $xlsx = $this->tmpDir.'/numbers.xlsx';
        Export::make()->sheet('N', [[NAN, INF, -INF, 1.5]])->save($xlsx);

        $zip = new ZipArchive;
        Assert::true($zip->open($xlsx) === true);
        $xml = $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        Assert::stringContains('#NUM!', (string) $xml);
    }

    /**
     * 缺陷回归：同名工作表（已达 31 字符上限）不得死循环，后缀必须递增且不超长
     */
    public function testDuplicateSheetNamesTerminate(): void
    {
        $name = str_repeat('A', 31);
        $xlsx = $this->tmpDir.'/duplicate_names.xlsx';
        Export::make()
            ->addSheet($name, [['x']])
            ->addSheet($name, [['y']])
            ->addSheet($name, [['z']])
            ->save($xlsx);

        $zip = new ZipArchive;
        Assert::true($zip->open($xlsx) === true);
        $xml = (string) $zip->getFromName('xl/workbook.xml');
        $zip->close();
        preg_match_all('/name="([^"]+)"/', $xml, $matches);
        $names = array_values(array_filter($matches[1] ?? [], static fn (string $n): bool => $n !== ''));
        Assert::count(3, $names);
        Assert::same($name, $names[0]);
        Assert::same(mb_substr($name, 0, 29).'_2', $names[1]);
        Assert::same(mb_substr($name, 0, 29).'_3', $names[2]);
        foreach ($names as $item) {
            Assert::true(mb_strlen($item, 'UTF-8') <= 31, "工作表名超长：{$item}");
        }
    }

    /**
     * 缺陷回归：稀疏远坐标（少量单元格但坐标极远）必须被网格面积上限拒绝，不得 OOM
     */
    public function testSparseFarCoordinateRejected(): void
    {
        $xlsx = $this->tmpDir.'/sparse_far.xlsx';
        $sheetXml = $this->xmlHead()
            .'<worksheet xmlns="'.self::NS_MAIN.'"><sheetData>'
            .'<row r="1"><c r="A1" t="inlineStr"><is><t>a</t></is></c></row>'
            .'<row r="500001"><c r="XFD500001" t="inlineStr"><is><t>b</t></is></c></row>'
            .'</sheetData></worksheet>';
        $this->addMinimalParts($xlsx, $sheetXml);

        $peakBefore = memory_get_peak_usage(true);
        $exception = Assert::throws(RuntimeException::class, static fn () => Import::read($xlsx, ['include_image_data' => false]));
        Assert::stringContains('网格元素上限', $exception->getMessage());
        // 拒绝过程不应分配巨量内存（宽松阈值，仅用于识别数量级异常）
        Assert::true(memory_get_peak_usage(true) - $peakBefore < 32 * 1024 * 1024, '拒绝稀疏坐标时内存增长异常');
    }

    /**
     * 缺陷回归：导出的 autoFilter 必须排在 mergeCells 之前（CT_Worksheet schema 顺序）
     */
    public function testExportElementOrder(): void
    {
        $xlsx = $this->tmpDir.'/element_order.xlsx';
        Export::make()->sheet('S', [['a', 'b'], ['c', 'd']], [
            'merge' => ['A1:B1'],
            'autofilter' => 'A1:B2',
        ])->save($xlsx);

        $zip = new ZipArchive;
        Assert::true($zip->open($xlsx) === true);
        $xml = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        $autoFilterPos = strpos($xml, '<autoFilter');
        $mergePos = strpos($xml, '<mergeCells');
        Assert::true($autoFilterPos !== false && $mergePos !== false, '缺少 autoFilter 或 mergeCells');
        Assert::true($autoFilterPos < $mergePos, 'autoFilter 必须位于 mergeCells 之前');
    }

    /**
     * PHP 8.6 兼容：文件路径含 NUL 字节时抛出 InvalidArgumentException，而非依赖底层函数抛 ValueError
     */
    public function testNulBytePathRejected(): void
    {
        $exception = Assert::throws(InvalidArgumentException::class, static fn () => Import::make("/tmp/bad\0name.xlsx"));
        Assert::stringContains('NUL', $exception->getMessage());

        $security = new Security;
        $exception = Assert::throws(InvalidArgumentException::class, static fn () => $security->open("/tmp/bad\0name.xlsx"));
        Assert::stringContains('NUL', $exception->getMessage());
    }

    /**
     * 导出日期序列号必须按墙上时钟计算，不受 DateTime 对象时区影响
     *
     * 回归缺陷：旧实现用 getTimestamp()（UTC 瞬时时间），东八区 2026-01-02 00:00
     * 会导出成 46023.6667（即 2026-01-01 16:00），少 8 小时。
     */
    public function testExportDateSerialIgnoresTimezone(): void
    {
        $path = $this->tmpDir.'/tz.xlsx';
        Export::make()->addSheet('T', [
            [new DateTimeImmutable('2026-01-02 00:00:00', new DateTimeZone('Asia/Shanghai'))],
            [new DateTimeImmutable('2026-01-02 00:00:00', new DateTimeZone('UTC'))],
            [new DateTimeImmutable('2026-01-02 00:00:00', new DateTimeZone('America/New_York'))],
        ])->save($path);

        $zip = new ZipArchive;
        Assert::true($zip->open($path) === true);
        $xml = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        // 三个不同时区的「2026-01-02 00:00」必须导出为同一个序列号 46024
        preg_match_all('/<c r="A\d+"[^>]*><v>([\d.]+)<\/v><\/c>/', $xml, $matches);
        Assert::count(3, $matches[1]);
        foreach ($matches[1] as $serial) {
            Assert::same('46024', rtrim(rtrim($serial, '0'), '.'));
        }
    }

    /**
     * 导入日期序列号必须按墙上时钟还原，不受运行环境默认时区影响
     *
     * 回归缺陷：旧实现使用 date_default_timezone_get() 格式化，在东八区环境下
     * 读回 2026-01-02 10:30:00 会多出 8 小时变成 18:30:00。
     */
    public function testImportDateIgnoresDefaultTimezone(): void
    {
        $path = $this->tmpDir.'/tz_roundtrip.xlsx';
        Export::make()->addSheet('T', [
            [new DateTimeImmutable('2026-01-02 10:30:00')],
        ])->save($path);

        $originalTimezone = date_default_timezone_get();
        try {
            date_default_timezone_set('Asia/Shanghai');
            $data = Import::read($path, ['date_format' => 'Y-m-d H:i:s', 'include_image_data' => false]);
            Assert::same('2026-01-02 10:30:00', $data['T']['rows'][0][0]);
        } finally {
            date_default_timezone_set($originalTimezone);
        }
    }

    /**
     * 导出浮点数必须完整保留精度，不受 ini precision(14) 截断
     */
    public function testExportFloatPrecision(): void
    {
        $path = $this->tmpDir.'/float.xlsx';
        Export::make()->addSheet('T', [[0.12345678901234566]])->save($path);

        $zip = new ZipArchive;
        Assert::true($zip->open($path) === true);
        $xml = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        // 完整有效数字必须出现在 XML 中（旧实现会截断成 0.12345678901235）
        Assert::stringContains('0.12345678901234566', $xml);
    }

    /**
     * 富文本中的拼音/注音标注（<rPh>/<t>）不得混入单元格正文
     */
    public function testRichTextPhoneticNotPolluting(): void
    {
        $path = $this->tmpDir.'/rph.xlsx';
        $main = self::NS_MAIN;
        $shared = self::XML_HEAD.'<sst xmlns="'.$main.'">'
            .'<si><r><t>汉</t></r><rPh sb="0" eb="1"><t>han</t></rPh><r><t>字</t></r></si>'
            .'</sst>';
        $sheet = self::XML_HEAD
            .'<worksheet xmlns="'.$main.'"><sheetData><row r="1">'
            .'<c r="A1" t="s"><v>0</v></c>'
            .'<c r="B1" t="inlineStr"><is><r><t>内</t></r><rPh><t>nei</t></rPh><r><t>联</t></r></is></c>'
            .'</row></sheetData></worksheet>';
        $this->addMinimalParts($path, $sheet, ['xl/sharedStrings.xml' => $shared]);

        $row = Import::make($path)->getSheetData(0)['rows'][0];
        Assert::same('汉字', $row[0]);
        Assert::same('内联', $row[1]);
    }

    /**
     * 导入大整数不得经 float 中转丢失精度（2^53 以上）
     */
    public function testLargeIntegerPrecision(): void
    {
        $path = $this->tmpDir.'/bigint.xlsx';
        $main = self::NS_MAIN;
        $sheet = self::XML_HEAD.'<worksheet xmlns="'.$main.'"><sheetData><row r="1">'
            .'<c r="A1" t="n"><v>9007199254740993</v></c>'
            .'<c r="B1" t="n"><v>-9007199254740993</v></c>'
            .'</row></sheetData></worksheet>';
        $this->addMinimalParts($path, $sheet);

        $row = Import::make($path)->getSheetData(0)['rows'][0];
        Assert::same(9007199254740993, $row[0]);
        Assert::same(-9007199254740993, $row[1]);
    }

    /**
     * 导出保存路径含 NUL 字节必须抛明确异常（PHP 8.6 ValueError 一致性）
     */
    public function testExportSaveNulPathRejected(): void
    {
        $export = Export::make()->addSheet('S', [['a']]);
        $exception = Assert::throws(InvalidArgumentException::class, static fn () => $export->save("/tmp/bad\0name.xlsx"));
        Assert::stringContains('NUL', $exception->getMessage());
    }

    /**
     * 图片落盘文件名的危险扩展名必须被改为安全扩展名
     */
    public function testSafeFileNameRejectsDangerousExtension(): void
    {
        $security = new Security;
        Assert::same('x.bin', $security->safeFileName('x.php'));
        Assert::same('shell.bin', $security->safeFileName('shell.PHTML'));
        Assert::same('photo.jpg', $security->safeFileName('photo.jpg'));
    }

    /* ------------------------------------------------------------------------
     * 样本构造
     * ---------------------------------------------------------------------- */

    /**
     * 覆盖已存在的 zip 条目内容
     */
    private function overwriteEntry(string $path, string $name, string $content): void
    {
        $zip = new ZipArchive;
        Assert::true($zip->open($path) === true);
        $zip->addFromString($name, $content);
        $zip->close();
    }

    /**
     * 构造最小 xlsx，可附加额外条目
     *
     * @param  array<string,string>|null  $extra  额外包内条目
     */
    private function addMinimalParts(string $path, ?string $sheetXml = null, array $extra = []): void
    {
        $head = self::XML_HEAD;
        $main = self::NS_MAIN;
        $rel = self::NS_REL;
        $pkg = self::NS_PKG_REL;

        $zip = new ZipArchive;
        Assert::true($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true);
        $zip->addFromString('[Content_Types].xml', $head
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'</Types>');
        $zip->addFromString('_rels/.rels', $head
            .'<Relationships xmlns="'.$pkg.'">'
            .'<Relationship Id="rId1" Type="'.$rel.'/officeDocument" Target="xl/workbook.xml"/>'
            .'</Relationships>');
        $zip->addFromString('xl/workbook.xml', $head
            .'<workbook xmlns="'.$main.'" xmlns:r="'.$rel.'">'
            .'<sheets><sheet name="Sheet1" sheetId="1" r:id="rId1"/></sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', $head
            .'<Relationships xmlns="'.$pkg.'">'
            .'<Relationship Id="rId1" Type="'.$rel.'/worksheet" Target="worksheets/sheet1.xml"/>'
            .'</Relationships>');
        $zip->addFromString('xl/worksheets/sheet1.xml', $sheetXml ?? $head
            .'<worksheet xmlns="'.$main.'"><sheetData/></worksheet>');
        foreach ($extra as $name => $content) {
            if ($zip->locateName($name) !== false) {
                $zip->deleteName($name);
            }
            $zip->addFromString($name, $content);
        }
        $zip->close();
    }

    /**
     * 构造 Microsoft 365「置于单元格中」富值图片样本（严格按真实 OOXML 链路）
     *
     * 单元格 A1 为 t="e" 的 #VALUE!，vm="1"；经 metadata → richValue → richValueRel → media。
     */
    private function addRichValueSample(string $path): void
    {
        $head = self::XML_HEAD;
        $main = self::NS_MAIN;
        $rel = self::NS_REL;
        $pkg = self::NS_PKG_REL;
        $rich = 'http://schemas.microsoft.com/office/spreadsheetml/2017/richdata';
        $richRel = 'http://schemas.microsoft.com/office/spreadsheetml/2022/richvaluerel';

        // workbook rels 必须携带富数据部件的 Type（尾段用于定位），这是真实文件的做法
        $workbookRels = $head
            .'<Relationships xmlns="'.$pkg.'">'
            .'<Relationship Id="rId1" Type="'.$rel.'/worksheet" Target="worksheets/sheet1.xml"/>'
            .'<Relationship Id="rId2" Type="'.$rel.'/sheetMetadata" Target="metadata.xml"/>'
            .'<Relationship Id="rId3" Type="'.$rel.'/rdRichValue" Target="richData/rdRichValue.xml"/>'
            .'<Relationship Id="rId4" Type="'.$rel.'/rdRichValueStructure" Target="richData/rdRichValueStructure.xml"/>'
            .'<Relationship Id="rId5" Type="'.$rel.'/richValueRel" Target="richData/richValueRel.xml"/>'
            .'</Relationships>';

        $sheetXml = $head
            .'<worksheet xmlns="'.$main.'" xmlns:r="'.$rel.'"><sheetData>'
            .'<row r="1"><c r="A1" t="e" vm="1"><v>#VALUE!</v></c></row>'
            .'</sheetData></worksheet>';

        // XLRICHVALUE 是第 2 个 metadataType，故 rc/@t="2"
        $metadata = $head
            .'<metadata xmlns="'.$main.'" xmlns:xlrd="'.$rich.'">'
            .'<metadataTypes count="2">'
            .'<metadataType name="XLDAPR"/><metadataType name="XLRICHVALUE"/>'
            .'</metadataTypes>'
            .'<futureMetadata name="XLRICHVALUE" count="1">'
            .'<bk><extLst><ext><xlrd:rvb i="0"/></ext></extLst></bk>'
            .'</futureMetadata>'
            .'<valueMetadata count="1"><bk><rc t="2" v="0"/></bk></valueMetadata>'
            .'</metadata>';

        // rv s="0" 指向结构 0（_localImage），字段 0 为 LocalImageIdentifier=0
        $rdRichValue = $head
            .'<rvData xmlns="'.$rich.'">'
            .'<rv s="0"><v>0</v><v>1</v><v>示例图片</v></rv>'
            .'</rvData>';
        $rdRichValueStructure = $head
            .'<rvStructures xmlns="'.$rich.'">'
            .'<s t="_localImage">'
            .'<k n="_rvRel:LocalImageIdentifier" t="i"/>'
            .'<k n="CalcOrigin" t="i"/>'
            .'<k n="Text" t="s"/>'
            .'</s></rvStructures>';

        // richValueRel 的第 0 个 rel 指向 rId9 → media/image1.png
        $richValueRel = $head
            .'<richValueRels xmlns="'.$richRel.'" xmlns:r="'.$rel.'">'
            .'<rel r:id="rId9"/>'
            .'</richValueRels>';
        $richValueRelRels = $head
            .'<Relationships xmlns="'.$pkg.'">'
            .'<Relationship Id="rId9" Type="'.$rel.'/image" Target="../media/image1.png"/>'
            .'</Relationships>';

        $zip = new ZipArchive;
        Assert::true($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true);
        $zip->addFromString('[Content_Types].xml', $head
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'</Types>');
        $zip->addFromString('_rels/.rels', $head
            .'<Relationships xmlns="'.$pkg.'">'
            .'<Relationship Id="rId1" Type="'.$rel.'/officeDocument" Target="xl/workbook.xml"/>'
            .'</Relationships>');
        $zip->addFromString('xl/workbook.xml', $head
            .'<workbook xmlns="'.$main.'" xmlns:r="'.$rel.'">'
            .'<sheets><sheet name="Sheet1" sheetId="1" r:id="rId1"/></sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', $workbookRels);
        $zip->addFromString('xl/worksheets/sheet1.xml', $sheetXml);
        $zip->addFromString('xl/metadata.xml', $metadata);
        $zip->addFromString('xl/richData/rdRichValue.xml', $rdRichValue);
        $zip->addFromString('xl/richData/rdRichValueStructure.xml', $rdRichValueStructure);
        $zip->addFromString('xl/richData/richValueRel.xml', $richValueRel);
        $zip->addFromString('xl/richData/_rels/richValueRel.xml.rels', $richValueRelRels);
        $zip->addFromString('xl/media/image1.png', $this->pngBytes());
        $zip->close();
    }

    /**
     * 构造带 WPS 内嵌图片的样本，媒体内容可注入伪装数据
     */
    private function addWpsSample(string $path, string $mediaContent): void
    {
        $head = self::XML_HEAD;
        $main = self::NS_MAIN;
        $rel = self::NS_REL;
        $pkg = self::NS_PKG_REL;

        $zip = new ZipArchive;
        Assert::true($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true);
        $zip->addFromString('[Content_Types].xml', $head
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'</Types>');
        $zip->addFromString('_rels/.rels', $head
            .'<Relationships xmlns="'.$pkg.'">'
            .'<Relationship Id="rId1" Type="'.$rel.'/officeDocument" Target="xl/workbook.xml"/>'
            .'</Relationships>');
        $zip->addFromString('xl/workbook.xml', $head
            .'<workbook xmlns="'.$main.'" xmlns:r="'.$rel.'">'
            .'<sheets><sheet name="图片表" sheetId="1" r:id="rId1"/></sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', $head
            .'<Relationships xmlns="'.$pkg.'">'
            .'<Relationship Id="rId1" Type="'.$rel.'/worksheet" Target="worksheets/sheet1.xml"/>'
            .'</Relationships>');
        $zip->addFromString('xl/sharedStrings.xml', $head
            .'<sst xmlns="'.$main.'" count="1" uniqueCount="1">'
            .'<si><t>=_xlfn.DISPIMG("ID_FAKE001",1)</t></si></sst>');
        $zip->addFromString('xl/worksheets/sheet1.xml', $head
            .'<worksheet xmlns="'.$main.'"><sheetData>'
            .'<row r="1"><c r="A1" t="s"><v>0</v></c></row>'
            .'</sheetData></worksheet>');
        $zip->addFromString('xl/cellimages.xml', $head
            .'<etc:cellImages xmlns:etc="http://www.wps.cn/officeDocument/2013/etCustomData"'
            .' xmlns:xdr="http://schemas.openxmlformats.org/drawingml/2006/spreadsheetDrawing"'
            .' xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:r="'.$rel.'">'
            .'<etc:cellImage><xdr:pic><xdr:nvPicPr><xdr:cNvPr name="ID_FAKE001" id="2"/></xdr:nvPicPr>'
            .'<xdr:blipFill><a:blip r:embed="rId1"/></xdr:blipFill></xdr:pic></etc:cellImage></etc:cellImages>');
        $zip->addFromString('xl/_rels/cellimages.xml.rels', $head
            .'<Relationships xmlns="'.$pkg.'">'
            .'<Relationship Id="rId1" Type="'.$rel.'/image" Target="media/image1.png"/>'
            .'</Relationships>');
        $zip->addFromString('xl/media/image1.png', $mediaContent);
        $zip->close();
    }

    /**
     * 合法外部链接条目默认放行：Import 不解析 externalLinks，不应误伤正常文件
     */
    public function testExternalLinksAllowedByDefault(): void
    {
        $xlsx = $this->tmpDir.'/with_external_link.xlsx';
        $this->addMinimalParts($xlsx, null, [
            'xl/externalLinks/externalLink1.xml' => $this->xmlHead()
                .'<externalLink xmlns="'.self::NS_MAIN.'"><externalBook/></externalLink>',
        ]);

        $data = Import::read($xlsx, ['include_image_data' => false]);
        Assert::count(1, $data);
    }

    /**
     * 严格模式仍可拒绝外部链接
     */
    public function testExternalLinksRejectedInStrictMode(): void
    {
        $xlsx = $this->tmpDir.'/with_external_link_strict.xlsx';
        $this->addMinimalParts($xlsx, null, [
            'xl/externalLinks/externalLink1.xml' => $this->xmlHead()
                .'<externalLink xmlns="'.self::NS_MAIN.'"><externalBook/></externalLink>',
        ]);

        $exception = Assert::throws(RuntimeException::class, static fn () => Import::read(
            $xlsx,
            ['security' => ['reject_external_links' => true], 'include_image_data' => false]
        ));
        Assert::stringContains('外部链接', $exception->getMessage());
    }

    /**
     * 1x1 透明 PNG 字节
     */
    private function pngBytes(): string
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8DwHwAFAAH/q842iQAAAABJRU5ErkJggg==', true);
        Assert::true(is_string($png));

        return $png;
    }

    private function xmlHead(): string
    {
        return self::XML_HEAD;
    }
}
