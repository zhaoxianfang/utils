<?php

declare(strict_types=1);

namespace zxf\Utils\Tests\Unit;

use RuntimeException;
use ZipArchive;
use zxf\Utils\Files\File;
use zxf\Utils\Office\Word\Exception\InvalidFormatException;
use zxf\Utils\Office\Word\Exception\LimitExceededException;
use zxf\Utils\Office\Word\Exception\SecurityViolationException;
use zxf\Utils\Office\Word\Exception\WriteException;
use zxf\Utils\Office\Word\Export;
use zxf\Utils\Office\Word\Import;
use zxf\Utils\Office\Word\Security;
use zxf\Utils\Office\Word\Style;
use zxf\Utils\Office\Word\Utils;
use zxf\Utils\Office\Word\Word;
use zxf\Utils\Tests\Assert;
use zxf\Utils\Tests\TestCase;

/**
 * Word / WPS / Office 文档读写工具类测试
 *
 * 覆盖：导出→导入闭环、表格合并（gridSpan/vMerge）、图片（Drawing 双通道）、
 * 段落与字符样式、列表编号、页眉页脚与页码域、目录域、厂商识别、
 * 元数据低内存读取、安全拦截（XXE/宏/伪装/NUL）、上限保护、门面 API。
 */
class WordTest extends TestCase
{
    /** @var string 临时目录 */
    private string $tmpDir;

