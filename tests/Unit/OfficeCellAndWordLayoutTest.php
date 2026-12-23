<?php

/**
 * 单元格富文本/样式增强、数值与样式注入防护、Word 页面与段落排版增强回归测试。
 */

declare(strict_types=1);

namespace zxf\Utils\Tests\Unit;

use ZipArchive;
use zxf\Utils\Files\File;
use zxf\Utils\Office\Excel\Excel;
use zxf\Utils\Office\Excel\Export as ExcelExport;
use zxf\Utils\Office\Excel\Style as ExcelStyle;
use zxf\Utils\Office\Word\Style as WordStyle;
use zxf\Utils\Office\Word\Utils as WordUtils;
use zxf\Utils\Office\Word\Word;
use zxf\Utils\Tests\Assert;
use zxf\Utils\Tests\TestCase;

final class OfficeCellAndWordLayoutTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir().'/zxf_cell_word_test_'.bin2hex(random_bytes(4));
        mkdir($this->tmpDir, 0755, true);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tmpDir)) {
            File::safeDeleteDirectory($this->tmpDir);
        }
    }

    /** 富文本单元格：多段格式导出并可按纯文本完整读回 */
    public function testRichTextCellExportAndRoundTrip(): void
    {
        $path = $this->tmpDir.'/rich.xlsx';
        $runs = [
            ['text' => '重要：', 'bold' => true, 'color' => 'C00000', 'size' => 14],
            ['text' => '本期净利润', 'italic' => true, 'underline' => 'double'],
            ['text' => ' 同比增长', 'vert_align' => 'superscript', 'font' => '微软雅黑'],
        ];
        ExcelExport::make()
            ->addSheet('富文本', [['说明', null]], ['rich_text' => ['B1' => $runs]])
            ->save($path);

        $zip = new ZipArchive;
        Assert::true($zip->open($path) === true, '文件可作为 ZIP 打开');
        $sheetXml = $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        Assert::stringContains('t="inlineStr"', $sheetXml, '富文本使用 inlineStr 承载');
        Assert::stringContains('<rPr><b/><sz val="14"/><color rgb="FFC00000"/></rPr>', $sheetXml, '片段 1 样式按 CT_RPr 顺序写出');
        Assert::stringContains('<u val="double"/>', $sheetXml, '片段 2 双下划线生效');
        Assert::stringContains('<t xml:space="preserve">重要：</t>', $sheetXml, '富文本片段 1 文本完整');
        Assert::stringContains('<t xml:space="preserve">本期净利润</t>', $sheetXml, '富文本片段 2 文本完整');

        $data = Excel::read($path);
        Assert::same('重要：本期净利润 同比增长', $data['富文本']['rows'][0][1], '导入端按纯文本完整读回富文本');
    }

    /** 单元格样式安全：对齐枚举白名单、字号钳制、XF 去重、错误码白名单、批注对象 */
    public function testCellStyleHardeningAndCommentObject(): void
    {
        $path = $this->tmpDir.'/hardened.xlsx';
        ExcelExport::make()
            ->addSheet('校验', [
                ['值', '错误'],
                [1, '#<evil>'],
                [2, '=1/0'],
            ], [
                'formulas' => true,
                'cellTypes' => ['B3' => 'error'],
                'styles' => [
                    'A1:B2' => [
                        'align' => 'center" onload="alert(1)', 'valign' => 'middle" x="1',
                        'font_size' => 99999, 'font' => str_repeat('A', 500),
                    ],
                    'A2' => ['align' => 'right', 'bold' => true],
                ],
                'comments' => [
                    'A1' => ['text' => '说明', 'author' => '审计员', 'width' => 200, 'height' => 90],
                    'B1' => '普通批注',
                ],
            ])
            ->save($path);

        $zip = new ZipArchive;
        Assert::true($zip->open($path) === true, '文件可作为 ZIP 打开');
        $styles = $zip->getFromName('xl/styles.xml');
        $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
        $comments = $zip->getFromName('xl/comments1.xml');
        $vml = $zip->getFromName('xl/drawings/vmlDrawing1.vml');
        $zip->close();

        Assert::stringNotContains('onload="alert(1)', $styles, '非法水平对齐不得注入属性');
        Assert::stringNotContains('x="1', $styles, '非法垂直对齐不得注入属性');
        Assert::stringContains('<sz val="409"/>', $styles, '字号钳制到 OOXML 上限 409');
        Assert::stringContains('<alignment horizontal="right"/>', $styles, '合法对齐保留');
        Assert::stringContains('<v>#VALUE!</v>', $sheet, '非法错误码降级为 #VALUE!');
        Assert::stringContains('审计员', $comments, '批注数组支持独立作者');
        Assert::stringContains('width:200pt;height:90pt', $vml, '批注数组支持自定义尺寸');
        Assert::stringContains('width:120pt;height:60pt', $vml, '纯文本批注维持默认尺寸');
    }

    /** 数字格式预设与等价样式去重 */
    public function testStylePresetsAndXfDedup(): void
    {
        Assert::same('0.00;[Red]-0.00', ExcelStyle::fixed(2, false, true)['format'], 'fixed() 生成自定义小数格式');
        Assert::same('#,##0.000', ExcelStyle::fixed(3, true, false)['format'], 'fixed() 支持千分位与三位小数');
        Assert::same(ExcelStyle::FORMAT_ACCOUNTING, ExcelStyle::accounting()['format'], 'accounting() 返回人民币会计格式');
        Assert::same(ExcelStyle::FORMAT_ELAPSED_TIME, ExcelStyle::elapsedTime()['format'], 'elapsedTime() 返回累计时长格式');

        $path = $this->tmpDir.'/dedup.xlsx';
        ExcelExport::make()
            ->addSheet('去重', [[1, 2, 3]], [
                'styles' => [
                    'A1' => ['bold' => true, 'align' => 'center'],
                    'B1' => ['align' => 'center', 'bold' => true, 'unknown_key' => 'x'],
                    'C1' => ['bold' => true, 'align' => 'center" bad="1'],
                ],
            ])
            ->save($path);
        $zip = new ZipArchive;
        $zip->open($path);
        $styles = $zip->getFromName('xl/styles.xml');
        $zip->close();
        Assert::stringContains('<cellXfs count="5">', $styles, '三种等价/近似样式去重为 2 个 XF（含默认 3 项）');
    }

    /** Word 页面边框、垂直对齐、缩放与打开时更新域 */
    public function testWordPageBordersVerticalAlignZoomAndUpdateFields(): void
    {
        $path = $this->tmpDir.'/page.docx';
        Word::builder()
            ->setZoom(150)
            ->setUpdateFields(true)
            ->setPage('A4', 'portrait', ['top' => '2cm', 'left' => '3cm'], 999, 999999)
            ->setPageBorders(['top' => ['val' => 'double', 'sz' => 12, 'color' => 'C00000'], 'bottom' => 'single'])
            ->setPageVerticalAlign('center')
            ->addParagraph('页面设置测试')
            ->save($path);

        $zip = new ZipArchive;
        Assert::true($zip->open($path) === true, 'Word 文件可作为 ZIP 打开');
        $document = $zip->getFromName('word/document.xml');
        $settings = $zip->getFromName('word/settings.xml');
        $zip->close();

        Assert::stringContains('<w:pgBorders w:offsetFrom="page">', $document, '页面边框按 schema 位置输出');
        Assert::stringContains('<w:vAlign w:val="center"/>', $document, '页面垂直居中输出');
        Assert::stringContains('<w:cols w:num="8"', $document, '分栏数钳制到 8');
        Assert::stringContains('w:top="1134"', $document, '2cm 页边距按 1134 twips 输出');
        Assert::stringContains('<w:zoom w:percent="150"/>', $settings, 'setZoom 生效');
        Assert::stringContains('<w:updateFields w:val="true"/>', $settings, 'setUpdateFields 生效');
    }

    /** Word 样式枚举白名单与长度钳制：杜绝非法值导致 Word 修复提示 */
    public function testWordStyleEnumWhitelistAndClamp(): void
    {
        $rPr = WordStyle::runProperties([
            'underline' => 'evil" onload="x', 'effect' => 'bogus', 'emphasis' => 'bad',
            'size' => 99999, 'w' => 99999, 'kern' => -50, 'color' => 'C00000',
        ]);
        Assert::stringNotContains('onload="x', $rPr, '下划线非法值被丢弃');
        Assert::stringNotContains('<w:effect', $rPr, 'effect 非法值被丢弃');
        Assert::stringNotContains('<w:em ', $rPr, 'emphasis 非法值被丢弃');
        Assert::stringContains('<w:sz w:val="3276"/>', $rPr, '字号钳制到 1638 磅');
        Assert::stringContains('<w:w w:val="600"/>', $rPr, '字符缩放钳制到 600');
        Assert::stringContains('<w:kern w:val="0"/>', $rPr, '字距钳制到非负');

        $pPr = WordStyle::paragraphProperties([
            'style' => 'Bad" Style', 'line_spacing' => 9999, 'tabs' => ['not-an-array',
                ['position' => '999cm', 'alignment' => 'evil', 'leader' => 'bad']],
            'borders' => ['top' => 12345, 'bottom' => ['val' => 'evil" x="1', 'size' => 999, 'space' => 999]],
        ]);
        Assert::stringNotContains('<w:pStyle', $pPr, '非法样式 ID 被忽略');
        Assert::stringNotContains('onload', $pPr, '段落边框不接受非法枚举');
        Assert::stringContains('<w:tab w:val="left" w:leader="none" w:pos="31680"/>', $pPr, '制表位枚举与位置被规范化');
        Assert::stringContains('w:sz="96" w:space="31"', $pPr, '边框粗细与间距被钳制');
        Assert::stringContains('w:line="31680"', $pPr, '行距倍数被钳制');

        Assert::same(31680, WordUtils::lengthToTwips('100cm'), '长度转换钳制到 ±22 英寸');
        Assert::null(WordUtils::lengthToTwips(INF), 'INF 返回 null');
        Assert::null(WordUtils::lengthToTwips('not-a-length'), '非法长度返回 null');

        // 一行式选项应用：zoom / update_fields / page.borders / page.vertical_align
        $arrayPath = $this->tmpDir.'/array.docx';
        file_put_contents($arrayPath, Word::binary([['type' => 'paragraph', 'text' => '选项测试']], [
            'zoom' => 120,
            'update_fields' => true,
            'page' => ['borders' => ['top' => 'single'], 'vertical_align' => 'bottom'],
        ]));
        $zip = new ZipArchive;
        Assert::true($zip->open($arrayPath) === true, '一行式生成文件可打开');
        $document = $zip->getFromName('word/document.xml');
        $settings = $zip->getFromName('word/settings.xml');
        $zip->close();
        Assert::stringContains('<w:pgBorders', $document, 'applyOptions 透传页面边框');
        Assert::stringContains('<w:vAlign w:val="bottom"/>', $document, 'applyOptions 透传页面垂直对齐');
        Assert::stringContains('<w:zoom w:percent="120"/>', $settings, 'applyOptions 透传缩放');
        Assert::stringContains('<w:updateFields w:val="true"/>', $settings, 'applyOptions 透传更新域');
    }
}
