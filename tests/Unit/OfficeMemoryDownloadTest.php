<?php

declare(strict_types=1);

namespace zxf\Utils\Tests\Unit;

use ZipArchive;
use zxf\Utils\Office\DownloadResponse;
use zxf\Utils\Office\Excel\Csv;
use zxf\Utils\Office\Excel\Excel;
use zxf\Utils\Office\Excel\Export as ExcelExport;
use zxf\Utils\Office\OfficeUtil;
use zxf\Utils\Office\Word\Export as WordExport;
use zxf\Utils\Office\Word\Word;
use zxf\Utils\Office\ZipWriter;
use zxf\Utils\Tests\Assert;
use zxf\Utils\Tests\TestCase;

/**
 * 零临时文件直出下载与纯内存 ZIP 打包回归测试
 *
 * 锁定两项核心约束：
 * 1. 导出期（binary / response / download、含图片尺寸探测）零服务器临时文件，且不依赖 ext-zip；
 * 2. ZipWriter 产出的 ZIP 可被 ZipArchive / Word / Excel / WPS 正常读取，条目与内容逐字节一致。
 */
class OfficeMemoryDownloadTest extends TestCase
{
    /** @var string 1×1 透明 PNG 二进制 */
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    /**
     * 采集系统临时目录中属于 Office 导出链路的历史文件清单
     *
     * @return array<int,string>
     */
    private function officeTempFiles(): array
    {
        $found = [];
        foreach (glob(sys_get_temp_dir().DIRECTORY_SEPARATOR.'*') ?: [] as $entry) {
            $name = basename($entry);
            if (str_starts_with($name, 'zxf_word_') || str_starts_with($name, 'zxf_xlsx_') || str_starts_with($name, 'zxf_word_img_')) {
                $found[] = $entry;
            }
        }
        sort($found);

        return $found;
    }

    /**
     * 把 ZIP 二进制写入测试专用临时文件并用 ZipArchive 读取指定部件
     *
     * @return array{0:list<string>,1:array<string,string>}
     */
    private function inspectZip(string $binary): array
    {
        $path = sys_get_temp_dir().'/office_zip_check_'.bin2hex(random_bytes(6)).'.zip';
        Assert::true(file_put_contents($path, $binary) !== false, '测试用 ZIP 写入成功');
        try {
            $zip = new ZipArchive;
            Assert::true($zip->open($path) === true, 'ZipWriter 产出的 ZIP 可被 ZipArchive 打开');
            $names = [];
            $parts = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string) $zip->getNameIndex($i);
                $names[] = $name;
                $content = $zip->getFromIndex($i);
                $parts[$name] = $content === false ? '' : $content;
            }
            $zip->close();

