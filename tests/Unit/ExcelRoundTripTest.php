<?php

declare(strict_types=1);

namespace zxf\Utils\Tests\Unit;

use DateTimeImmutable;
use InvalidArgumentException;
use RuntimeException;
use ZipArchive;
use zxf\Utils\Office\Excel\Export;
use zxf\Utils\Office\Excel\Import;
use zxf\Utils\Files\File;
use zxf\Utils\Tests\Assert;
use zxf\Utils\Tests\TestCase;

/**
 * Excel / WPS 读写工具类测试
 *
 * 覆盖：多工作表读写、合并单元格、数据类型（含日期）、
 * WPS DISPIMG 内嵌图片、Office drawing 锚点图片、图片落盘命名与自定义命名。
 */
class ExcelRoundTripTest extends TestCase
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
        $this->tmpDir = sys_get_temp_dir().'/zxf_excel_test_'.bin2hex(random_bytes(4));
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
     * 导出多 sheet + 合并单元格 + 日期，再用 Import 读回验证
     */
    public function testExportImportRoundTrip(): void
    {
        $xlsx = $this->tmpDir.'/roundtrip.xlsx';
        Export::make()
            ->addSheet('资产清单', [
                ['序号', '名称', '数量', '购入日期'],
                [1, '笔记本电脑', 12, new DateTimeImmutable('2026-01-02 03:04:05')],
                [2, '显示器', 8, null],
            ], ['merge' => ['A1:D1'], 'widths' => ['A' => 8, 'B' => 24], 'header' => true])
            ->addSheet('汇总', [
                ['项目', '值'],
                ['总数', 20],
            ])
            ->save($xlsx);

        Assert::true(is_file($xlsx));
        $data = Import::read($xlsx);
        Assert::count(2, $data);
        Assert::true(isset($data['资产清单'], $data['汇总']));

        $sheet = $data['资产清单'];
        Assert::same('资产清单', $sheet['name']);
        Assert::same(0, $sheet['index']);
        Assert::same('序号', $sheet['rows'][0][0]);
        Assert::same(1, $sheet['rows'][1][0]);
        Assert::same('笔记本电脑', $sheet['rows'][1][1]);
        Assert::same(12, $sheet['rows'][1][2]);
        Assert::same('2026-01-02 03:04:05', $sheet['rows'][1][3]);
        Assert::contains('A1:D1', $sheet['merges']);

        Assert::same(1, $data['汇总']['index']);
        Assert::same('总数', $data['汇总']['rows'][1][0]);
        Assert::same(20, $data['汇总']['rows'][1][1]);
    }

    /**
     * 特殊字符转义与公式注入防护（默认按文本写入）
     */
    public function testXmlEscapeAndFormulaSafety(): void
    {
        $xlsx = $this->tmpDir.'/escape.xlsx';
        $special = 'A&B <标签> "引号" \'单引号\'';
        Export::make()->sheet('特殊', [[$special, '=1+1']])->save($xlsx);

        $data = Import::read($xlsx);
        $sheet = $data['特殊'];
        Assert::same($special, $sheet['rows'][0][0]);
        Assert::same('=1+1', $sheet['rows'][0][1]);
    }

    /**
     * 显式开启公式写入时，单元格按公式处理
     */
    public function testFormulaOption(): void
    {
        $xlsx = $this->tmpDir.'/formula.xlsx';
        Export::make()->sheet('公式', [['=1+1']], ['formulas' => true])->save($xlsx);

        $zip = new ZipArchive;
        Assert::true($zip->open($xlsx) === true);
        $xml = $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        Assert::stringContains('<f>1+1</f>', (string) $xml);

        $sheet = Import::make($xlsx)->getSheetData(0);
        Assert::same('1+1', $sheet['formulas']['A1']);
    }

    /**
     * WPS 内嵌图片：DISPIMG → cellimages.xml → rels → media，落盘命名为 工作表_行_列
     */
    public function testReadWpsEmbeddedImage(): void
    {
        $xlsx = $this->tmpDir.'/wps.xlsx';
        $this->createWpsSample($xlsx);

        $reader = Import::make($xlsx)->setImageSavePath($this->imageDir);
        $sheet = $reader->getSheetData(0);

        Assert::same('标题', $sheet['rows'][0][0]);
        Assert::count(1, $sheet['images']);
        $image = $sheet['images'][0];
        Assert::same('wps', $image['source']);
        Assert::same('G4', $image['cell']);
        Assert::same(4, $image['row']);
        Assert::same(7, $image['col']);
        Assert::same('图片表_4_7.png', $image['filename']);
        Assert::same('image/png', $image['mime']);
        Assert::true(is_file($this->imageDir.'/图片表_4_7.png'));
        // 默认保留原始 DISPIMG 公式
        Assert::stringContains('DISPIMG', $sheet['rows'][3][6]);
        $reader->close();
    }

    /**
     * WPS 图片：替换为图片路径 + 不返回二进制 + 自定义命名
     */
    public function testImageOptions(): void
    {
        $xlsx = $this->tmpDir.'/wps_options.xlsx';
        $this->createWpsSample($xlsx, 'ID_CUSTOM001');

        $data = Import::read($xlsx, [
            'image_path' => $this->imageDir,
            'replace_image_value' => true,
            'include_image_data' => false,
            'image_namer' => static fn (string $sheet, int $row, int $col): string => "custom_{$row}_{$col}.png",
        ]);
        $sheet = reset($data);
        $image = $sheet['images'][0];

        Assert::same('custom_4_7.png', $image['filename']);
        Assert::false(isset($image['data']));
        Assert::same($this->imageDir.'/custom_4_7.png', $sheet['rows'][3][6]);
        Assert::true(is_file($this->imageDir.'/custom_4_7.png'));
    }

    /**
     * 标准 Office 浮动图片：drawing 锚点定位到单元格 B3
     */
    public function testReadOfficeDrawingImage(): void
    {
        $xlsx = $this->tmpDir.'/office.xlsx';
        $this->createOfficeSample($xlsx);

        $reader = Import::make($xlsx)->setImageSavePath($this->imageDir);
        $sheet = $reader->getSheetData('Sheet1');

        Assert::same('普通文本', $sheet['rows'][0][0]);
        Assert::count(1, $sheet['images']);
        $image = $sheet['images'][0];
        Assert::same('office', $image['source']);
        Assert::same('B3', $image['cell']);
        Assert::same(3, $image['row']);
        Assert::same(2, $image['col']);
        Assert::same('Sheet1_3_2.png', $image['filename']);
        Assert::true(is_file($this->imageDir.'/Sheet1_3_2.png'));
        $reader->close();
    }

    /**
     * 不设置保存路径时，仍能在内存中拿到图片二进制
     */
    public function testImageDataWithoutSaving(): void
    {
        $xlsx = $this->tmpDir.'/wps_memory.xlsx';
        $this->createWpsSample($xlsx);

        $sheet = Import::make($xlsx)->getSheetData(0);
        $image = $sheet['images'][0];
        Assert::true(isset($image['data']));
        Assert::stringContains("\x89PNG", $image['data']);
        Assert::false(isset($image['path']));
        Assert::false(is_dir($this->imageDir));
    }

    /**
     * 非 xlsx 文件应抛出明确异常
     */
    public function testUnsupportedFormatThrows(): void
    {
        $file = $this->tmpDir.'/broken.xlsx';
        file_put_contents($file, 'not a zip');
        Assert::throws(RuntimeException::class, static fn () => Import::make($file));

        Assert::throws(\InvalidArgumentException::class, fn () => Import::make($this->tmpDir.'/missing.xlsx'));
    }

    /**
     * 无工作表时导出应抛异常
     */
    public function testExportWithoutSheetThrows(): void
    {
        Assert::throws(RuntimeException::class, static fn () => Export::make()->output());
    }

    /* ------------------------------------------------------------------------
     * 测试样本构造
     * ---------------------------------------------------------------------- */

    /**
     * 构造带 WPS 单元格内嵌图片的 xlsx 样本
     */
    private function createWpsSample(string $path, string $imageId = 'ID_TEST0001'): void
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
            .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            .'<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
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
            .'<sst xmlns="'.$main.'" count="2" uniqueCount="2">'
            .'<si><t>标题</t></si>'
            .'<si><t>=_xlfn.DISPIMG("'.$imageId.'",1)</t></si>'
            .'</sst>');
        $zip->addFromString('xl/worksheets/sheet1.xml', $head
            .'<worksheet xmlns="'.$main.'"><sheetData>'
            .'<row r="1"><c r="A1" t="s"><v>0</v></c></row>'
            .'<row r="4"><c r="G4" t="s"><v>1</v></c></row>'
            .'</sheetData></worksheet>');
        $zip->addFromString('xl/cellimages.xml', $head
            .'<etc:cellImages xmlns:etc="http://www.wps.cn/officeDocument/2013/etCustomData"'
            .' xmlns:xdr="http://schemas.openxmlformats.org/drawingml/2006/spreadsheetDrawing"'
            .' xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main"'
            .' xmlns:r="'.$rel.'">'
            .'<etc:cellImage><xdr:pic>'
            .'<xdr:nvPicPr><xdr:cNvPr name="'.$imageId.'" id="2"/></xdr:nvPicPr>'
            .'<xdr:blipFill><a:blip r:embed="rId1"/></xdr:blipFill>'
            .'</xdr:pic></etc:cellImage></etc:cellImages>');
        $zip->addFromString('xl/_rels/cellimages.xml.rels', $head
            .'<Relationships xmlns="'.$pkg.'">'
            .'<Relationship Id="rId1" Type="'.$rel.'/image" Target="../media/image1.png"/>'
            .'</Relationships>');
        $zip->addFromString('xl/media/image1.png', $this->pngBytes());
        $zip->close();
    }

    /**
     * 构造带标准 Office drawing 图片的 xlsx 样本
     */
    private function createOfficeSample(string $path): void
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
        $zip->addFromString('xl/worksheets/sheet1.xml', $head
            .'<worksheet xmlns="'.$main.'" xmlns:r="'.$rel.'"><sheetData>'
            .'<row r="1"><c r="A1" t="inlineStr"><is><t>普通文本</t></is></c></row>'
            .'</sheetData><drawing r:id="rId1"/></worksheet>');
        $zip->addFromString('xl/worksheets/_rels/sheet1.xml.rels', $head
            .'<Relationships xmlns="'.$pkg.'">'
            .'<Relationship Id="rId1" Type="'.$rel.'/drawing" Target="../drawings/drawing1.xml"/>'
            .'</Relationships>');
        $zip->addFromString('xl/drawings/drawing1.xml', $head
            .'<xdr:wsDr xmlns:xdr="http://schemas.openxmlformats.org/drawingml/2006/spreadsheetDrawing"'
            .' xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:r="'.$rel.'">'
            .'<xdr:oneCellAnchor>'
            .'<xdr:from><xdr:col>1</xdr:col><xdr:colOff>0</xdr:colOff><xdr:row>2</xdr:row><xdr:rowOff>0</xdr:rowOff></xdr:from>'
            .'<xdr:pic><xdr:nvPicPr><xdr:cNvPr id="2" name="图片 1"/></xdr:nvPicPr>'
            .'<xdr:blipFill><a:blip r:embed="rId1"/></xdr:blipFill></xdr:pic>'
            .'<xdr:clientData/>'
            .'</xdr:oneCellAnchor></xdr:wsDr>');
        $zip->addFromString('xl/drawings/_rels/drawing1.xml.rels', $head
            .'<Relationships xmlns="'.$pkg.'">'
            .'<Relationship Id="rId1" Type="'.$rel.'/image" Target="../media/image1.png"/>'
            .'</Relationships>');
        $zip->addFromString('xl/media/image1.png', $this->pngBytes());
        $zip->close();
    }

    /**
     * save() 必须真实落盘：返回路径、文件存在且非空，并能被 Import 读回
     */
    public function testSaveWritesFileToDisk(): void
    {
        $target = $this->tmpDir.'/nested/report.xlsx';
        $returned = Export::make()
            ->addSheet('Sheet1', [['a', 'b'], [1, 2]])
            ->save($target);

        Assert::same($target, $returned);
        Assert::true(is_file($target), 'save() 后目标文件应真实存在');
        Assert::true(filesize($target) > 0, 'save() 后目标文件应非空');
        $data = Import::read($target, ['include_image_data' => false]);
        Assert::count(1, $data);
    }

    /**
     * output() 只返回二进制字符串，不落盘；调用方必须自行写入
     */
    public function testOutputReturnsBinaryWithoutWritingFile(): void
    {
        $binary = Export::make()
            ->addSheet('Sheet1', [['a', 'b'], [1, 2]])
            ->output();

        Assert::true(is_string($binary));
        Assert::true(str_starts_with($binary, 'PK'), 'xlsx 应为 zip 二进制');
        $written = $this->tmpDir.'/from_binary.xlsx';
        file_put_contents($written, $binary);
        Assert::true(is_file($written));
        Assert::same(filesize($written), strlen($binary));
    }

    /**
     * CLI 下 download() 必须落盘到当前工作目录，不能静默无文件无报错
     */
    public function testDownloadInCliWritesToCurrentDirectory(): void
    {
        if (PHP_SAPI !== 'cli') {
            return;
        }
        $original = getcwd();
        $target = $this->tmpDir.'/cli_download.xlsx';
        Assert::true(chdir($this->tmpDir));
        try {
            Export::make()
                ->addSheet('Sheet1', [['x', 'y'], [1, 2]])
                ->download('cli_download.xlsx');
            Assert::true(is_file($target), 'CLI 下 download() 应落盘到当前目录');
            Assert::true(filesize($target) > 0, 'CLI 落盘文件应非空');
            Assert::true(str_starts_with((string) file_get_contents($target), 'PK'));
        } finally {
            if ($original !== false) {
                chdir($original);
            }
        }
    }

    /**
     * 多工作表带图片导出：options.images / addImage / addImageData 三种入口，
     * 用 Import 读回验证锚点坐标、扩展名与图片字节完全一致
     */
    public function testExportImagesAcrossMultipleSheets(): void
    {
        $png = $this->pngBytes();
        $jpg = base64_decode(
            '/9j/4AAQSkZJRgABAQEAYABgAAD/2wBDAAgGBgcGBQgHBwcJCQgKDBQNDAsLDBkSEw8UHRofHh0a'
            .'HBwgJC4nICIsIxwcKDcpLDAxNDQ0Hyc5PTgyPC4zNDL/wAALCAABAAEBAREA/8QAFAABAAAAAAAAAAAA'
            .'AAAAAAAAAP/EABQQAQAAAAAAAAAAAAAAAAAAAAD/2gAIAQEAAD8AVN//2Q==',
            true
        );
        Assert::true(is_string($jpg));

        $imageFile = $this->tmpDir.'/logo.png';
        file_put_contents($imageFile, $png);

        $path = $this->tmpDir.'/多表带图片.xlsx';
        Export::make()
            ->addSheet('资产表', [
                ['编号', '名称'],
                [1, '标牌A'],
                [2, '标牌B'],
            ], [
                'images' => [
                    ['cell' => 'C2', 'data' => $png, 'width' => 40, 'height' => 30],
                    ['cell' => 'C3', 'data' => $jpg],
                ],
            ])
            ->addSheet('汇总表', [['合计', 2]])
            ->addImage('B4', $imageFile, 20, 15)
            ->save($path);

        Assert::true(is_file($path));
        $data = Import::read($path, ['include_image_data' => true]);
        Assert::same(count($data), 2);

        $assets = $data['资产表']['images'];
        Assert::same(count($assets), 2);
        Assert::same($assets[0]['cell'], 'C2');
        Assert::same($assets[0]['extension'], 'png');
        Assert::same($assets[0]['data'], $png);
        Assert::same($assets[1]['cell'], 'C3');
        Assert::same($assets[1]['extension'], 'jpg');
        Assert::same($assets[1]['data'], $jpg);

        $summary = $data['汇总表']['images'];
        Assert::same(count($summary), 1);
        Assert::same($summary[0]['cell'], 'B4');
        Assert::same($summary[0]['data'], $png);
    }

    /**
     * 图片导出安全校验：非法 magic / 非法坐标 / 不存在路径必须抛异常，不生成损坏文件
     */
    public function testExportImagesRejectsInvalidInput(): void
    {
        $png = $this->pngBytes();
        $path = $this->tmpDir.'/invalid.xlsx';

        Assert::throws(\InvalidArgumentException::class, static function () use ($png, $path): void {
            Export::make()->addSheet('S', [['a']], ['images' => [['cell' => 'A0', 'data' => $png]]])->save($path);
        });
        Assert::throws(RuntimeException::class, static function () use ($path): void {
            Export::make()->addSheet('S', [['a']], ['images' => [['cell' => 'B2', 'data' => 'not-an-image-binary']]])->save($path);
        });
        Assert::throws(RuntimeException::class, static function () use ($path): void {
            Export::make()->addSheet('S', [['a']], ['images' => [['cell' => 'B2', 'path' => $path.'.missing.png']]])->save($path);
        });
        Assert::false(is_file($path), '校验失败不应生成文件');
    }

    /**
     * 相同图片字节去重：多处引用只写入一个 xl/media 文件
     */
    public function testExportImagesDeduplicatesMedia(): void
    {
        $png = $this->pngBytes();
        $path = $this->tmpDir.'/去重.xlsx';
        Export::make()
            ->addSheet('S1', [['a']], ['images' => [
                ['cell' => 'B2', 'data' => $png],
                ['cell' => 'B3', 'data' => $png],
            ]])
            ->addSheet('S2', [['b']], ['images' => [
                ['cell' => 'C4', 'data' => $png],
            ]])
            ->save($path);

        $zip = new ZipArchive;
        Assert::true($zip->open($path) === true);
        $mediaCount = 0;
        for ($index = 0; $index < $zip->numFiles; $index++) {
            if (str_starts_with((string) $zip->getNameIndex($index), 'xl/media/')) {
                $mediaCount++;
            }
        }
        $zip->close();
        Assert::same($mediaCount, 1);
    }

    /**
     * WPS 单元格内嵌图片模式：跨工作表关系 ID 全局唯一，DISPIMG 可被 Import 原样读回
     */
    public function testExportWpsCellImageModeAcrossSheets(): void
    {
        $png = $this->pngBytes();
        $jpg = base64_decode(
            '/9j/4AAQSkZJRgABAQEAYABgAAD/2wBDAAgGBgcGBQgHBwcJCQgKDBQNDAsLDBkSEw8UHRofHh0a'
            .'HBwgJC4nICIsIxwcKDcpLDAxNDQ0Hyc5PTgyPC4zNDL/wAALCAABAAEBAREA/8QAFAABAAAAAAAAAAAA'
            .'AAAAAAAAAP/EABQQAQAAAAAAAAAAAAAAAAAAAAD/2gAIAQEAAD8AVN//2Q==',
            true
        );
        Assert::true(is_string($jpg));

        $path = $this->tmpDir.'/WPS单元格图片.xlsx';
        Export::make()
            ->setImageMode(Export::IMAGE_MODE_WPS)
            ->addSheet('表一', [['编号', '图片'], [1, null]], [
                'merge' => ['A1:B1'],
                'images' => [
                    ['cell' => 'B2', 'data' => $png],
                ],
            ])
            ->addSheet('表二', [['编号', '图片'], [2, null]], [
                'images' => [
                    ['cell' => 'B2', 'data' => $jpg],
                ],
            ])
            ->save($path);

        $zip = new ZipArchive;
        Assert::true($zip->open($path) === true);
        $cellImagesXml = (string) $zip->getFromName('xl/cellimages.xml');
        $relsXml = (string) $zip->getFromName('xl/_rels/cellimages.xml.rels');
        $workbookRels = (string) $zip->getFromName('xl/_rels/workbook.xml.rels');
        $contentTypes = (string) $zip->getFromName('[Content_Types].xml');
        $sheet1Xml = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
        $drawingPart = $zip->getFromName('xl/drawings/drawing1.xml');
        $zip->close();

        Assert::stringContains('etCustomData', $cellImagesXml);
        // WPS 私有工作簿关系不可缺失，否则 WPS 打开时将丢弃 cellimages.xml 导致内嵌图片全部不显示
        Assert::stringContains('http://www.wps.cn/officeDocument/2020/cellImage', $workbookRels);
        Assert::stringContains('Target="cellimages.xml"', $workbookRels);
        Assert::stringContains('/xl/cellimages.xml', $contentTypes);
        Assert::stringContains('application/vnd.wps-officedocument.cellimage+xml', $contentTypes);
        Assert::stringContains('descr="ID_', $cellImagesXml);
        Assert::stringContains('<a:off x="0" y="0"/>', $cellImagesXml);
        Assert::stringContains('_xlfn.DISPIMG', $sheet1Xml);
        Assert::false($drawingPart !== false);
        preg_match_all('/Id="(rId\d+)"/', $relsXml, $matches);
        Assert::count(2, $matches[1]);
        Assert::same(count(array_unique($matches[1])), 2);

        $data = Import::read($path, ['include_image_data' => true]);
        Assert::same(count($data), 2);
        Assert::same($data['表一']['merges'], ['A1:B1']);
        Assert::same(count($data['表一']['images']), 1);
        Assert::same($data['表一']['images'][0]['cell'], 'B2');
        Assert::same($data['表一']['images'][0]['source'], 'wps');
        Assert::same($data['表一']['images'][0]['data'], $png);
        Assert::same(count($data['表二']['images']), 1);
        Assert::same($data['表二']['images'][0]['cell'], 'B2');
        Assert::same($data['表二']['images'][0]['data'], $jpg);
    }

    /**
     * 非法的图片导出模式必须被拒绝
     */
    public function testExportImageModeRejectsInvalidValue(): void
    {
        Assert::throws(InvalidArgumentException::class, static function (): void {
            Export::make()->setImageMode('unknown');
        });
    }

    /**
     * 默认图片模式必须是 Microsoft 365 单元格内嵌图片（richValue），而非浮动 drawing
     */
    public function testDefaultImageModeIsExcelInCell(): void
    {
        $png = $this->pngBytes();
        $path = $this->tmpDir.'/默认单元格内嵌.xlsx';
        Export::saveAs($path, [
            '表' => [
                'rows' => [['名称', '图片'], ['测试', null]],
                'images' => ['B2' => ['data' => $png, 'alt' => '说明']],
            ],
        ]);

        $data = Import::read($path, ['include_image_data' => false]);
        Assert::count(1, $data['表']['images']);
        Assert::same('ms_richvalue', $data['表']['images'][0]['source']);
        Assert::same('B2', $data['表']['images'][0]['cell']);

        $zip = new ZipArchive;
        Assert::true($zip->open($path) === true);
        Assert::true($zip->locateName('xl/metadata.xml') !== false);
        Assert::true($zip->locateName('xl/richData/rdrichvalue.xml') !== false);
        Assert::true($zip->locateName('xl/richData/richValueRel.xml') !== false);
        Assert::true($zip->locateName('xl/drawings/drawing1.xml') === false);
        $zip->close();
    }

    /**
     * 高级表格特性必须能导出并被 Import 完整回读
     */
    public function testAdvancedFeaturesRoundTrip(): void
    {
        $path = $this->tmpDir.'/高级特性.xlsx';
        Export::make()->addSheet('资产', [
            ['编号', '名称', '日期', '金额', '状态'],
            [1, '甲', new DateTimeImmutable('2026-01-02 10:30:00'), 5999.99, '完成'],
        ], [
            'merge' => ['A1:E1'],
            'rowHeights' => [1 => 30, '2:2' => 60],
            'widths' => ['B:D' => 20],
            'header' => true,
            'styles' => ['A1:E1' => ['bold' => true, 'fill' => '4472C4', 'color' => 'FFFFFF']],
            'numberFormats' => ['D2:D2' => '#,##0.00'],
            'conditionalFormats' => [[
                'range' => 'D2:D2', 'type' => 'cellIs', 'operator' => 'greaterThan',
                'formula' => '5000', 'fill' => 'FFC7CE',
            ]],
            'dataValidations' => [['range' => 'E2:E2', 'type' => 'list', 'formula1' => '"完成,待审"']],
            'hyperlinks' => ['B2' => 'https://example.com/1'],
            'comments' => ['B2' => '审核说明'],
            'hiddenCols' => ['F'],
            'tabColor' => '2E75B6',
            'protect' => 'abc',
            'printTitleRows' => '1:1',
            'pageOrientation' => 'landscape',
            'fitToWidth' => 1,
        ])->save($path);

        $data = Import::read($path, ['include_styles' => true, 'include_image_data' => false]);
        $sheet = $data['资产'];
        Assert::same('2026-01-02 10:30:00', $sheet['rows'][1][2]);
        Assert::same(30.0, $sheet['row_heights'][1]);
        Assert::same(60.0, $sheet['row_heights'][2]);
        Assert::same(20.0, $sheet['col_widths']['C']);
        Assert::true(in_array('F', $sheet['hidden_cols'], true));
        Assert::true($sheet['cell_styles']['A1']['bold']);
        Assert::same('FF4472C4', $sheet['cell_styles']['A1']['fill']);
        Assert::same('#,##0.00', $sheet['cell_styles']['D2']['format']);
        Assert::same('D2:D2', $sheet['conditional_formats'][0]['range']);
        Assert::same('greaterThan', $sheet['conditional_formats'][0]['operator']);
        Assert::same('list', $sheet['validations'][0]['type']);
        Assert::same('https://example.com/1', $sheet['hyperlinks']['B2']);
        Assert::same('审核说明', $sheet['comments']['B2']);
        Assert::same('FF2E75B6', $sheet['tab_color']);
        Assert::true($sheet['protected']);
        Assert::same('CC1A', $sheet['protection_password']);
        Assert::same('landscape', $sheet['page_orientation']);
        Assert::same(1, $sheet['fit_to_width']);
        Assert::stringContains('$1:$1', $sheet['print_titles']);
    }

    /**
     * 一行式简洁接口：saveAs / binary / rows / sheetNames
     */
    public function testConciseApi(): void
    {
        $path = $this->tmpDir.'/简洁接口.xlsx';
        Export::saveAs($path, [
            '清单' => ['rows' => [['编号', '名称'], [1, '简洁']], 'merge' => ['A1:B1'], 'header' => true],
            '备注' => [['说明'], ['第二张表']],
        ]);
        Assert::same(['清单', '备注'], Import::sheetNames($path));
        Assert::same('简洁', Import::rows($path, '清单')[1][1]);

        $binary = Export::binary(['仅一表' => [['值'], [123]]]);
        Assert::stringContains('PK', substr($binary, 0, 2));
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
}