    /** @var string 测试图片路径 */
    private string $imagePath;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir().'/zxf_word_test_'.bin2hex(random_bytes(4));
        mkdir($this->tmpDir, 0755, true);
        // 生成 120x80 PNG 测试图
        $image = imagecreatetruecolor(120, 80);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, 46, 116, 181));
        imagepng($image, $this->tmpDir.'/logo.png');
        // PHP 8.0+ 起 imagedestroy 为空操作、8.5 起弃用，直接依赖 GC 释放
        $this->imagePath = $this->tmpDir.'/logo.png';
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tmpDir)) {
            File::safeDeleteDirectory($this->tmpDir);
        }
    }

    /**
     * 完整文档导出→导入闭环：标题/段落/图片/列表/表格/引用/分页/目录/页眉页脚
     */
    public function testExportImportRoundTrip(): void
    {
        $path = $this->tmpDir.'/roundtrip.docx';
        $export = new Export();
        $export->setProperties(['title' => '闭环测试', 'creator' => 'zxf'])
            ->setPage('A4', 'portrait', ['top' => '2.5cm', 'bottom' => '2.5cm', 'left' => '3cm', 'right' => '3cm'])
            ->setHeader(['text' => '页眉文字'])
            ->setFooter(['page_number' => 'X/Y'])
            ->addHeading('一级标题', 1)
            ->addHeading('二级标题', 2)
            ->addParagraph([
                ['text' => '红粗', 'bold' => true, 'color' => 'FF0000'],
                ['text' => '普通文本。', 'size' => 14],
                ['type' => 'link', 'text' => '链接', 'url' => 'https://example.com'],
            ], ['align' => 'center', 'line_multiple' => 1.5])
            ->addImage($this->imagePath, ['width' => '4cm', 'align' => 'center', 'alt' => 'logo'])
            ->addList(['苹果', '香蕉'], ['ordered' => false])
            ->addTable([['姓名', '数学'], ['张三', '99']], ['header' => true])
            ->addQuote('引用文字')
            ->addPageBreak()
            ->addToc();
        $export->save($path);

        Assert::true(is_file($path));
        $data = Import::read($path, ['binary' => true]);

        Assert::same('闭环测试', $data['title']);
        Assert::contains($data['vendor'], ['office', 'wps', 'unknown']);
        Assert::true(count($data['paragraphs']) >= 6);
        Assert::count(1, $data['tables']);
        Assert::same('姓名', $data['tables'][0]['rows'][0][0]['text']);
        Assert::same('99', $data['tables'][0]['rows'][1][1]['text']);
        Assert::true($data['tables'][0]['header']);
        Assert::count(1, $data['images']);
        Assert::true(($data['images'][0]['width_px'] ?? 0) > 0);
        Assert::stringContains('example.com', (string) $data['hyperlinks'][0]['url']);
        Assert::count(2, $data['headings']);
        Assert::same(1, $data['headings'][0]['level']);
        Assert::same('A4', $data['page']['size']);
        Assert::true(! empty($data['headers']));
        Assert::true(! empty($data['footers']));
        Assert::stringContains('页眉文字', (string) $data['headers'][0]['text']);
        Assert::stringContains('红粗', $data['text']);
        Assert::stringContains('苹果', $data['text']);
        Assert::stringContains('引用文字', $data['text']);
        Assert::true(($data['stats']['paragraphs'] ?? 0) >= 6);
    }

    /**
     * 表格合并单元格：横向 gridSpan + 纵向 vMerge 还原
     */
    public function testTableMergeRoundTrip(): void
    {
        $path = $this->tmpDir.'/merge.docx';
        Export::write($path, [[
            'type' => 'table',
            'rows' => [
                [['text' => '跨列标题', 'colspan' => 2], '子列'],
                [['text' => '跨行', 'rowspan' => 2], '甲', '乙'],
                ['丙', '丁'],
            ],
            'header' => false,
        ]]);
        $data = Import::read($path, ['images' => false]);
        $rows = $data['tables'][0]['rows'];

        Assert::same('跨列标题', $rows[0][0]['text']);
        Assert::same(2, $rows[0][0]['colspan'] ?? 0);
        Assert::same('子列', $rows[0][1]['text']);
        Assert::same('跨行', $rows[1][0]['text']);
        Assert::same(2, $rows[1][0]['rowspan'] ?? 0);
        // vMerge continue 不输出单元格：第三行首列为「丙」
        Assert::same('丙', $rows[2][0]['text']);
        Assert::same('丁', $rows[2][1]['text']);
    }

    /**
     * 图片：二进制随行、SHA-256 去重、落盘、锚点浮动模式
     */
    public function testImageFeatures(): void
    {
        $path = $this->tmpDir.'/img.docx';
        Export::write($path, [
            ['type' => 'image', 'path' => $this->imagePath, 'width' => '3cm'],
            ['type' => 'image', 'path' => $this->imagePath, 'height' => '20pt', 'mode' => 'anchor', 'offset_x' => '1cm', 'offset_y' => '2cm'],
        ]);
        $data = Import::read($path, ['images' => true, 'binary' => true]);
        Assert::count(2, $data['images']);
        Assert::same('png', $data['images'][0]['format'] ?? '');
        Assert::same('inline', $data['images'][0]['mode']);
        Assert::same('anchor', $data['images'][1]['mode']);
        Assert::true(strlen((string) ($data['images'][0]['binary'] ?? '')) > 50);

        // SHA-256 去重：同一图片两次引用只有一个 media 部件
        $zip = new ZipArchive;
        $zip->open($path);
        $mediaCount = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            if (str_starts_with((string) $zip->statIndex($i)['name'], 'word/media/')) {
                $mediaCount++;
            }
        }
        $zip->close();
        Assert::same(1, $mediaCount);

        // 落盘
        $saveDir = $this->tmpDir.'/out_images';
        $data2 = Import::read($path, ['images' => true, 'save_images' => $saveDir]);
        $saved = 0;
        foreach ($data2['images'] as $image) {
            if (! empty($image['saved_path']) && is_file($image['saved_path'])) {
                $saved++;
            }
        }
        Assert::same(2, $saved);
    }

    /**
     * 段落与字符样式往返：字号/颜色/粗斜/对齐/行距/缩进/高亮/上下标
     */
    public function testStyleRoundTrip(): void
    {
        $path = $this->tmpDir.'/style.docx';
        Export::write($path, [[
            'type' => 'paragraph',
            'runs' => [
                ['text' => '大字红', 'size' => 22, 'color' => 'C00000', 'bold' => true, 'italic' => true],
                ['text' => '上标', 'vert_align' => 'superscript'],
                ['text' => '高亮', 'highlight' => 'yellow'],
                ['text' => '删除线', 'strike' => true],
            ],
            'align' => 'right',
            'line_multiple' => 2,
            'space_before' => '6pt',
            'space_after' => '3pt',
            'indent_left' => '1cm',
            'indent_first' => '2em',
        ]]);
        $data = Import::read($path, ['images' => false]);
        $paragraph = $data['paragraphs'][0];

        Assert::same('right', $paragraph['style']['align'] ?? '');
        Assert::equals(2.0, (float) ($paragraph['style']['line_multiple'] ?? 0));
        Assert::true(($paragraph['style']['space_before'] ?? 0) >= 5.9 && ($paragraph['style']['space_before'] ?? 0) <= 6.1);
        Assert::true(($paragraph['style']['space_after'] ?? 0) >= 2.9 && ($paragraph['style']['space_after'] ?? 0) <= 3.1);
        Assert::true(($paragraph['style']['indent_left'] ?? 0) > 0);
        // 2em 首行缩进应还原为 firstLineChars=200 → 2.0 字符
        Assert::true(abs((float) ($paragraph['style']['indent_first_chars'] ?? 0) - 2.0) < 0.01);
        $run = $paragraph['runs'][0];
        Assert::equals(22.0, (float) ($run['font_size'] ?? 0));
        Assert::same('C00000', strtoupper((string) ($run['color'] ?? '')));
        Assert::true((bool) ($run['bold'] ?? false));
        Assert::true((bool) ($run['italic'] ?? false));
        Assert::same('superscript', $paragraph['runs'][1]['vert_align'] ?? '');
        Assert::same('yellow', $paragraph['runs'][2]['highlight'] ?? '');
        Assert::true((bool) ($paragraph['runs'][3]['strike'] ?? false));
    }

    /**
     * 列表编号与目录域：numId 还原 + settings 中 updateFields schema 位
     */
    public function testListAndToc(): void
    {
        $path = $this->tmpDir.'/list.docx';
        Export::write($path, [
            ['type' => 'list', 'items' => ['有序一', '有序二'], 'ordered' => true],
            ['type' => 'list', 'items' => ['无序一', '无序二'], 'ordered' => false],
            ['type' => 'toc'],
        ]);
        $data = Import::read($path, ['images' => false]);
        $numbered = 0;
        foreach ($data['paragraphs'] as $paragraph) {
            if (! empty($paragraph['style']['numbering'])) {
                $numbered++;
            }
        }
        Assert::same(4, $numbered);

        $zip = new ZipArchive;
        $zip->open($path);
        $settings = (string) $zip->getFromName('word/settings.xml');
        $numbering = (string) $zip->getFromName('word/numbering.xml');
        $zip->close();
        // 块式 toc 也要触发 updateFields（打开时刷新域）
        Assert::stringContains('<w:updateFields', $settings);
        Assert::true(strpos($settings, 'characterSpacingControl') < strpos($settings, 'updateFields'));
        Assert::true(strpos($settings, 'updateFields') < strpos($settings, '<w:compat>'));
        Assert::stringContains('abstractNum', $numbering);
    }

    /**
     * 页码域与书签：PAGE/NUMPAGES 域结构 + 书签往返
     */
    public function testFieldsAndBookmarks(): void
    {
        $path = $this->tmpDir.'/field.docx';
        $export = new Export();
        $export->setFooter(['page_number' => 'X/Y'])
            ->addParagraph('正文段落')
            ->addBookmark('锚点一')
            ->addParagraph('书签之后的段落');
        $export->save($path);

        $zip = new ZipArchive;
        $zip->open($path);
        $footerPart = '';
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->statIndex($i)['name'];
            if (preg_match('#word/footer\d+\.xml$#', $name) === 1) {
                $footerPart .= (string) $zip->getFromName($name);
            }
        }
        $docXml = (string) $zip->getFromName('word/document.xml');
        $zip->close();
        Assert::stringContains('PAGE', $footerPart);
        Assert::stringContains('NUMPAGES', $footerPart);
        Assert::stringContains('fldChar', $footerPart);
        Assert::stringContains('bookmarkStart', $docXml);

        $data = Import::read($path, ['images' => false]);
        Assert::count(1, $data['bookmarks']);
        Assert::same('锚点一', $data['bookmarks'][0]['name']);
    }

    /**
     * 分栏、横版、纸张预设
     */
    public function testPageLayout(): void
    {
        $path = $this->tmpDir.'/layout.docx';
        $export = new Export();
        $export->setPage('Letter', 'landscape', [], 2, 425)
            ->addParagraph('双栏横版内容')
            ->save($path);
        $data = Import::read($path, ['images' => false]);
        Assert::same('Letter', $data['page']['size']);
        Assert::same('landscape', $data['page']['orientation']);
        Assert::same(2, $data['page']['columns']);

        $zip = new ZipArchive;
        $zip->open($path);
        $docXml = (string) $zip->getFromName('word/document.xml');
        $zip->close();
        Assert::stringContains('w:cols w:num="2"', $docXml);
    }

    /**
     * 厂商识别：docProps/app.xml Application 字段
     */
    public function testVendorDetection(): void
    {
        // 重写 app.xml 模拟 WPS 生成
        $path = $this->tmpDir.'/wps.docx';
        Export::write($path, [['type' => 'paragraph', 'runs' => [['text' => 'x']]]]);
        $zip = new ZipArchive;
        $zip->open($path);
        for ($i = 0; $i < $zip->numFiles; $i++) {
            if ($zip->statIndex($i)['name'] === 'docProps/app.xml') {
                $zip->deleteIndex($i);
                break;
            }
        }
        $zip->addFromString('docProps/app.xml', self::xmlHead()
            .'<Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/extended-properties">'
            .'<Application>WPS Office_12.1.0.15990</Application></Properties>');
        $zip->close();

        Assert::same('wps', Word::vendor($path));
        $officePath = $this->tmpDir.'/office.docx';
        Export::write($officePath, [['type' => 'paragraph', 'runs' => [['text' => 'x']]]]);
        Assert::same('office', Word::vendor($officePath));
    }

    /**
     * 元数据低内存读取
     */
    public function testMetaLowMemory(): void
    {
        $path = $this->tmpDir.'/meta.docx';
        Export::write($path, [
            ['type' => 'heading', 'text' => '标题', 'level' => 1],
            ['type' => 'image', 'path' => $this->imagePath, 'width' => '2cm'],
            ['type' => 'table', 'rows' => [['a', 'b'], ['c', 'd']]],
        ], ['properties' => ['title' => '元数据文档']]);
        $meta = Word::meta($path);
        Assert::same('元数据文档', $meta['title']);
        Assert::same(1, $meta['counts']['tables']);
        Assert::same(1, $meta['counts']['drawings']);
        Assert::same(1, count($meta['parts']['media']));
        Assert::same('A4', $meta['page']['size']);
    }

    /**
     * 安全：非 ZIP / 缺 document.xml / 宏部件 / NUL 路径
     */
    public function testSecurityRejects(): void
    {
        $plain = $this->tmpDir.'/plain.docx';
        file_put_contents($plain, 'not a zip at all');
        Assert::throws(InvalidFormatException::class, static fn () => Import::read($plain));

        $noDoc = $this->tmpDir.'/nodoc.docx';
        $zip = new ZipArchive;
        $zip->open($noDoc, ZipArchive::CREATE);
        $zip->addFromString('[Content_Types].xml', '<Types/>');
        $zip->close();
        Assert::throws(InvalidFormatException::class, static fn () => Import::read($noDoc));

        $macro = $this->tmpDir.'/macro.docx';
        Export::write($macro, [['type' => 'paragraph', 'runs' => [['text' => 'x']]]]);
        $zip = new ZipArchive;
        $zip->open($macro);
        $zip->addFromString('word/vbaProject.bin', 'fake macro');
        $zip->close();
        Assert::throws(RuntimeException::class, static fn () => Import::read($macro));

        Assert::throws(\InvalidArgumentException::class, static fn () => (new Security())->open("/tmp/evil\x00.docx"));
        Assert::throws(\InvalidArgumentException::class, static function (): void {
            (new Export())->addParagraph('x')->save("/tmp/evil\x00.docx");
        });
    }

    /**
     * 安全：XXE 外部实体不展开（拒绝或原样剥离均视为拦截成功）
     */
    public function testXxeBlocked(): void
    {
        $path = $this->tmpDir.'/xxe.docx';
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE);
        $zip->addFromString('[Content_Types].xml', '<Types/>');
        $zip->addFromString('_rels/.rels', '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"/>');
        $zip->addFromString('word/document.xml', '<?xml version="1.0"?>'
            .'<!DOCTYPE w:document [ <!ENTITY xxe SYSTEM "file:///etc/passwd"> ]>'
            .'<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>'
            .'<w:p><w:r><w:t>&xxe;</w:t></w:r></w:p></w:body></w:document>');
        $zip->close();
        try {
            $data = Import::read($path, ['images' => false]);
            Assert::stringNotContains('root:', $data['text']);
        } catch (RuntimeException) {
            Assert::true(true);
        }
    }

    /**
     * 上限保护：max_chars / max_blocks
     */
    public function testLimits(): void
    {
        $path = $this->tmpDir.'/long.docx';
        Export::write($path, [['type' => 'paragraph', 'runs' => [['text' => str_repeat('长', 5000)]]]]);
        Assert::throws(LimitExceededException::class, static fn () => Import::read($path, ['max_chars' => 100, 'images' => false]));

        $export = new Export();
        $export->setLimits(3);
        Assert::throws(LimitExceededException::class, static function () use ($export): void {
            for ($i = 0; $i < 10; $i++) {
                $export->addParagraph("段落 $i");
            }
        });
    }

    /**
     * XML 注入防护：特殊字符往返一致且文档可解
     */
    public function testSpecialCharsSafety(): void
    {
        $evil = '<script>alert("x&y\'<v>")</script> 中文 & "引号"';
        $path = $this->tmpDir.'/evil.docx';
        Export::write($path, [
            ['type' => 'paragraph', 'runs' => [['text' => $evil]]],
            ['type' => 'table', 'rows' => [[$evil, 'a']]],
        ], ['properties' => ['title' => $evil]]);
        $data = Import::read($path, ['images' => false]);
        Assert::stringContains($evil, $data['text']);
        Assert::same($evil, $data['title']);
    }

    /**
     * 空文档与空块容错
     */
    public function testEmptyDocument(): void
    {
        $path = $this->tmpDir.'/empty.docx';
        $bytes = Export::write($path, []);
        Assert::true($bytes > 1000);
        $data = Import::read($path, ['images' => false]);
        Assert::same('', $data['text']);

        Export::write($this->tmpDir.'/blank.docx', [
            ['type' => 'paragraph', 'runs' => []],
            ['type' => 'table', 'rows' => []],
            ['type' => 'list', 'items' => []],
        ]);
        Assert::true(is_file($this->tmpDir.'/blank.docx'));
    }

    /**
     * 非法输入应报错（未知块类型 / 缺失图片数据）
     */
    public function testInvalidInputThrows(): void
    {
        // 渲染在 binary() 阶段进行，addBlock 只校验 type 存在
        Assert::throws(\InvalidArgumentException::class, static fn () => Export::binaryFromArray([['type' => 'bogus']]));
        Assert::throws(\InvalidArgumentException::class, static fn () => Export::binaryFromArray([['text' => '缺少type']]));
        // 不存在的图片文件属 IO 错误（WriteException），非法/缺失图片数据属参数错误（InvalidArgumentException）
        Assert::throws(WriteException::class, static fn () => Export::binaryFromArray([
            ['type' => 'image', 'path' => '/nonexistent/image.png'],
        ]));
        Assert::throws(\InvalidArgumentException::class, static fn () => Export::binaryFromArray([
            ['type' => 'image'],
        ]));
    }

    /**
     * 门面 API：write/binary/text/tables/meta/response/canRead
     */
    public function testFacade(): void
    {
        $blocks = [
            ['type' => 'heading', 'text' => '纪要', 'level' => 1],
            ['type' => 'paragraph', 'runs' => [['text' => '收入 '], ['text' => '1234', 'bold' => true]]],
            ['type' => 'table', 'rows' => [['项目', '金额'], ['收入', '1234']]],
        ];
        $path = Word::write($this->tmpDir.'/facade.docx', $blocks, ['properties' => ['title' => '纪要']]);
        Assert::true(is_file($path));
        Assert::same('纪要', Word::meta($path)['title']);
        Assert::stringContains('收入', Word::text($path));
        $tables = Word::tables($path, true);
        Assert::count(1, $tables);
        Assert::true(Word::canRead($path));
        Assert::false(Word::canRead($this->tmpDir.'/facade.docx.php'));
        Assert::true(strlen(Word::binary($blocks)) > 1000);
        $response = Word::response('纪要.docx', $blocks);
        Assert::same('纪要.docx', $response->fileName());
        $headers = $response->headers();
        Assert::stringContains('attachment', $headers['Content-Disposition']);
        Assert::stringContains('wordprocessingml', $headers['Content-Type']);
    }

    /**
     * 单位换算与工具函数契约
     */
    public function testUtils(): void
    {
        Assert::same(20, Utils::pointsToTwips(1));
        Assert::same(11906, Utils::resolvePageSize('A4')[0]);
        Assert::same(914400, Utils::inchToEmu(1));
        Assert::same(9525 * 96, Utils::pxToEmu(96));
        Assert::same('FF0000', Utils::normalizeColor('#f00'));
        Assert::null(Utils::normalizeColor('octopus'));
        Assert::null(Utils::lengthToEmu('5光年'));
        Assert::null(Utils::lengthToEmu('abc'));
        Assert::same(Utils::EMU_PER_CM, Utils::lengthToEmu('1cm'));
        Assert::same(20, Utils::lengthToTwips('1pt'));
        Assert::same(1440, Utils::lengthToTwips('1in'));
        Assert::null(Utils::lengthToTwips('1parsec'));
    }

    /**
     * Style 层输出顺序合规（pPr/rPr 遵循 CT_PPr / CT_RPr）
     */
    public function testStyleXmlOrder(): void
    {
        $pPr = Style::paragraphProperties([
            'align' => 'center', 'line_multiple' => 1.5, 'space_before' => 6, 'indent_first' => 240,
            'style' => 'Heading1', 'outline_level' => 0, 'keep_with_next' => true,
        ]);
        $order = ['pStyle', 'keepNext', 'spacing', 'ind', 'jc'];
        $previous = -1;
        foreach ($order as $tag) {
            $position = strpos($pPr, "<w:$tag");
            if ($position === false) {
                continue;
            }
            Assert::true($position > $previous, "pPr 元素顺序错误：$tag");
            $previous = $position;
        }
        Assert::stringContains('<w:outlineLvl', $pPr);
        Assert::true(strpos($pPr, '<w:jc') < strpos($pPr, '<w:outlineLvl'));

        $rPr = Style::runProperties(['bold' => true, 'italic' => true, 'color' => 'FF0000', 'size' => 14, 'underline' => 'single']);
        Assert::true(strpos($rPr, '<w:b/>') !== false && strpos($rPr, '<w:i/>') !== false);
        Assert::true(strpos($rPr, '<w:b/>') < strpos($rPr, '<w:i/>'));
        Assert::true(strpos($rPr, '<w:color') < strpos($rPr, '<w:sz '));
        Assert::true(strpos($rPr, '<w:sz ') < strpos($rPr, '<w:u '));
    }

    /**
     * 大文档性能护栏（1000 段 + 40 表，低内存快速完成）
     */
    public function testPerformanceGuardrail(): void
    {
        $export = new Export();
        $t0 = microtime(true);
        for ($i = 0; $i < 1000; $i++) {
            if ($i % 25 === 0) {
                $export->addTable([['A', 'B'], ['1', '2']], ['header' => true]);
            } else {
                $export->addParagraph([['text' => "段落 $i"]]);
            }
        }
        $binary = $export->binary();
        $buildMs = (int) ((microtime(true) - $t0) * 1000);
        Assert::true(strlen($binary) > 5000);
        Assert::true($buildMs < 5000, "构建耗时 {$buildMs}ms 超出预期");

        $path = $this->tmpDir.'/perf.docx';
        file_put_contents($path, $binary);
        $t1 = microtime(true);
        $data = Import::read($path, ['images' => false]);
        $readMs = (int) ((microtime(true) - $t1) * 1000);
        Assert::true(count($data['paragraphs']) >= 960);
        Assert::true(count($data['tables']) >= 40);
        Assert::true($readMs < 10000, "读取耗时 {$readMs}ms 超出预期");
    }

    /**
     * 页眉部件内的图片与链接：按部件关系（headerN.xml.rels）端到端往返
     *
     * 回归点：页眉 rId1 与主文档 rId1 撞号导致图片被解析成 styles.xml 而误报安全违规。
     */
    public function testHeaderImageAndLinkRoundTrip(): void
    {
        $path = $this->tmpDir.'/header_media.docx';
        Export::write($path, [
            ['type' => 'paragraph', 'text' => '正文段落'],
        ], [
            'header' => [
                'runs' => [
                    ['text' => '标题 ', 'size' => 9],
                    ['type' => 'image', 'path' => $this->imagePath, 'width' => '2cm'],
                    ['type' => 'link', 'text' => '官网', 'url' => 'https://zxf.example.com'],
                ],
            ],
        ]);

        // 校验关系确实挂在页眉部件而非主文档
        $zip = new ZipArchive;
        Assert::true($zip->open($path) === true);
        $headerRels = (string) $zip->getFromName('word/_rels/header1.xml.rels');
        $zip->close();
        Assert::true(str_contains($headerRels, 'image1.png'));

        $data = Import::read($path, ['binary' => true]);
        Assert::true(! empty($data['headers']));
        $headerImages = $data['headers'][0]['images'] ?? [];
        Assert::count(1, $headerImages);
        Assert::same('word/header1.xml', $headerImages[0]['host_part'] ?? '');
        Assert::true(($headerImages[0]['width_px'] ?? 0) > 0);
        Assert::true(strlen((string) ($headerImages[0]['binary'] ?? '')) > 50, '页眉图片二进制应回读');
        $headerLinks = $data['headers'][0]['links'] ?? [];
        Assert::count(1, $headerLinks);
        Assert::stringContains('zxf.example.com', (string) ($headerLinks[0]['url'] ?? ''));
    }

    /**
     * run 内嵌图片：段落 runs 数组中 type=image 与文字混排，inline/anchor 双模式
     */
    public function testImageInsideRuns(): void
    {
        $path = $this->tmpDir.'/run_image.docx';
        Export::write($path, [
            ['type' => 'paragraph', 'runs' => [
                ['text' => '前文字 '],
                ['type' => 'image', 'path' => $this->imagePath, 'width' => '2cm'],
                ['text' => ' 后文字'],
            ]],
            ['type' => 'paragraph', 'runs' => [
                ['type' => 'image', 'path' => $this->imagePath, 'height' => '1cm', 'mode' => 'anchor'],
            ]],
        ]);
        $data = Import::read($path, ['images' => true]);
        Assert::count(2, $data['images']);
        Assert::same('inline', $data['images'][0]['mode']);
        Assert::same('anchor', $data['images'][1]['mode']);
        Assert::true(($data['images'][0]['width_px'] ?? 0) > 0);
        Assert::stringContains('前文字', $data['text']);
        Assert::stringContains('后文字', $data['text']);
    }

    /**
     * 页眉边框三态：默认下边框 / border=false 关闭 / border=[…] 自定义；页脚默认无边框
     */
    public function testHeaderBorderModes(): void
    {
        $build = function (array $header): string {
            $binary = Export::binaryFromArray([['type' => 'paragraph', 'text' => 'x']], ['header' => $header, 'footer' => ['text' => '页脚']]);
            $path = $this->tmpDir.'/border_'.bin2hex(random_bytes(4)).'.docx';
            file_put_contents($path, $binary);
            $zip = new ZipArchive;
            Assert::true($zip->open($path) === true);
            $xml = (string) $zip->getFromName('word/header1.xml');
            $zip->close();

            return $xml;
        };

        // 默认：含下边框
        Assert::true(str_contains($build(['text' => '甲']), '<w:bottom'));
        // border=false：关闭
        Assert::true(! str_contains($build(['text' => '甲', 'border' => false]), '<w:bottom'));
        // 自定义：虚线彩色
        $custom = $build(['text' => '甲', 'border' => ['bottom' => ['val' => 'dashed', 'size' => 8, 'color' => 'FF0000']]]);
        Assert::true(str_contains($custom, 'w:val="dashed"') && str_contains($custom, 'FF0000'));
        // 页脚默认无边框
        $binary = Export::binaryFromArray([['type' => 'paragraph', 'text' => 'x']], ['footer' => ['text' => '页脚']]);
        $footerPath = $this->tmpDir.'/footer_'.bin2hex(random_bytes(4)).'.docx';
        file_put_contents($footerPath, $binary);
        $zip = new ZipArchive;
        Assert::true($zip->open($footerPath) === true);
        $footerXml = (string) $zip->getFromName('word/footer1.xml');
        $zip->close();
        Assert::true(! str_contains($footerXml, '<w:bottom'));
    }

    /**
     * TOC 域必须包裹在段落内（裸 run 直挂 body 会被 Word 判损坏）
     */
    public function testTocFieldWrappedInParagraph(): void
    {
        $binary = Export::binaryFromArray([
            ['type' => 'heading', 'text' => '章节', 'level' => 1],
            ['type' => 'toc'],
        ]);
        $data = Import::read($this->writeTemp($binary), ['images' => false]);
        Assert::true(! empty($data['paragraphs']), 'TOC 应出现在段落结构中而非裸 run');
    }

    /**
     * 隐藏文字：vanish 导出 → 默认剔除 / include_hidden 包含 / runs 样式始终可见
     */
    public function testHiddenText(): void
    {
        $path = $this->tmpDir.'/hidden.docx';
        Export::write($path, [
            ['type' => 'paragraph', 'runs' => [
                ['text' => '可见'],
                ['text' => '秘密', 'vanish' => true],
                ['text' => '尾缀'],
            ]],
        ]);
        $zip = new ZipArchive;
        Assert::true($zip->open($path) === true);
        Assert::true(str_contains((string) $zip->getFromName('word/document.xml'), '<w:vanish/>'), '导出 XML 含 w:vanish 标记');
        $zip->close();
        $data = Import::read($path, ['images' => false]);
        Assert::true(! str_contains($data['text'], '秘密'));
        Assert::true(str_contains($data['text'], '可见'));
        $hidden = Import::read($path, ['images' => false, 'include_hidden' => true]);
        Assert::true(str_contains($hidden['text'], '秘密'));
    }

    /**
     * 简洁写法容错：text run 直接带 url 自动按超链接渲染（无需 type=image/link 标记）
     */
    public function testRunUrlShorthand(): void
    {
        $path = $this->tmpDir.'/shorthand_link.docx';
        Export::write($path, [
            ['type' => 'paragraph', 'runs' => [
                ['text' => '普通'],
                ['text' => '带链接', 'url' => 'https://example.com/page?a=1&b=2'],
            ]],
        ]);
        $data = Import::read($path, ['images' => false]);
        Assert::count(1, $data['hyperlinks']);
        Assert::same('https://example.com/page?a=1&b=2', $data['hyperlinks'][0]['url']);
    }

    /**
     * 宏文档选项贯通：默认拒绝，reject_macros=false 显式放行（仅解析不执行）
     */
    public function testMacroOptionPassthrough(): void
    {
        $clean = Export::binaryFromArray([['type' => 'paragraph', 'text' => '宏文档测试']]);
        $path = $this->tmpDir.'/macro.docx';
        file_put_contents($path, $clean);
        $zip = new ZipArchive;
        $zip->open($path);
        $zip->addFromString('word/vbaProject.bin', str_repeat('MA', 2048));
        $zip->close();

        Assert::throws(SecurityViolationException::class, function () use ($path) {
            Import::text($path);
        });

        $data = Import::read($path, ['reject_macros' => false, 'images' => false]);
        Assert::stringContains('宏文档测试', $data['text']);
    }

    /**
     * 把二进制写为临时文件并返回路径
     */
    private function writeTemp(string $binary): string
    {
        $path = $this->tmpDir.'/'.bin2hex(random_bytes(4)).'.docx';
        file_put_contents($path, $binary);

        return $path;
    }

    /**
     * 分页符与软回车区分：page_break 块回读为 \f，段内 \n 软回车保持 \n
     */
    public function testPageBreakVsSoftReturn(): void
    {
        $path = $this->tmpDir.'/breaks.docx';
        Export::write($path, [
            ['type' => 'paragraph', 'text' => "软回车前\n软回车后"],
            ['type' => 'page_break'],
            ['type' => 'paragraph', 'text' => '下一页'],
        ]);
        $data = Import::read($path, ['images' => false]);
        Assert::same(1, substr_count($data['text'], "\f"));
        Assert::true(str_contains($data['text'], "软回车前\n软回车后"));
    }

    /**
     * 多分节往返：分节符冻结页面设置，回读 page_sections 按文档顺序逐节核对
     */
    public function testMultipleSectionsRoundTrip(): void
    {
        $export = new Export();
        $export->setPage('A4')->setPageStart(1);
        $export->addHeading('第一章', 1);
        $export->addSectionBreak(['orientation' => 'landscape', 'columns' => 2, 'start_page' => 101, 'type' => 'continuous']);
        $export->addParagraph('横版双栏节');
        $export->addSectionBreak(['size' => 'A5']);
        $export->addParagraph('A5 节');
        $path = $this->tmpDir.'/sections.docx';
        $export->save($path);

        $data = Import::read($path, ['images' => false]);
        Assert::same(3, count($data['page_sections']));
        // 文档顺序：分节符1 → 分节符2 → body 末节（默认 A4）
        Assert::same('landscape', $data['page_sections'][0]['orientation']);
        Assert::same(2, $data['page_sections'][0]['columns']);
        Assert::same(101, $data['page_sections'][0]['start_page'] ?? null);
        Assert::same('continuous', $data['page_sections'][0]['section_type'] ?? '');
        Assert::same('A5', $data['page_sections'][1]['size']);
        Assert::same('A4', $data['page_sections'][2]['size']);
        // page 键保持首节语义（向后兼容）
        Assert::same('A4', $data['page']['size']);
        // 同一实例二次构建必须字节一致（分节快照冻结于块内，数据驱动幂等）
        Assert::same($export->binary(), $export->binary());
    }

    /**
     * 首页/奇偶页眉页脚：first 触发 titlePg、even 触发 settings.evenAndOddHeaders，
     * 回读 headers[].type 与 page_sections[].header_refs 部件映射
     */
    public function testHeaderFooterVariants(): void
    {
        $export = new Export();
        $export->setHeader('默认页眉');
        $export->setHeader('首页页眉', 'first');
        $export->setHeader('偶数页眉', 'even');
        $export->setFooter(['page_number' => true]);
        $export->addParagraph('正文');
        $binary = $export->binary();
        file_put_contents($this->tmpDir.'/variants.docx', $binary);

        $zip = new ZipArchive;
        $zip->open($this->tmpDir.'/variants.docx');
        $docXml = (string) $zip->getFromName('word/document.xml');
        $settingsXml = (string) $zip->getFromName('word/settings.xml');
        $zip->close();
        Assert::true(str_contains($docXml, '<w:titlePg/>'), '首页不同 titlePg');
        Assert::true(str_contains($docXml, 'headerReference w:type="first"'), 'first 引用');
        Assert::true(str_contains($docXml, 'headerReference w:type="even"'), 'even 引用');
        Assert::true(str_contains($settingsXml, '<w:evenAndOddHeaders/>'), '奇偶页设置');
        // evenAndOddHeaders 必须位于 defaultTabStop 后、characterSpacingControl 前（CT_Settings 序列）
        $posTab = strpos($settingsXml, '<w:defaultTabStop');
        $posEven = strpos($settingsXml, '<w:evenAndOddHeaders');
        $posChar = strpos($settingsXml, '<w:characterSpacingControl');
        Assert::true($posTab !== false && $posEven > $posTab && $posEven < $posChar, 'evenAndOddHeaders schema 位置');

        $data = Import::read($this->tmpDir.'/variants.docx', ['images' => false]);
        $headerTypes = array_column($data['headers'], 'type');
        Assert::same(['default', 'first', 'even'], $headerTypes);
        $firstRefs = $data['page_sections'][0]['header_refs'] ?? [];
        Assert::same('word/header2.xml', $firstRefs['first'] ?? '');
        Assert::true(! isset($data['page_sections'][0]['title_page']) || $data['page_sections'][0]['title_page'] === true);

        // 仅 default 页眉时不得出现 titlePg
        $plain = new Export();
        $plain->setHeader('普通页眉');
        $plain->addParagraph('x');
        Assert::true(! str_contains((string) $this->zipEntryText($plain->binary(), 'word/document.xml'), '<w:titlePg/>'), '无 first 则无 titlePg');
    }

    /**
     * 批注往返：addComment 独立锚点 + 段落内联 comment，回读顶层与段落级挂接
     */
    public function testCommentsRoundTrip(): void
    {
        $export = new Export();
        $export->addParagraph('被批注的段落', ['comment' => ['text' => "内联批注\n第二行", 'author' => '张三', 'initials' => 'Z']]);
        $export->addComment('独立批注', ['author' => '李四']);
        $path = $this->tmpDir.'/comments.docx';
        $export->save($path);

        $docXml = (string) $this->zipEntryText(file_get_contents($path), 'word/document.xml');
        Assert::same(2, substr_count($docXml, '<w:commentRangeStart'), '批注区间起标记 ×2');
        Assert::same(2, substr_count($docXml, '<w:commentReference'), '批注引用 ×2');
        $commentsXml = (string) $this->zipEntryText(file_get_contents($path), 'word/comments.xml');
        Assert::true(str_contains($commentsXml, 'w:author="张三"') && str_contains($commentsXml, '独立批注'), 'comments.xml 内容');
        Assert::true(str_contains($commentsXml, 'w:initials="Z"') && str_contains($commentsXml, '第二行'), 'initials 与多行段落');

        $data = Import::read($path, ['images' => false, 'comments' => true]);
        Assert::same(2, count($data['comments'] ?? []));
        Assert::same('张三', $data['comments'][0]['author'] ?? '');
        Assert::same("内联批注\n第二行", $data['comments'][0]['text'] ?? '');
        Assert::same('李四', $data['comments'][1]['author'] ?? '');
        Assert::same(1, count($data['paragraphs'][0]['comments'] ?? []));
        Assert::same(0, $data['paragraphs'][0]['comments'][0]['id']);

        // 默认不提取批注（低开销），但也不影响正文
        $plain = Import::read($path, ['images' => false]);
        Assert::true(! isset($plain['comments']), '默认无 comments 键');
        Assert::true(str_contains($plain['text'], '被批注的段落'));

        // 批注日期缺省必须为合法 ISO8601（Word 面板要求）
        Assert::true(preg_match('/w:date="\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z"/', $commentsXml) === 1, '批注日期 ISO8601');
    }

    /**
     * 分栏符：run 级 column_break 回读为 \v，且不与分页符 \f 混淆
     */
    public function testColumnBreakRoundTrip(): void
    {
        $path = $this->tmpDir.'/columns.docx';
        Export::write($path, [
            ['type' => 'paragraph', 'runs' => [
                ['text' => '左栏'],
                ['type' => 'column_break'],
                ['text' => '右栏'],
            ]],
        ], ['page' => ['columns' => 2]]);
        $data = Import::read($path, ['images' => false]);
        Assert::same(1, substr_count($data['text'], "\v"));
        Assert::same(0, substr_count($data['text'], "\f"));
        Assert::same(2, $data['page']['columns']);
    }

    /**
     * 文本框与结构化标签：txbxContent 文字并入段落、顶层 sdt 展开为内部元素
     */
    public function testTextBoxAndSdtExtraction(): void
    {
        $documentXml = self::xmlHead()
            .'<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"'
            .' xmlns:wp="http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing"'
            .' xmlns:wps="http://schemas.microsoft.com/office/word/2010/wordprocessingShape">'
            .'<w:body>'
            .'<w:p><w:r><w:t>框外文字</w:t></w:r></w:p>'
            .'<w:p><w:r><w:drawing><wp:anchor><wps:wsp><wps:txbx><w:txbxContent>'
            .'<w:p><w:r><w:t>文本框内容</w:t></w:r></w:p>'
            .'</w:txbxContent></wps:txbx></wps:wsp></wp:anchor></w:drawing></w:r></w:p>'
            .'<w:sdt><w:sdtPr/><w:sdtContent>'
            .'<w:p><w:r><w:t>控件内段落</w:t></w:r></w:p>'
            .'</w:sdtContent></w:sdt>'
            .'<w:sectPr><w:pgSz w:w="11906" w:h="16838"/></w:sectPr>'
            .'</w:body></w:document>';
        $contentTypes = self::xmlHead()
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
            .'</Types>';
        $rels = self::xmlHead()
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>'
            .'</Relationships>';
        $path = $this->tmpDir.'/textbox_sdt.docx';
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml', $contentTypes);
        $zip->addFromString('_rels/.rels', $rels);
        $zip->addFromString('word/document.xml', $documentXml);
        $zip->close();

        $data = Import::read($path, ['images' => false]);
        Assert::true(str_contains($data['text'], '文本框内容'), '文本框文字并入');
        Assert::true(str_contains($data['text'], '控件内段落'), 'sdt 内容展开');
        Assert::true(count($data['paragraphs']) >= 3, 'sdt 段落计入 paragraphs');
    }

    /**
     * base_style 贯通 styles.xml：自定义字体/字号必须写入 Normal 样式（历史缺陷回归）
     */
    public function testBaseStyleAppliedToStylesXml(): void
    {
        $export = new Export();
        $export->setBaseStyle(['font' => 'Arial', 'font_east_asia' => '仿宋', 'size' => 12]);
        $export->addParagraph('正文');
        $stylesXml = (string) $this->zipEntryText($export->binary(), 'word/styles.xml');
        Assert::true(str_contains($stylesXml, 'w:ascii="Arial"'), 'Normal 样式继承基础西文字体');
        Assert::true(str_contains($stylesXml, 'w:eastAsia="仿宋"'), 'Normal 样式继承基础中文字体');
        Assert::true(str_contains($stylesXml, '<w:sz w:val="24"/>'), 'Normal 样式字号 12pt=24 半磅');
    }

    /**
     * 读取 ZIP 部件文本（临时文件中转，ZipArchive 不支持 data://）
     */
    private function zipEntryText(string $binary, string $entry): ?string
    {
        $path = $this->tmpDir.'/zip_probe_'.substr(md5($entry), 0, 8).'.docx';
        file_put_contents($path, $binary);
        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            return null;
        }
        $text = $zip->getFromName($entry);
        $zip->close();

        return $text === false ? null : $text;
    }

    private static function xmlHead(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
    }
}
