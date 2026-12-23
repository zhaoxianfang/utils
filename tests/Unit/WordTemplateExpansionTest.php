<?php

/**
 * 扩展红头文件、法定公文文种与商业模板的 OOXML 合法性与回读测试。
 */

declare(strict_types=1);

namespace zxf\Utils\Tests\Unit;

use DOMDocument;
use ZipArchive;
use zxf\Utils\Office\Word\BusinessDocument;
use zxf\Utils\Office\Word\OfficialDocument;
use zxf\Utils\Office\Word\OfficialStyle;
use zxf\Utils\Office\Word\Word;
use zxf\Utils\Tests\Assert;
use zxf\Utils\Tests\TestCase;

final class WordTemplateExpansionTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir().'/zxf_word_tpl_'.bin2hex(random_bytes(4));
        mkdir($this->tmpDir, 0755, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->tmpDir.'/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->tmpDir);
    }

    /**
     * 校验二进制、XML 合法性、无嵌套 w:pPr，并回读正文
     */
    private function assertTemplate(string $name, object $builder, string $needle): void
    {
        $binary = $builder->binary();
        Assert::true($binary !== '' && str_starts_with($binary, 'PK'), $name.' 输出合法 ZIP');
        $path = $this->tmpDir.'/'.$name.'.docx';
        file_put_contents($path, $binary);

        $zip = new ZipArchive;
        Assert::true($zip->open($path) === true, $name.' 可解包');
        $xml = (string) $zip->getFromName('word/document.xml');
        $zip->close();
        Assert::false(str_contains($xml, '<w:pPr><w:pPr'), $name.' 无嵌套 w:pPr');

        $dom = new DOMDocument;
        Assert::true($dom->loadXML($xml), $name.' document.xml 合法');
        Assert::true($dom->getElementsByTagNameNS('*', 'p')->length > 0, $name.' 含正文段落');

        $parsed = Word::read($path);
        Assert::true(str_contains($parsed['text'], $needle), $name.' 回读包含关键文本：'.$needle);
    }

    public function testOfficialStylePresets(): void
    {
        Assert::equals(22.0, OfficialStyle::fontSize('二号'));
        Assert::same('FF0000', OfficialStyle::redHeaderJoint()['color']);
        Assert::equals(26.0, OfficialStyle::letterhead()['font_size']);
        Assert::true(OfficialStyle::letterheadLine()['size'] > OfficialStyle::redLine()['size']);
        Assert::true(OfficialStyle::commercialBody()['line_multiple'] === 1.5);
        Assert::true(OfficialStyle::commercialTable()['header_bg'] === 'E8EEF7');
        Assert::true(OfficialStyle::coverTitle()['space_before'] > 1000);
        Assert::true(OfficialStyle::commercialSignature()['align'] === 'right');
    }

    public function testRedHeaderVariants(): void
    {
        $this->assertTemplate('joint', OfficialDocument::jointRedHeader([
            'agencies' => ['××省教育厅', '××省财政厅'],
            'doc_number' => '教财联〔2026〕1号',
            'title' => '关于联合开展专项检查的通知',
            'body' => ['请各单位按要求落实。'],
            'copy_to' => '各直属单位',
        ]), '教财联〔2026〕1号');

        $this->assertTemplate('letterhead', OfficialDocument::letterheadRedHeader([
            'agency' => '××集团有限公司',
            'doc_number' => '××函〔2026〕8号',
            'title' => '关于商洽合作事宜的函',
            'addressee' => '××研究院：',
            'body' => ['现就合作事宜函告如下。'],
            'issuer' => '××集团',
            'date' => '2026年12月23日',
        ]), '××集团有限公司');

        $this->assertTemplate('minutes_header', OfficialDocument::minutesRedHeader([
            'meeting' => '××项目推进会',
            'doc_number' => '纪要〔2026〕3号',
            'time' => '2026年12月20日',
            'place' => '会议室',
            'decisions' => ['按期完成验收'],
        ]), '会 议 纪 要');

        $this->assertTemplate('order_header', OfficialDocument::orderHeader([
            'agency' => '××省人民政府',
            'order_no' => '128',
            'body' => ['任命×××为×××。'],
            'signer' => '省长 ×××',
        ]), '第128号');
    }

    public function testMoreOfficialDocumentTypes(): void
    {
        $cases = [
            'command' => ['agency' => '××省人民政府', 'order_no' => '129', 'body' => ['授予×××称号。']],
            'decision' => ['agency' => '××公司', 'title' => '关于表彰的决定', 'addressee' => '各部门：', 'body' => ['经研究决定。']],
            'announcement' => ['agency' => '××市监局', 'title' => '公告', 'body' => ['现将有关事项公告如下。']],
            'publicNotice' => ['agency' => '××管委会', 'title' => '关于道路施工的通告', 'body' => ['施工期间请绕行。']],
            'opinion' => ['agency' => '××部', 'title' => '关于深化改革的意见', 'addressee' => '各省：', 'sections' => ['总体要求' => ['稳步推进。']]],
            'approval' => ['agency' => '××市发改委', 'reply_to' => '关于申请立项的请示', 'addressee' => '××局：', 'body' => ['同意立项。']],
            'request' => ['agency' => '××县教育局', 'title' => '关于追加经费的请示', 'addressee' => '××县政府：', 'issuer' => '××县教育局', 'body' => ['恳请批准。']],
            'circular' => ['agency' => '××集团', 'title' => '关于安全检查情况的通报', 'addressee' => '各子公司：', 'body' => ['通报如下。']],
            'dispatchForm' => ['doc_number' => '××稿〔2026〕9号', 'subject' => '关于××的通知', 'body' => ['拟稿内容。']],
        ];
        foreach ($cases as $name => $data) {
            $this->assertTemplate($name, OfficialDocument::$name($data), '××');
        }
        // 上行文签发人由 issuer 自动带入
        $this->assertTemplate('request_signer', OfficialDocument::request([
            'agency' => '××县教育局', 'doc_number' => '××请〔2026〕4号',
            'issuer' => '张局长', 'addressee' => '××县政府：', 'body' => ['恳请批准。'],
        ]), '签发人：张局长');
    }

    public function testCommercialTemplates(): void
    {
        $cases = [
            'contract' => [['company' => '××科技', 'title' => '技术服务合同', 'party_a' => ['名称' => '甲方公司'], 'party_b' => ['名称' => '乙方公司'],
                'clauses' => [['title' => '第一条 服务内容', 'body' => ['提供技术服务。']]], 'amount' => '¥100,000.00', 'amount_upper' => '壹拾万元整'], '技术服务合同'],
            'quotation' => [['company' => '××科技', 'customer' => '××集团', 'items' => [['1', '服务器', 'X1', '2', '5000', '10000', '']],
                'subtotal' => '10000', 'total' => '10000', 'total_upper' => '壹万元整'], '报 价 单'],
            'invoice' => [['company' => '××科技', 'buyer' => '××集团', 'seller' => '××科技',
                'items' => [['服务费', '次', '1', '1000', '1000', '6%']], 'total' => '1000', 'total_upper' => '壹仟元整'], '发 票'],
            'purchaseOrder' => [['company' => '××制造', 'supplier' => '××供应商', 'items' => [['1', '钢材', 'Q235', '10', '4000', '40000', '']]], '采 购 订 单'],
            'deliveryNote' => [['company' => '××制造', 'customer' => '××客户', 'items' => [['1', '钢材', 'Q235', '吨', '10', '4000', '40000']]], '送 货 单'],
            'statement' => [['company' => '××制造', 'counterparty' => '××客户', 'period' => '2026年12月',
                'items' => [['2026-12-01', 'P001', '货款', '1000', '0', '1000', '']]], '往 来 对 账 单'],
            'businessLetter' => [['company' => '××科技', 'title' => '商务合作函', 'addressee' => '××公司：', 'body' => ['致函商洽合作。'], 'issuer' => '××科技'], '商务合作函'],
            'resume' => [['name' => '张三', 'phone' => '13800000000', 'education' => ['××大学 本科'], 'skills' => ['PHP']], '个 人 简 历'],
            'applicationForm' => [['title' => '入职登记表', 'fields' => ['姓名', '性别'], 'choices' => ['全职', '兼职']], '入职登记表'],
            'certificate' => [['title' => '荣 誉 证 书', 'cert_no' => 'C-2026-001', 'recipient' => '张三 同志：', 'content' => '表现突出，特发此证。'], '荣 誉 证 书'],
            'invitation' => [['company' => '××科技', 'title' => '邀 请 函', 'addressee' => '××先生：', 'body' => ['诚邀您参会。'],
                'schedule' => [['09:00', '开幕', '主会场']]], '邀 请 函'],
            'proposal' => [['title' => '数字化项目方案', 'chapters' => ['背景' => ['行业背景说明。']], 'milestones' => [['一期', '调研', '张三', '2027-01']]], '数字化项目方案'],
            'cover' => [['title' => '年度工作报告', 'subtitle' => '2026年度', 'company' => '××集团'], '年度工作报告'],
            'priceList' => [['company' => '××科技', 'title' => '产 品 价 目 表', 'items' => [['1', '产品A', 'A1', '台', '1200', '1', '现货']]], '产 品 价 目 表'],
        ];
        foreach ($cases as $name => [$data, $needle]) {
            $this->assertTemplate('biz_'.$name, BusinessDocument::$name($data), $needle);
        }
        // Word 门面入口
        Assert::true(Word::business()->binary() !== '', 'Word::business() 门面可用');
    }

    public function testComposableAndReadOnlySave(): void
    {
        $doc = Word::business(['watermark' => '样张'])
            ->commercialHeader('××科技', 'Q-2026-99')
            ->title('组合式商业文档')
            ->infoGrid([['label' => '客户', 'value' => '××集团']])
            ->itemTable([['1', '服务', '1', '800', '800']], ['序号', '项目', '数量', '单价', '金额'])
            ->amountSummary(['total' => '800', 'total_upper' => '捌佰元整'])
            ->stampBlock([['甲方（盖章）：', '乙方（盖章）：']]);

        $path = $this->tmpDir.'/composable.docx';
        $doc->save($path);
        Assert::true(file_exists($path), '商业模板只读落盘成功');
        Assert::same('0444', substr(sprintf('%o', fileperms($path)), -4), '落盘文件权限 0444');
        $parsed = Word::read($path);
        Assert::true(str_contains($parsed['text'], '组合式商业文档'));
        Assert::true(str_contains($parsed['text'], '捌佰元整'));
    }
}
