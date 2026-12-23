<?php

declare(strict_types=1);

namespace zxf\Utils\Tests\Unit;

use ZipArchive;
use zxf\Utils\Office\Excel\Excel;
use zxf\Utils\Office\Excel\Export as ExcelExport;
use zxf\Utils\Office\Word\Word;
use zxf\Utils\Tests\Assert;
use zxf\Utils\Tests\TestCase;

/**
 * OOXML 结构一致性回归测试（防止生成文件被 Word / Excel / WPS 判定为「已损坏」）
 *
 * 依据 ISO/IEC 29500-4 的 CT_PPrBase、CT_Anchor、CT_AbstractNum、CT_Settings、
 * ST_UcharHexNumber 等定义逐项断言元素顺序与取值合法性。
 */
class OfficeOoxmlConformanceTest extends TestCase
{
    /** @var string 临时目录 */
    private string $tmpDir;

    /** CT_PPrBase 合法序列（ISO/IEC 29500-4 wml.xsd） */
    private const PPR_ORDER = [
        'pStyle', 'keepNext', 'keepLines', 'pageBreakBefore', 'framePr', 'widowControl',
        'numPr', 'suppressLineNumbers', 'pBdr', 'shd', 'tabs', 'suppressAutoHyphens',
        'kinsoku', 'wordWrap', 'overflowPunct', 'topLinePunct', 'autoSpaceDE',
        'autoSpaceDN', 'bidi', 'adjustRightInd', 'snapToGrid', 'spacing', 'ind',
        'contextualSpacing', 'mirrorIndents', 'suppressOverlap', 'jc', 'textDirection',
        'textAlignment', 'textboxTightWrap', 'outlineLvl', 'divId', 'cnfStyle',
        'rPr', 'sectPr', 'pPrChange',
    ];

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir().'/office_ooxml_'.bin2hex(random_bytes(6));
        mkdir($this->tmpDir, 0755, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->tmpDir.'/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->tmpDir);
    }

    /** 读取 ZIP 内指定部件内容 */
    private function part(string $path, string $entry): string
    {
        $zip = new ZipArchive();
        Assert::true($zip->open($path) === true, '可打开生成的 ZIP 包：'.$path);
        $content = $zip->getFromName($entry);
        $zip->close();

        return $content === false ? '' : $content;
    }