            return [$names, $parts];
        } finally {
            @unlink($path);
        }
    }

    /** ZipWriter：条目名、压缩/存储内容与 UTF-8 标志均正确 */
    public function testZipWriterRoundTrip(): void
    {
        $writer = new ZipWriter;
        $compressible = str_repeat('中文内容 Office OOXML ZipWriter 测试 ', 300);
        $incompressible = random_bytes(2048);
        $writer->add('[Content_Types].xml', $compressible);
        $writer->add('word/文档.xml', $incompressible);
        $writer->add('empty.bin', '');
        Assert::same(3, $writer->count(), '条目数量一致');
        Assert::same(['[Content_Types].xml', 'word/文档.xml', 'empty.bin'], $writer->names(), '条目名顺序一致');
        Assert::true($writer->size() > 0, '本地文件区非空');

        [$names, $parts] = $this->inspectZip($writer->archive());
        Assert::same(['[Content_Types].xml', 'word/文档.xml', 'empty.bin'], $names, 'ZIP 中央目录条目名一致');
        Assert::same($compressible, $parts['[Content_Types].xml'], '可压缩文本逐字节无损');
        Assert::same($incompressible, $parts['word/文档.xml'], '不可压缩二进制逐字节无损');
        Assert::same('', $parts['empty.bin'], '空部件正确写入');

        $writer->reset();
        Assert::same(0, $writer->count(), 'reset 后条目清空');
        $writer->add('a.txt', 'ok');
        [, $parts] = $this->inspectZip($writer->archive());
        Assert::same('ok', $parts['a.txt'], 'reset 后可复用');
    }

    /** ZipWriter：拒绝非法路径、重复名与越界条目 */
    public function testZipWriterRejectsInvalidEntries(): void
    {
        $writer = new ZipWriter;
        Assert::throws(\InvalidArgumentException::class, static fn () => $writer->add('../evil.xml', 'x'), '拒绝父目录穿越');
        Assert::throws(\InvalidArgumentException::class, static fn () => $writer->add('/abs.xml', 'x'), '拒绝绝对路径');
        Assert::throws(\InvalidArgumentException::class, static fn () => $writer->add("a\0b.xml", 'x'), '拒绝 NUL 字节');
        Assert::throws(\InvalidArgumentException::class, static fn () => $writer->add('a//b.xml', 'x'), '拒绝空路径段');
        $writer->add('doc.xml', 'a');
        Assert::throws(\InvalidArgumentException::class, static fn () => $writer->add('doc.xml', 'b'), '拒绝重复部件名');
    }

    /** Word：含图片/页眉页脚/水印/封面/表格的复杂文档纯内存生成，不写临时文件 */
    public function testWordComplexBinaryCreatesNoTempFile(): void
    {
        $before = $this->officeTempFiles();
        $binary = Word::binary([
            ['type' => 'heading', 'text' => '一、概览', 'level' => 1],
            ['type' => 'paragraph', 'text' => '图片尺寸由 OfficeUtil::imageSize() 纯内存解析。'],
            ['type' => 'image', 'data' => base64_decode(self::PNG, true), 'mode' => 'anchor'],
            ['type' => 'table', 'rows' => [['项目', '数值'], ['内存', '零落盘']]],
            ['type' => 'comment', 'text' => '纯内存批注', 'author' => '测试'],
        ], [
            'cover' => ['title' => '零临时文件报告', 'subtitle' => '内存直出'],
            'watermark' => ['text' => '机密'],
            'footer' => ['page_number' => 'X/Y'],
        ]);
        Assert::same($before, $this->officeTempFiles(), 'Word 复杂文档生成未新增任何临时文件');
        [, $parts] = $this->inspectZip($binary);
        Assert::stringContains('word/document.xml', implode("\n", array_map('strval', array_keys($parts))), '含主文档部件');
        Assert::stringContains('word/media/image1.png', implode("\n", array_map('strval', array_keys($parts))), '含内嵌图片');
        Assert::stringContains('word/comments.xml', implode("\n", array_map('strval', array_keys($parts))), '含批注部件');
    }

    /** Excel：含三种图片承载模式、附件、公式与样式的复杂表格纯内存生成，不写临时文件 */
    public function testExcelComplexBinaryCreatesNoTempFile(): void
    {
        $before = $this->officeTempFiles();
        foreach ([ExcelExport::IMAGE_MODE_WPS, ExcelExport::IMAGE_MODE_EXCEL, ExcelExport::IMAGE_MODE_DRAWING] as $mode) {
            $binary = Excel::binary([
                '销售' => [
                    'rows' => [['地区', '金额', '图片'], ['华东', 1280.5, null]],
                    'merge' => ['A1:C1'],
                    'formulas' => ['B3' => 'SUM(B2:B2)'],
                    'images' => ['C2' => ['data' => base64_decode(self::PNG, true), 'extension' => 'png']],
                ],
            ], ['image_mode' => $mode]);
            Assert::true(str_starts_with($binary, "PK\x03\x04"), 'xlsx 模式 '.$mode.' 生成合法 ZIP 头');
            [, $parts] = $this->inspectZip($binary);
            Assert::true(isset($parts['xl/workbook.xml']), 'xlsx 模式 '.$mode.' 含工作簿部件');
        }
        Assert::same($before, $this->officeTempFiles(), 'Excel 全部图片模式生成未新增任何临时文件');
    }

    /** Word/Excel/CSV 门面下载响应均为安全头且零临时文件 */
    public function testDownloadResponsesAndHeaders(): void
    {
        $before = $this->officeTempFiles();
        $word = Word::download('内存报告.docx', [['type' => 'paragraph', 'text' => '零临时文件']]);
        $excel = Excel::download('内存报表.xlsx', ['表' => [['列A', '列B'], [1, 2]]]);
        $csv = Excel::download('内存明细.csv', [['=1+1', '普通']]);
        Assert::same($before, $this->officeTempFiles(), '三种门面下载响应构建未新增临时文件');
        Assert::true($word instanceof DownloadResponse, 'Word 下载响应为 DownloadResponse 值对象');
        Assert::true($excel instanceof DownloadResponse, 'Excel 下载响应为 DownloadResponse 值对象');
        Assert::true($csv instanceof DownloadResponse, 'CSV 下载响应为 DownloadResponse 值对象');

        $headers = $word->headers();
        Assert::same(DownloadResponse::MIME_DOCX, $headers['Content-Type'], 'Word MIME 正确');
        Assert::same((string) strlen($word->body()), $headers['Content-Length'], 'Content-Length 与响应体一致');
        Assert::stringContains("filename*=UTF-8''", $headers['Content-Disposition'], '含 RFC 5987 UTF-8 文件名');
        Assert::same('no-store, no-cache, must-revalidate, max-age=0', $headers['Cache-Control'], '禁止缓存');
        Assert::same('nosniff', $headers['X-Content-Type-Options'], '禁止 MIME 嗅探');
        Assert::stringContains("'=1+1", $csv->body(), 'CSV 公式注入已被转义');
        Assert::same(DownloadResponse::MIME_CSV, $csv->headers()['Content-Type'], 'CSV MIME 正确');
        Assert::true(str_starts_with(Csv::binary([['a']]), "\xEF\xBB\xBF"), 'CSV 默认携带 UTF-8 BOM');
    }

    /** 静态直出方法downloadAs/responseFromArray 与 OOXML 限额同时有效 */
    public function testStaticDownloadHelpersAndLimits(): void
    {
        $before = $this->officeTempFiles();
        $response = WordExport::responseFromArray('直出.docx', [['type' => 'paragraph', 'text' => 'hi']]);
        Assert::true($response instanceof DownloadResponse, 'Word responseFromArray 返回值对象');
        Assert::true(str_starts_with($response->body(), "PK\x03\x04"), 'responseFromArray 产出合法 docx');
        Assert::same($before, $this->officeTempFiles(), '静态响应构建零临时文件');

        $limited = (new WordExport)->setLimits(0, 0, 100);
        Assert::throws(\zxf\Utils\Office\Word\Exception\LimitExceededException::class,
            static fn () => $limited->addBlock(['type' => 'paragraph', 'text' => 'hello'])->binary(),
            'max_bytes 上限仍生效');
    }

    /** 纯内存图片尺寸探测支持 PNG / JPEG / GIF / BMP / WEBP */
    public function testOfficeUtilImageSizeFromBinary(): void
    {
        Assert::same([1, 1], OfficeUtil::imageSize(base64_decode(self::PNG, true)), 'PNG 尺寸正确');
        Assert::same([12, 34], OfficeUtil::imageSize('GIF89a'.pack('vv', 12, 34).str_repeat("\0", 20)), 'GIF 尺寸正确');
        Assert::same([40, 50], OfficeUtil::imageSize('BM'.str_repeat("\0", 16).pack('VV', 40, 50).str_repeat("\0", 20)), 'BMP 尺寸正确');
        Assert::same([640, 480], OfficeUtil::imageSize(
            'RIFF'.pack('V', 40).'WEBPVP8X'.pack('V', 10).str_repeat("\0", 4)
            .chr(639 & 0xFF).chr((639 >> 8) & 0xFF).chr((639 >> 16) & 0xFF)
            .chr(479 & 0xFF).chr((479 >> 8) & 0xFF).chr((479 >> 16) & 0xFF).str_repeat("\0", 10)
        ), 'WEBP VP8X 尺寸正确');
        // 最小 JPEG SOF0 段
        $jpeg = "\xFF\xD8\xFF\xC0".pack('n', 11)."\x08".pack('nn', 100, 200)."\x03\x01\x11\x00\x02\x11\x01\x03\x11\x01\xFF\xD9";
        Assert::same([200, 100], OfficeUtil::imageSize($jpeg), 'JPEG SOF0 尺寸正确');
        Assert::null(OfficeUtil::imageSize('not-an-image-binary-data-xxxx'), '非法二进制返回 null');
    }

    /** utils 包内所有 docs 文件名必须为 ASCII，且文档内引用路径全部真实存在 */
    public function testDocsFilenamesAreAsciiAndLinksResolve(): void
    {
        $root = dirname(__DIR__, 2);
        $docDirs = [
            $root.'/src/Office/Word/docs',
            $root.'/src/Office/Excel/docs',
        ];
        $existing = [];
        foreach ($docDirs as $dir) {
            foreach (glob($dir.'/*.md') ?: [] as $file) {
                Assert::true(preg_match('/^[\x20-\x7E]+$/', basename($file)) === 1, '文档文件名为纯 ASCII：'.basename($file));
                $existing[$file] = true;
            }
        }
        Assert::count(22, $existing, 'Word 11 篇 / Excel 11 篇文档齐全');

        $markdownFiles = [$root.'/README.md', $root.'/src/Office/Word/README.md', $root.'/src/Office/Excel/README.md'];
        foreach ($docDirs as $dir) {
            foreach (glob($dir.'/*.md') ?: [] as $file) {
                $markdownFiles[] = $file;
            }
        }
        foreach ($markdownFiles as $file) {
            $content = (string) file_get_contents($file);
            preg_match_all('#\(([^)]*docs/[0-9A-Za-z._-]+\.md)\)#', $content, $matches);
            foreach ($matches[1] as $link) {
                $relative = $link;
                if (str_starts_with($relative, 'src/Office/')) {
                    $relative = $root.'/'.$relative;
                } elseif (str_starts_with($relative, 'docs/')) {
                    $relative = dirname($file).'/'.$relative;
                } else {
                    $relative = $root.'/src/Office/'.$relative;
                }
                Assert::true(isset($existing[$relative]), '文档链接有效：'.$link.'（位于 '.basename($file).'）');
            }
        }
    }
}
