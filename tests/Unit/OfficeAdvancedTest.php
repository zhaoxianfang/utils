<?php

declare(strict_types=1);

namespace zxf\Utils\Tests\Unit;

use ReflectionMethod;
use Throwable;
use ZipArchive;
use zxf\Utils\Office\Detector;
use zxf\Utils\Office\Excel\Csv;
use zxf\Utils\Office\Excel\Excel;
use zxf\Utils\Office\Excel\Exception\SecurityViolationException as ExcelSecurityViolation;
use zxf\Utils\Office\Excel\Import as ExcelImport;
use zxf\Utils\Office\Excel\Exception\WriteException as ExcelWriteException;
use zxf\Utils\Office\Excel\Export as ExcelExport;
use zxf\Utils\Office\Excel\Response as ExcelResponse;
use zxf\Utils\Office\FileGuard;
use zxf\Utils\Office\Word\Exception\SecurityViolationException as WordSecurityViolation;
use zxf\Utils\Office\Word\Export as WordExport;
use zxf\Utils\Office\Word\Import as WordImport;
use zxf\Utils\Office\Word\Response as WordResponse;
use zxf\Utils\Office\Word\Word;
use zxf\Utils\Tests\Assert;
use zxf\Utils\Tests\TestCase;

/**
 * Office 模块 2.2 增强测试：页码格式 / 水印 / 封面 / 便捷 API / 落盘文件守卫
 *
 * 覆盖面：
 * - Word v1.3：setPageNumberFormat（sectPr pgNumType w:fmt）、setWatermark
 *   （页眉 VML t136 水印）、setCover（封面页前置）、门面选项贯通、分节级
 *   number_format 覆盖与非法值拒绝；
 * - Excel v2.2：widths='auto'（整表/单列自适应列宽）、autofilter=true 自动
 *   区域、Excel::quick 一行式导出、Excel::pivot 分组聚合透视；
 * - FileGuard：系统关键目录写保护（Word/Excel save 与 Response::saveCli 全
 *   接入）、落盘 0444 可访问不可执行、上传目录 .htaccess 幂等加固、saveCli
 *   扩展名白名单。
 */
