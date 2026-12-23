<?php

/**
 * 公文 / 红头文件 / 通知书 / 汇报表 / 内容填空模板生成与 OOXML 合法性回归测试。
 */

declare(strict_types=1);

namespace zxf\Utils\Tests\Unit;

use ZipArchive;
use zxf\Utils\Office\Word\OfficialDocument;
use zxf\Utils\Office\Word\OfficialStyle;
use zxf\Utils\Office\Word\Word;
use zxf\Utils\Tests\Assert;
use zxf\Utils\Tests\TestCase;

final class OfficeOfficialDocumentTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir().'/zxf_official_test_'.bin2hex(random_bytes(4));
        mkdir($this->tmpDir, 0755, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->tmpDir.'/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->tmpDir);
    }

    /** 解包读取指定 XML 部件 */
    private function part(string $filePath, string $part): string
    {
        $zip = new ZipArchive;
        Assert::true($zip->open($filePath) === true, '公文 docx 可正常解包');
        $xml = $zip->getFromName($part);
        $zip->close();

        return $xml === false ? '' : $xml;
    }

    /** 生成并回读，返回文本与 XML 部件 */
    private function buildAndRead(OfficialDocument $doc, string $name): array
    {
        $path = $this->tmpDir.'/'.$name.'.docx';
        $binary = $doc->binary();
        Assert::true($binary !== '' && str_starts_with($binary, 'PK'), $name.' 生成合法 ZIP 二进制');
        file_put_contents($path, $binary);
        $parsed = Word::read($path);

        return ['path' => $path, 'text' => $parsed['text'], 'doc' => $this->part($path, 'word/document.xml'),
            'footer' => $this->part($path, 'word/footer1.xml')];
    }

    public function testRedHeaderGbStandardAndFooter(): void
    {
        $result = $this->buildAndRead(OfficialDocument::redHeader([
            'agency' => '××市人民政府文件',
            'doc_number' => '×政发〔2026〕12号',
            'signer' => '王明',
            'title' => '关于推进数字政府建设的实施意见',
            'addressee' => '各区、县人民政府：',
            'body' => "一、总体要求\n坚持数字化驱动。",
            'attachments' => ['1. 重点任务清单', '2. 责任分工表'],
            'issuer' => '××市人民政府',
            'date' => '2026年12月23日',
            'annotation' => '（联系人：张明）',
            'copy_to' => '市委办公厅，市人大常委会办公厅。',
            'print_issuer' => '××市人民政府办公室',
            'print_date' => '2026年12月23日印发',
        ]), 'red_header');

        Assert::stringContains('××市人民政府文件', $result['text'], '发文机关标志文本存在');
        Assert::stringContains('×政发〔2026〕12号', $result['text'], '发文字号存在');
        Assert::stringContains('签发人：王明', $result['text'], '签发人存在');
        Assert::stringContains('附件：1. 重点任务清单', $result['text'], '附件说明自带编号不重复');
        Assert::stringContains('抄送：市委办公厅', $result['text'], '版记抄送存在');
        Assert::stringContains('w:color="FF0000"', $result['doc'], '红头颜色为标准红');
        Assert::stringContains('w:top="2098"', $result['doc'], '上边距符合 GB/T 9704 37mm');
        Assert::stringContains('w:left="1587"', $result['doc'], '左边距符合 GB/T 9704 28mm');
        Assert::stringContains('w:right="1474"', $result['doc'], '右边距符合 GB/T 9704 26mm');
        Assert::stringNotContains('<w:pPr><w:pPr>', $result['doc'], '分隔线段落属性不嵌套，OOXML 合法');
        Assert::stringContains(' PAGE ', $result['footer'], '公文页脚含只读 PAGE 域');
        Assert::stringContains('— ', $result['footer'], '公文页码前后缀正确');
    }

    public function testNoticeWithReceiptAndCheckboxes(): void
    {
        $result = $this->buildAndRead(OfficialDocument::notice([
            'title' => '关于开展年度安全检查的通知',
            'addressee' => '各部门：',
            'body' => '请于规定期限内完成自查。',
            'requirements' => ['压实责任', '限时整改'],
            'issuer' => '安全管理办公室',
            'date' => '2026年12月23日',
            'receipt' => true,
            'deadline' => '2026年12月30日',
        ]), 'notice');

        Assert::stringContains('关于开展年度安全检查的通知', $result['text'], '通知标题正确');
        Assert::stringContains('1．压实责任', $result['text'], '要求条目编号正确');
        Assert::stringContains('回　执', $result['text'], '回执联存在');
        Assert::stringContains('□ 是', $result['text'], '勾选框存在');
        Assert::stringContains('经办人签字：', $result['text'], '回执签字栏存在');
        Assert::stringContains('<w:u w:val="single"/>', $result['doc'], '回执含下划线填空');
    }

    public function testReportTableAndSignatures(): void
    {
        $result = $this->buildAndRead(OfficialDocument::report([
            'title' => '季度经营汇报表',
            'unit' => '财务部',
            'period' => '2026年第四季度',
            'headers' => ['项目', '收入', '成本'],
            'rows' => [['云服务', 8420.5, 4534.2], ['企业软件', 5190.2, 1984.1]],
            'totals' => ['合计', 13610.7, 6518.3],
            'summary' => '数据口径与财务决算一致。',
            'signatures' => ['填报人', '审核人', '填报日期'],
        ]), 'report');

        Assert::stringContains('季度经营汇报表', $result['text'], '汇报表标题正确');
        Assert::stringContains('财务部', $result['text'], '填报单位存在');
        Assert::stringContains('13610.7', $result['text'], '合计行数值存在');
        Assert::stringContains('数据口径与财务决算一致。', $result['text'], '填报说明存在');
        Assert::stringContains('<w:tbl>', $result['doc'], '汇报表含表格');
        Assert::stringContains('填报人：', $result['text'], '签字栏存在');
    }

    public function testBlankTemplateUnderlineHandwriteAndGrid(): void
    {
        $result = $this->buildAndRead(OfficialDocument::blankTemplate([
            'title' => '学生体质健康登记表',
            'intro' => '请如实填写以下内容，手写部分使用黑色签字笔。',
            'fields' => ['姓名', ['label' => '班级', 'value' => '六年级一班'], '性别'],
            'sections' => [[
                'heading' => '一、体测数据',
                'lines' => [
                    ['label' => '学号', 'blank' => 16],
                    ['label' => '肺活量', 'blank' => 10, 'suffix' => 'ml'],
                ],
                'choices' => ['男', '女'],
                'checked' => ['男'],
                'blank_rows' => 2,
                'blank_mode' => 'underline',
                'blank_chars' => 36,
            ]],
            'handwrite_lines' => 2,
            'handwrite_mode' => 'space',
            'footer_note' => '（本表一式两份）',
            'signature_labels' => ['填表人', '日期'],
        ]), 'blank_template');

        Assert::stringContains('学生体质健康登记表', $result['text'], '模板标题正确');
        Assert::stringContains('六年级一班', $result['text'], '填空表格预填值存在');
        Assert::stringContains('☑ 男', $result['text'], '已勾选项使用 ☑');
        Assert::stringContains('□ 女', $result['text'], '未勾选项使用 □');
        Assert::stringContains('肺活量：', $result['text'], '填空标签存在');
        Assert::stringContains('（本表一式两份）', $result['text'], '附注存在');
        Assert::true(substr_count($result['doc'], '<w:u w:val="single"/>') >= 4, '下划线空格 run 数量足够');
        Assert::true(preg_match_all('/<w:t xml:space="preserve"> {6,}<\/w:t>/', $result['doc']) >= 4, '保留空白下划线空格');
    }

    public function testLetterAndMinutesFactories(): void
    {
        $letter = $this->buildAndRead(OfficialDocument::officialLetter([
            'agency' => '××市教育局',
            'title' => '关于协助提供场地资料的函',
            'addressee' => '××体育中心：',
            'body' => '因开展体质监测需要，拟借用贵中心场地。',
            'closing' => '特此函达，请予支持。',
            'issuer' => '××市教育局',
            'date' => '2026年12月23日',
        ]), 'letter');
        Assert::stringContains('关于协助提供场地资料的函', $letter['text'], '公函标题正确');
        Assert::stringContains('特此函达，请予支持。', $letter['text'], '公函结语存在');

        $minutes = $this->buildAndRead(OfficialDocument::minutes([
            'title' => '年度信息化专题会议纪要',
            'time' => '2026年12月23日',
            'host' => '李主任',
            'body' => '会议听取了年度信息化建设汇报。',
            'decisions' => ['2027年一季度完成系统上线。'],
            'issuer' => '信息化领导小组',
            'copy_to' => '各成员单位。',
        ]), 'minutes');
        Assert::stringContains('年度信息化专题会议纪要', $minutes['text'], '会议纪要标题正确');
        Assert::stringContains('李主任', $minutes['text'], '主持人存在');
        Assert::stringContains('1．2027年一季度完成系统上线。', $minutes['text'], '议定事项编号正确');
        Assert::stringContains('抄送：各成员单位。', $minutes['text'], '纪要抄送存在');
    }

    public function testComposableBuilderRulesFieldsAndSecurity(): void
    {
        $doc = OfficialDocument::make(['page' => ['margins' => ['top' => '37mm']], 'page_number' => false]);
        $doc->redHeaderBlock('××公司文件', '×司〔2026〕1号', ['line' => ['style' => 'double', 'size' => 12]])
            ->title('管理制度通知')
            ->addressee('全体员工：')
            ->heading('第一章 总则', 1)
            ->body('第一条 为规范管理，特制定本制度。')
            ->fillLine('姓名', 20, '（手写）', ['mode' => 'dotted'])
            ->blankLines(2, ['mode' => 'space', 'chars' => 30])
            ->checkboxLine('考勤状态：', ['正常', '请假', '迟到'], ['checked' => [1]])
            ->signatureBlock(['申请人', '部门负责人'])
            ->horizontalRule(['color' => 'FF0000', 'style' => 'double', 'size' => 18])
            ->distribution(['copy_to' => '总经办。']);

        $result = $this->buildAndRead($doc, 'composable');
        Assert::stringContains('w:val="double"', $result['doc'], '红色双线分隔线生效');
        Assert::stringContains('<w:u w:val="dotted"/>', $result['doc'], '虚线下划线填空生效');
        Assert::stringContains('☑ 请假', $result['text'], '勾选状态正确');
        Assert::stringContains('申请人：', $result['text'], '签字栏正确');
        Assert::false(str_contains($result['footer'], ' PAGE '), '关闭页码时不输出页码域');
        // 恶意文本转义而非破坏 XML
        $safe = $this->buildAndRead(OfficialDocument::make()->title('<script>alert(1)</script>'), 'xss');
        Assert::stringNotContains('<script>', $safe['doc'], '标题 XML 特殊字符被转义');
        Assert::stringContains('&lt;script&gt;', $safe['doc'], '标题文本保留转义后内容');
    }

    public function testStylePresetsAndBounds(): void
    {
        Assert::same(22.0, OfficialStyle::fontSize('二号'), '中文字号二号换算为 22 磅');
        Assert::same(16.0, OfficialStyle::fontSize('三号'), '中文字号三号换算为 16 磅');
        Assert::same(10.5, OfficialStyle::fontSize('五号'), '中文字号五号换算为 10.5 磅');
        Assert::same(12.0, OfficialStyle::fontSize(12), '数字字号原样返回');
        Assert::same(2098, OfficialStyle::page()['margins']['top'], '默认国标上边距正确');
        Assert::same(2098, OfficialStyle::page(['margins' => ['top' => '37mm']])['margins']['top'], '页面覆盖不丢失其他边距');
        Assert::true(OfficialStyle::blankRun(1000)['text'] === str_repeat(' ', 80), '下划线空格上限钳制到 80');
        Assert::false(isset(OfficialStyle::blankRun(10, 'space')['underline']), '手写空白不带下划线');
        Assert::true(Word::official() instanceof OfficialDocument, '门面 official() 返回公文生成器');
    }
}