    /** 生成覆盖封面、浮动图片、列表、多样式段落、表格的 Word 文档 */
    private function buildRichWord(): string
    {
        return Word::write($this->tmpDir.'/conformance.docx', [
            ['type' => 'heading', 'text' => '结构一致性测试', 'level' => 1],
            ['type' => 'paragraph', 'text' => '居中段落', 'align' => 'center', 'space_after' => 240,
                'borders' => ['bottom' => ['val' => 'single', 'sz' => 6, 'color' => '2E74B5']]],
            ['type' => 'list', 'text' => '无序列表项', 'style' => 'bullet'],
            ['type' => 'table', 'rows' => [['列一', '列二'], ['甲', '乙']]],
            ['type' => 'image', 'data' => base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', true), 'mode' => 'anchor'],
        ], [
            'cover' => ['title' => '封面标题', 'subtitle' => '副标题', 'meta' => ['作者：测试'], 'date' => '2026-12-23'],
        ]);
    }

    /** 所有 w:pPr 子元素必须严格遵循 CT_PPrBase 顺序 */
    public function testParagraphPropertiesFollowSchemaOrder(): void
    {
        $document = $this->part($this->buildRichWord(), 'word/document.xml');
        preg_match_all('#<w:pPr>(.*?)</w:pPr>#s', $document, $matches);
        Assert::true(count($matches[1]) > 5, '文档包含多个 w:pPr 供校验');

        foreach ($matches[1] as $inner) {
            preg_match_all('#<w:([A-Za-z0-9]+)\b#', $inner, $tags);
            $lastIndex = -1;
            foreach ($tags[1] as $tag) {
                $index = array_search($tag, self::PPR_ORDER, true);
                if ($index === false) {
                    continue;
                }
                Assert::true($index >= $lastIndex, 'w:pPr 子元素顺序符合 CT_PPrBase：'.$tag);
                $lastIndex = $index;
            }
        }
    }

    /** settings.xml 不包含非法 w:docGrid，字体表 charset 与编号 nsid 均合法 */
    public function testSettingsFontTableAndNumberingConformance(): void
    {
        $path = $this->buildRichWord();

        $settings = $this->part($path, 'word/settings.xml');
        Assert::true(! str_contains($settings, '<w:docGrid'), 'w:docGrid 仅属于 sectPr，不出现在 settings.xml');

        $fonts = $this->part($path, 'word/fontTable.xml');
        preg_match_all('#<w:charset w:val="([^"]+)"/>#', $fonts, $charsets);
        Assert::true(count($charsets[1]) > 0, '字体表包含 w:charset');
        foreach ($charsets[1] as $charset) {
            Assert::true(preg_match('/^[0-9A-Fa-f]{1,2}$/', $charset) === 1,
                'w:charset 为 1-2 位十六进制 ST_UcharHexNumber：'.$charset);
        }

        $numbering = $this->part($path, 'word/numbering.xml');
        Assert::true(strpos($numbering, '<w:nsid') < strpos($numbering, '<w:multiLevelType'),
            'CT_AbstractNum 中 w:nsid 位于 w:multiLevelType 之前');
    }

    /** wp:anchor 必须包含 EG_WrapType 且位于 wp:docPr 之前 */
    public function testFloatingAnchorContainsWrapBeforeDocPr(): void
    {
        $document = $this->part($this->buildRichWord(), 'word/document.xml');
        Assert::true(str_contains($document, '<wp:anchor'), '文档包含浮动锚点图片');
        preg_match_all('#<wp:anchor\b.*?</wp:anchor>#s', $document, $anchors);
        Assert::true(count($anchors[0]) > 0, '可提取 wp:anchor');
        foreach ($anchors[0] as $anchor) {
            $wrapPos = strpos($anchor, '<wp:wrap');
            $docPrPos = strpos($anchor, '<wp:docPr');
            Assert::true($wrapPos !== false, 'wp:anchor 必须声明换行方式（CT_Anchor EG_WrapType）');
            Assert::true($wrapPos < $docPrPos, 'wp:wrap* 必须位于 wp:docPr 之前');
        }
    }

    /** Excel 工作簿必须声明 r 命名空间供 sheet r:id 使用 */
    public function testExcelWorkbookDeclaresRelationshipsNamespace(): void
    {
        $path = Excel::write($this->tmpDir.'/conformance.xlsx', [
            '经营表' => [['月份', '金额'], ['2026-01', 1280.5]],
        ]);
        $workbook = $this->part($path, 'xl/workbook.xml');
        Assert::true(str_contains($workbook, 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"'),
            'xl/workbook.xml 声明 xmlns:r');
        Assert::true(str_contains($workbook, 'r:id="rId1"'), 'sheet 使用 r:id 引用工作表关系');
    }

    /** 同内容多附件去重后仍须为每个锚点分配唯一关系 ID（OPC 规范禁止重复 rId） */
    public function testMultipleAttachmentsUseUniqueRelationshipIds(): void
    {
        $attachment = $this->tmpDir.'/摘要.txt';
        file_put_contents($attachment, "共享内容的文本附件\n");
        $path = $this->tmpDir.'/attachments.xlsx';
        (new ExcelExport)
            ->addSheet('附件清单', [['编号', '说明'], [1, '同内容不同名的两个附件']])
            ->addAttachment('C2', $attachment, ['name' => '副本一.txt'])
            ->addAttachment('C3', $attachment, ['name' => '副本二.txt'])
            ->save($path);

        $rels = $this->part($path, 'xl/worksheets/_rels/sheet1.xml.rels');
        preg_match_all('#<Relationship\s+Id="([^"]+)"\s+Type="[^"]*/oleObject"#', $rels, $ids);
        Assert::true(count($ids[1]) === 2, '写入两个 OLE 附件关系');
        Assert::true(count(array_unique($ids[1])) === 2, '每个附件锚点的关系 ID 唯一（OPC 禁止重复 rId）');
    }
}