class OfficeAdvancedTest extends TestCase
{
    /** @var string 临时目录 */
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir().'/office_advanced_'.bin2hex(random_bytes(6));
        mkdir($this->tmpDir, 0755, true);
    }

    protected function tearDown(): void
    {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->tmpDir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $entry) {
            $entry->isDir() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
        }
        @rmdir($this->tmpDir);
    }

    /* ------------------------------------------------------------ Word 页码格式 */

    /**
     * pgNumType w:fmt 输出且与 start 组合、分节覆盖生效
     */
    public function testWordPageNumberFormat(): void
    {
        $binary = WordExport::binaryFromArray([
            ['type' => 'paragraph', 'text' => '前置部分'],
            ['type' => 'section_break', 'page' => [
                'size' => 'A4', 'orientation' => 'portrait',
                'margins' => ['top' => 720, 'right' => 1080, 'bottom' => 720, 'left' => 1080, 'header' => 425, 'footer' => 340, 'gutter' => 0],
                'columns' => 1, 'column_space' => 720,
                'start_page' => 1, 'number_format' => 'decimal', 'type' => 'nextPage',
            ]],
            ['type' => 'paragraph', 'text' => '正文部分'],
        ], ['page' => ['number_format' => 'upperRoman']]);

        $zip = new ZipArchive;
        $zip->open($this->writeTmp($binary, 'fmt.docx'));
        $document = (string) $zip->getFromName('word/document.xml');
        $zip->close();

        Assert::stringContains('w:fmt="upperRoman"', $document, '全局罗马页码写入 sectPr');
        Assert::stringContains('w:fmt="decimal"', $document, '分节级 decimal 覆盖生效');
        Assert::true(substr_count($document, '<w:pgNumType') === 2, '两节各输出一个 pgNumType');
    }

    /**
     * 非法页码格式拒绝、null 恢复默认
     */
    public function testWordPageNumberFormatValidation(): void
    {
        Assert::throws(
            \InvalidArgumentException::class,
            fn () => (new WordExport)->setPageNumberFormat('klingon'),
            '非法页码格式拒绝'
        );
        $export = new WordExport;
        $export->setPageNumberFormat('chineseCounting');
        $export->setPageNumberFormat(null);
        $binary = $export->addParagraph('基线')->binary();
        Assert::stringNotContains('w:fmt=', $binary, 'null 恢复默认后不再输出 fmt');
    }

    /* ------------------------------------------------------------ Word 水印 */

    /**
     * 水印注入 default 页眉：VML shapetype/shape/textpath 与转义、颜色、透明度
     */
    public function testWordWatermark(): void
    {
        $binary = WordExport::binaryFromArray(
            [['type' => 'paragraph', 'text' => '正文']],
            ['watermark' => ['text' => '机密 & <内部>', 'color' => 'C00000', 'opacity' => 0.45]]
        );
        $zip = new ZipArchive;
        $zip->open($this->writeTmp($binary, 'mark.docx'));
        $header = null;
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $name = (string) $zip->getNameIndex($index);
            if (preg_match('#^word/header\d+\.xml$#', $name) === 1) {
                $header = (string) $zip->getFromName($name);
                break;
            }
        }
        $zip->close();

        Assert::true($header !== null, '水印自动创建 default 页眉部件');
        Assert::stringContains('_x0000_t136', (string) $header, '页眉含水印 shapetype 定义');
        Assert::stringContains('PowerPlusWaterMarkObject', (string) $header, '含水印 shape');
        Assert::stringContains('v:textpath', (string) $header, '含 textpath 文字路径');
        Assert::stringContains('机密 &amp; &lt;内部&gt;', (string) $header, '水印文字 XML/属性双重转义安全');
        Assert::stringContains('fillcolor="#C00000"', (string) $header, '自定义颜色生效');
        Assert::stringContains('opacity="45%"', (string) $header, '透明度换算百分比');
        Assert::stringContains('rotation:315', (string) $header, '默认 -45° 斜排');
    }

    /**
     * 水印非法输入拒绝（空文本、坏颜色）
     */
    public function testWordWatermarkValidation(): void
    {
        Assert::throws(\InvalidArgumentException::class,
            fn () => (new WordExport)->setWatermark('  '), '空白水印拒绝');
        Assert::throws(\InvalidArgumentException::class,
            fn () => (new WordExport)->setWatermark(['text' => 'x', 'color' => 'red']), '非法颜色拒绝');
    }

    /* ------------------------------------------------------------ Word 封面 */

    /**
     * 封面页前置到 body、多次构建幂等、blocks 不受污染
     */
    public function testWordCover(): void
    {
        $export = new WordExport;
        $export->setCover(['title' => '分析报告', 'subtitle' => '2026 Q3', 'meta' => ['编制：财务部'], 'date' => '2026-12-22']);
        $export->addHeading('第一章', 1)->addParagraph('内容');
        $first = $export->binary();
        $second = $export->binary();
        Assert::same($first, $second, '封面文档多次构建字节级幂等');

        $zip = new ZipArchive;
        $zip->open($this->writeTmp($first, 'cover.docx'));
        $document = (string) $zip->getFromName('word/document.xml');
        $zip->close();
        Assert::stringContains('分析报告', $document, '封面标题进入正文');
        Assert::stringContains('编制：财务部', $document, '封面元信息输出');
        Assert::true(strpos($document, '分析报告') < strpos($document, '第一章'), '封面位于正文标题之前');
        Assert::stringContains('w:type="page"', $document, '封面后自动分页');

        Assert::throws(\InvalidArgumentException::class,
            fn () => (new WordExport)->setCover(['subtitle' => '缺标题']), '封面缺 title 拒绝');
    }

    /* ------------------------------------------------------------ FileGuard */

    /**
     * 系统关键目录写保护：Word/Excel save 与 saveCli 全部拦截
     */
    public function testFileGuardBlocksSystemPaths(): void
    {
        Assert::throws(ExcelWriteException::class,
            fn () => ExcelExport::saveAs('/etc/cron.d/evil.xlsx', ['S' => [['x']]]),
            'Excel 写 /etc 被拒');
        Assert::throws(\zxf\Utils\Office\Word\Exception\WriteException::class,
            fn () => WordExport::write('/etc/evil.docx', [['type' => 'paragraph', 'text' => 'x']]),
            'Word 写 /etc 被拒');
        Assert::throws(\zxf\Utils\Office\Word\Exception\WriteException::class,
            fn () => WordResponse::saveCli('binary', 'evil.php', '/usr/local/bin'),
            'Word saveCli 写 /usr 被拒');
        Assert::throws(ExcelWriteException::class,
            fn () => ExcelResponse::saveCli('binary', 'evil.php', '/bin'),
            'Excel saveCli 写 /bin 被拒');
        // .. 逃逸归一后拦截：/etc 存在但子路径不存在 → 目录归一后仍命中系统前缀
        Assert::throws(ExcelWriteException::class,
            fn () => ExcelExport::saveAs('/etc/ssl/../cron.d/escape.xlsx', ['S' => [['x']]]),
            '路径穿越归一后仍受系统目录保护');
        // NUL 与空路径
        Assert::throws(\RuntimeException::class,
            fn () => FileGuard::assertSafeTarget("/tmp/a\0b.xlsx"),
            'assertSafeTarget 拒绝 NUL 字节');
        Assert::throws(\RuntimeException::class,
            fn () => FileGuard::assertSafeTarget(''),
            'assertSafeTarget 拒绝空路径');
    }

    /**
     * 落盘文件强制 0444：可访问、不可执行
     */
    public function testFileGuardHardensSavedFiles(): void
    {
        // 预置一个 0777 旧文件，验证覆盖保存后权限被收紧
        $target = $this->tmpDir.'/legacy.xlsx';
        file_put_contents($target, 'stale');
        chmod($target, 0777);
        Excel::write($target, ['S' => [['数据']]]);
        $mode = fileperms($target) & 0777;
        Assert::same(0444, $mode, '覆盖写旧 0777 文件后权限收紧为 0444');

        $wordPath = Word::write($this->tmpDir.'/doc.docx', [['type' => 'paragraph', 'text' => 'x']]);
        Assert::same(0444, fileperms($wordPath) & 0777, 'Word 落盘 0444');
        Assert::true(FileGuard::hardenFile($wordPath), 'hardenFile 报告达标');
    }

    /**
     * hardenFile 剥执行位与组写位（预置 0775）
     */
    public function testFileGuardStripsExecBits(): void
    {
        $path = $this->tmpDir.'/exec.xlsx';
        file_put_contents($path, 'x');
        chmod($path, 0775);
        Assert::true(FileGuard::hardenFile($path), '0775 收紧后仍判达标');
        Assert::same(0444, fileperms($path) & 0777, '执行位与组写位全部剥除');
    }

    /**
     * protectUploadDir：.htaccess 幂等 + index 占位 + nginx 片段 + isProtected
     */
    public function testFileGuardProtectUploadDir(): void
    {
        $dir = $this->tmpDir.'/uploads';
        $result = FileGuard::protectUploadDir($dir);
        Assert::true($result['htaccess'], '.htaccess 写入成功');
        Assert::true($result['index'], 'index.html 占位写入成功');
        Assert::stringContains('php_flag engine off', (string) file_get_contents($dir.'/.htaccess'), '关闭 PHP 引擎');
        Assert::stringContains('Require all denied', (string) file_get_contents($dir.'/.htaccess'), '脚本后缀 Deny');
        Assert::stringContains('Content-Disposition "attachment"', (string) file_get_contents($dir.'/.htaccess'), '文档强制附件下载');
        Assert::stringContains('location ^~ '.$dir.'/', $result['nginx'], 'nginx 片段含目录 location');
        Assert::stringContains('deny all', $result['nginx'], 'nginx 片段禁执行脚本');
        Assert::true(FileGuard::isProtected($dir), 'isProtected 检出加固');
        Assert::true(! FileGuard::isProtected($this->tmpDir), '未加固目录检出 false');

        // 幂等：二次调用不重复堆叠标记块，且保留用户追加规则
        $htaccessFile = $dir.'/.htaccess';
        FileGuard::makeWritable($htaccessFile);
        file_put_contents($htaccessFile, (string) file_get_contents($htaccessFile)."\n# 用户自定义规则\n");
        FileGuard::protectUploadDir($dir);
        $contents = (string) file_get_contents($htaccessFile);
        Assert::same(1, substr_count($contents, '# zxf-utils Office FileGuard v1'), '标记块不重复堆叠');
        Assert::stringContains('# 用户自定义规则', $contents, '既有自定义规则保留');
    }

    /**
     * saveCli 扩展名白名单：危险文件名被改写
     */
    public function testSaveCliExtensionWhitelist(): void
    {
        $path = WordResponse::saveCli(WordExport::binaryFromArray([['type' => 'paragraph', 'text' => 'x']]), 'webshell.php', $this->tmpDir);
        Assert::stringContains('.php.docx', $path, 'Word saveCli .php 追加 .docx');
        Assert::true(! is_file($this->tmpDir.'/webshell.php'), '原始危险名未产出文件');

        $excelPath = ExcelResponse::saveCli(Excel::binary(['S' => [['x']]]), 'shell.php', $this->tmpDir);
        Assert::stringContains('.php.xlsx', $excelPath, 'Excel saveCli .php 追加 .xlsx');
    }

    /* ------------------------------------------------------------ Excel auto 列宽 */

    /**
     * widths='auto' 整表与单列：CJK 全角宽度、数字宽度、钳制范围
     */
    public function testExcelAutoWidths(): void
    {
        $path = $this->tmpDir.'/auto.xlsx';
        Excel::write($path, ['S' => ['rows' => [
            ['编号', '客户名称（含中文全角字符的较长表头）', 'n'],
            [1, '甲公司', str_repeat('x', 100)],
        ], 'widths' => 'auto']]);
        $zip = new ZipArchive;
        $zip->open($path);
        $sheet = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();

        preg_match_all('/<col min="(\d+)" max="\d+"[^>]*width="([\d.]+)"/', $sheet, $matches, PREG_SET_ORDER);
        $widths = array_column($matches, 2);
        Assert::count(3, $widths, '三列全部输出 auto 估算宽度');
        // 编号列：max(2字符表头, 1位数字)=2+2=4 → 钳制下限 8
        Assert::equals(8.0, (float) $widths[0], 0.01, '短列钳制到下限 8');
        // 客户列：表头 16 汉字 + 2 全角括号 = 18 全角 → 36 + 2 = 38
        Assert::equals(38.0, (float) $widths[1], 0.01, 'CJK 按全角宽度估算');
        // 长文本列钳制上限 60
        Assert::equals(60.0, (float) $widths[2], 0.01, '超长列钳制到上限 60');
    }

    /**
     * autofilter=true 自动取数据区
     */
    public function testExcelAutofilterAuto(): void
    {
        $path = Excel::write($this->tmpDir.'/filter.xlsx', ['S' => [
            'rows' => [['A', 'B', 'C'], [1, 2, 3], [4, 5, 6]],
            'autofilter' => true,
        ]]);
        $meta = Excel::meta($path);
        Assert::same('A1:C3', $meta['sheets'][0]['autofilter'] ?? '', '自动筛选区域覆盖全数据区');
    }

    /* ------------------------------------------------------------ Excel quick/pivot */

    /**
     * Excel::quick 一行式：表头样式 + 冻结 + 筛选 + 自适应
     */
    public function testExcelQuick(): void
    {
        $rows = [['客户', '金额'], ['甲公司', 1250.5], ['乙公司', 980]];
        $path = Excel::quick($this->tmpDir.'/quick.xlsx', $rows, '订单');
        Assert::true(is_file($path), 'quick 落盘成功');
        $data = Excel::read($path);
        Assert::true(isset($data['订单']), '工作表名传入生效');
        Assert::same('客户', $data['订单']['rows'][0][0] ?? null, '表头行数据完整');
        $meta = Excel::meta($path);
        Assert::same('A2', $meta['sheets'][0]['freeze_panes'] ?? '', '默认冻结表头');
        Assert::same('A1:B3', $meta['sheets'][0]['autofilter'] ?? '', '默认自动筛选');
        // options 可覆盖默认
        $path2 = Excel::quick($this->tmpDir.'/quick2.xlsx', $rows, 'S', ['freeze' => false, 'autofilter' => false]);
        $meta2 = Excel::meta($path2);
        Assert::true(($meta2['sheets'][0]['autofilter'] ?? '') === '', '选项可关闭默认筛选');
    }

    /**
     * Excel::pivot 分组聚合：多度量、字符串数值、多列分组、非法参数
     */
    public function testExcelPivot(): void
    {
        $rows = [
            ['月份', '部门', '工时', '备注'],
            ['1月', 'A', '8.5', 'x'], ['1月', 'A', 7.5, 'y'], ['1月', 'B', 6, 'z'], ['2月', 'A', 10, ''],
        ];
        $definition = Excel::pivot($rows, ['月份', '部门'], [
            '总工时' => ['column' => '工时', 'func' => 'sum'],
            '记录数' => ['column' => '备注', 'func' => 'count'],
            '最高'   => ['column' => '工时', 'func' => 'max'],
            '均值'   => ['column' => '工时', 'func' => 'avg'],
        ]);
        $result = Excel::read(Excel::write($this->tmpDir.'/pivot.xlsx', $definition))['数据透视']['rows'];
        Assert::same(['月份', '部门', '总工时', '记录数', '最高', '均值'], $result[0], '表头含分组列与全部度量列');
        Assert::same(['1月', 'A', 16, 2, 8.5, 8], $result[1], '字符串数值参与聚合，count 按原始记录数');
        Assert::same(['1月', 'B', 6, 1, 6, 6], $result[2], '第二分组行');
        Assert::same(['2月', 'A', 10, 1, 10, 10], $result[3], '第三分组行');

        Assert::throws(\InvalidArgumentException::class,
            fn () => Excel::pivot($rows, ['不存在列'], ['x' => ['column' => '工时']]),
            '未知透视列拒绝');
        Assert::throws(\InvalidArgumentException::class,
            fn () => Excel::pivot($rows, ['月份'], ['x' => ['column' => '工时', 'func' => 'stdev']]),
            '未知聚合函数拒绝');
        Assert::throws(\InvalidArgumentException::class,
            fn () => Excel::pivot([], ['月份'], ['x' => ['column' => '工时']]),
            '空数据拒绝');
    }

    /**
     * Word 附件（OLE Package）导出 → 导入往返，且默认安全策略拒绝嵌入对象
     */
    public function testWordAttachmentRoundTrip(): void
    {
        $attachment = $this->writeTmp("安全附件内容 <tag> & 中文\n", '附件说明.txt');
        $path = $this->tmpDir.'/word_attachment.docx';
        $export = new WordExport;
        $export->addHeading('附件演示', 1)
            ->addAttachment($attachment)
            ->addAttachment(['path' => $attachment, 'name' => '重复引用.txt']);
        $export->save($path);

        $zip = new ZipArchive;
        Assert::true($zip->open($path) === true);
        $contentTypes = (string) $zip->getFromName('[Content_Types].xml');
        $documentXml = (string) $zip->getFromName('word/document.xml');
        $rels = (string) $zip->getFromName('word/_rels/document.xml.rels');
        $zip->close();
        Assert::stringContains('application/vnd.openxmlformats-officedocument.oleObject', $contentTypes);
        Assert::stringContains('o:OLEObject', $documentXml);
        Assert::stringContains('ProgID="Package"', $documentXml);
        Assert::stringContains('/oleObject', $rels);
        Assert::same($export->binary(), $export->binary(), '多次构建字节级幂等');

        Assert::throws(WordSecurityViolation::class,
            fn () => WordImport::read($path),
            '默认拒绝嵌入对象');
        $data = WordImport::read($path, ['attachments' => true, 'attachment_binary' => true]);
        Assert::count(2, $data['attachments']);
        Assert::same('附件说明.txt', $data['attachments'][0]['name']);
        Assert::same('重复引用.txt', $data['attachments'][1]['name']);
        Assert::same((string) file_get_contents($attachment), $data['attachments'][0]['binary']);
        Assert::same(2, $data['stats']['attachments']);

        $saveDir = $this->tmpDir.'/word_att_saved';
        WordImport::read($path, ['attachments' => true, 'save_attachments' => $saveDir]);
        Assert::same(0444, fileperms($saveDir.'/附件说明.txt') & 0777, '落盘附件强制 0444');
    }

    /**
     * Excel 附件（OLE Package）导出 → 导入往返，且默认安全策略拒绝嵌入对象
     */
    public function testExcelAttachmentRoundTrip(): void
    {
        $attachment = $this->writeTmp('Excel 附件二进制内容 2026', '合同摘要.txt');
        $path = $this->tmpDir.'/excel_attachment.xlsx';
        ExcelExport::make()
            ->addSheet('附件清单', [['编号', '附件'], [1, null]])
            ->addAttachment('B2', $attachment)
            ->addSheet('空表', [['标题'], ['无']])
            ->save($path);

        $zip = new ZipArchive;
        Assert::true($zip->open($path) === true);
        Assert::stringContains('ObjectType="Ole"', (string) $zip->getFromName('xl/drawings/vmlDrawing1.vml'));
        Assert::stringContains('/oleObject', (string) $zip->getFromName('xl/worksheets/_rels/sheet1.xml.rels'));
        Assert::stringContains('application/vnd.openxmlformats-officedocument.oleObject', (string) $zip->getFromName('[Content_Types].xml'));
        $zip->close();

        Assert::throws(ExcelSecurityViolation::class,
            fn () => ExcelImport::read($path),
            '默认拒绝 xl/embeddings/*');
        $data = ExcelImport::read($path, ['attachments' => true, 'attachment_binary' => true]);
        Assert::count(1, $data['附件清单']['attachments']);
        Assert::same('B2', $data['附件清单']['attachments'][0]['cell']);
        Assert::same('合同摘要.txt', $data['附件清单']['attachments'][0]['name']);
        Assert::same((string) file_get_contents($attachment), $data['附件清单']['attachments'][0]['binary']);
        Assert::count(1, ExcelImport::attachments($path));

        $saveDir = $this->tmpDir.'/excel_att_saved';
        ExcelImport::read($path, ['attachments' => true, 'attachment_path' => $saveDir]);
        Assert::same(0444, fileperms($saveDir.'/合同摘要.txt') & 0777, '落盘附件强制 0444');
    }

    /**
     * 代码文件预筛：避免把 .php/.js/.py 等代码文件送入 Office 解析链
     */
    public function testDetectorIsCodeFile(): void
    {
        Assert::true(Detector::isCodeFile('Shell.PHP'));
        Assert::true(Detector::isCodeFile('/app/src/index.js'));
        Assert::true(Detector::isCodeFile('macro.py'));
        Assert::true(Detector::isCodeFile('run.sh'));
        Assert::false(Detector::isCodeFile('report.docx'));
        Assert::false(Detector::isCodeFile('data.xlsx'));
        Assert::false(Detector::isCodeFile('no_extension'));
    }

    /**
     * CSV 写盘防注入：扩展名白名单 + 系统目录保护 + 0444 不可执行
     */
    public function testCsvWriteGuard(): void
    {
        $path = $this->tmpDir.'/guard.csv';
        file_put_contents($path, 'stale');
        chmod($path, 0777);
        Csv::write($path, [['a', 'b'], ['1', '2']]);
        Assert::same(0444, fileperms($path) & 0777, 'CSV 落盘收紧为 0444');

        Assert::throws(ExcelWriteException::class,
            fn () => Csv::write($this->tmpDir.'/shell.php', [['<?php']]),
            '拒绝把 CSV 写入脚本扩展名');
        Assert::throws(ExcelWriteException::class,
            fn () => Csv::write('/etc/zxf_csv_probe.csv', [['x']]),
            '拒绝写入系统关键目录');
        Assert::true(! is_file('/etc/zxf_csv_probe.csv'));
    }

    /* ------------------------------------------------------------ 辅助 */

    private function writeTmp(string $binary, string $name): string
    {
        $path = $this->tmpDir.'/'.$name;
        file_put_contents($path, $binary);

        return $path;
    }
}
