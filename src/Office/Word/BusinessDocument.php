<?php

/**
 * ============================================================================
 * 商业文档模板生成器（合同 / 报价单 / 发票 / 订单 / 送货单 / 对账单 /
 * 商务函 / 简历 / 登记表 / 证书 / 邀请函 / 方案书 / 封面 / 价目表）
 * ============================================================================
 *
 * 基于 OfficialDocument 的组合式能力构建，复用 Word\Export 的段落、表格、
 * 页眉页脚、水印与分隔线，所有文本自动 XML 转义，二进制输出零服务器临时文件。
 *
 * @package     zxf\Utils\Office\Word
 */

declare(strict_types=1);

namespace zxf\Utils\Office\Word;

use zxf\Utils\Office\Word\Exception\WriteException;

/**
 * 商业模板高层生成器
 */
final class BusinessDocument
{
    /** @var OfficialDocument 公文组合实例 */
    private OfficialDocument $doc;

    /**
     * @param  array<string,mixed>  $config  页面 / 页眉 / 水印 / 文档属性配置
     */
    public function __construct(array $config = [])
    {
        $this->doc = OfficialDocument::make($config);
    }

    /**
     * 创建商业模板构建实例
     */
    public static function make(array $config = []): static
    {
        return new static($config);
    }

    /**
     * 一键生成商务合同（甲乙方信息、条款、签章栏、附件清单）
     */
    public static function contract(array $data): static
    {
        $doc = static::make($data['config'] ?? []);
        $doc->commercialHeader((string) ($data['company'] ?? ''), (string) ($data['doc_number'] ?? ''));
        $doc->title((string) ($data['title'] ?? '商务合同'));
        if (isset($data['subtitle']) && $data['subtitle'] !== '') {
            $doc->subtitle((string) $data['subtitle']);
        }
        $partyA = is_array($data['party_a'] ?? null) ? $data['party_a'] : ['名称' => (string) ($data['party_a'] ?? '')];
        $partyB = is_array($data['party_b'] ?? null) ? $data['party_b'] : ['名称' => (string) ($data['party_b'] ?? '')];
        $doc->partyBlock('甲方', $partyA);
        $doc->partyBlock('乙方', $partyB);
        $clauses = is_array($data['clauses'] ?? null) ? array_values($data['clauses']) : [];
        foreach ($clauses as $index => $clause) {
            $title = is_array($clause) ? (string) ($clause['title'] ?? '') : '';
            $body = is_array($clause) ? ($clause['body'] ?? []) : $clause;
            $doc->heading(($title !== '' ? $title : '第'.($index + 1).'条'), 1);
            $doc->commercialParagraphs($body);
        }
        if (isset($data['amount']) && $data['amount'] !== '') {
            $doc->commercialParagraph('合同总金额：'.(string) $data['amount']
                .(isset($data['amount_upper']) ? '（大写：'.(string) $data['amount_upper'].'）' : ''), OfficialStyle::commercialTotal());
        }
        if (! empty($data['attachments']) && is_array($data['attachments'])) {
            $doc->heading('合同附件', 1);
            foreach (array_values($data['attachments']) as $index => $item) {
                $doc->commercialParagraph(($index + 1).'．'.(string) $item);
            }
        }
        $doc->stampBlock([
            ['甲方（盖章）：', '乙方（盖章）：'],
            ['法定代表人/授权代表：', '法定代表人/授权代表：'],
            ['签订日期：'.(string) ($data['date'] ?? '　　年　　月　　日'), '签订日期：'.(string) ($data['date'] ?? '　　年　　月　　日')],
        ]);

        return $doc;
    }

    /**
     * 一键生成报价单（明细表、税率、折扣、合计与有效期）
     */
    public static function quotation(array $data): static
    {
        $doc = static::make($data['config'] ?? []);
        $doc->commercialHeader((string) ($data['company'] ?? ''), (string) ($data['quote_no'] ?? ''));
        $doc->title((string) ($data['title'] ?? '报 价 单'));
        $doc->infoGrid([
            ['label' => '客户名称', 'value' => (string) ($data['customer'] ?? '')],
            ['label' => '报价日期', 'value' => (string) ($data['date'] ?? '')],
            ['label' => '联系人', 'value' => (string) ($data['contact'] ?? '')],
            ['label' => '有效期至', 'value' => (string) ($data['valid_until'] ?? '')],
        ]);
        $doc->itemTable(
            is_array($data['items'] ?? null) ? $data['items'] : [],
            ['序号', '品名/服务', '规格型号', '数量', '单价', '金额', '备注']
        );
        $doc->amountSummary([
            'subtotal' => $data['subtotal'] ?? null,
            'discount' => $data['discount'] ?? null,
            'tax_rate' => $data['tax_rate'] ?? null,
            'total' => $data['total'] ?? null,
            'total_upper' => $data['total_upper'] ?? null,
        ]);
        if (isset($data['terms']) && $data['terms'] !== '') {
            $doc->heading('报价说明', 1);
            $doc->commercialParagraphs($data['terms']);
        }
        $doc->stampBlock([['报价单位（盖章）：', '客户确认（签字）：'], ['经办人：', '确认日期：']]);

        return $doc;
    }

    /**
     * 一键生成发票 / 收据（购销双方、明细、金额大小写与开票栏）
     */
    public static function invoice(array $data): static
    {
        $doc = static::make($data['config'] ?? []);
        $doc->commercialHeader((string) ($data['company'] ?? ''), (string) ($data['invoice_no'] ?? ''));
        $doc->title((string) ($data['title'] ?? '发 票'));
        $doc->infoGrid([
            ['label' => '购买方', 'value' => (string) ($data['buyer'] ?? '')],
            ['label' => '纳税人识别号', 'value' => (string) ($data['buyer_tax_no'] ?? '')],
            ['label' => '销售方', 'value' => (string) ($data['seller'] ?? '')],
            ['label' => '纳税人识别号', 'value' => (string) ($data['seller_tax_no'] ?? '')],
            ['label' => '开票日期', 'value' => (string) ($data['date'] ?? '')],
            ['label' => '结算方式', 'value' => (string) ($data['payment_method'] ?? '')],
        ]);
        $doc->itemTable(
            is_array($data['items'] ?? null) ? $data['items'] : [],
            ['项目名称', '规格', '单位', '数量', '单价', '金额', '税率']
        );
        $doc->amountSummary([
            'subtotal' => $data['subtotal'] ?? null,
            'tax' => $data['tax'] ?? null,
            'total' => $data['total'] ?? null,
            'total_upper' => $data['total_upper'] ?? null,
        ]);
        $doc->stampBlock([
            ['开票人：', '收款人：'],
            ['复核人：', '销售方（盖章）：'],
        ]);

        return $doc;
    }

    /**
     * 一键生成采购订单（订单号、交期、收货地址与明细）
     */
    public static function purchaseOrder(array $data): static
    {
        $doc = static::make($data['config'] ?? []);
        $doc->commercialHeader((string) ($data['company'] ?? ''), (string) ($data['order_no'] ?? ''));
        $doc->title((string) ($data['title'] ?? '采 购 订 单'));
        $doc->infoGrid([
            ['label' => '供应商', 'value' => (string) ($data['supplier'] ?? '')],
            ['label' => '下单日期', 'value' => (string) ($data['date'] ?? '')],
            ['label' => '交货日期', 'value' => (string) ($data['delivery_date'] ?? '')],
            ['label' => '交货地点', 'value' => (string) ($data['delivery_address'] ?? '')],
        ]);
        $doc->itemTable(
            is_array($data['items'] ?? null) ? $data['items'] : [],
            ['序号', '物料名称', '规格型号', '数量', '单价', '金额', '备注']
        );
        $doc->amountSummary(['total' => $data['total'] ?? null, 'total_upper' => $data['total_upper'] ?? null]);
        if (isset($data['terms']) && $data['terms'] !== '') {
            $doc->heading('订单条款', 1);
            $doc->commercialParagraphs($data['terms']);
        }
        $doc->stampBlock([['采购方（盖章）：', '供应商（盖章）：'], ['经办人：', '确认人：']]);

        return $doc;
    }

    /**
     * 一键生成送货单（含收货签收栏）
     */
    public static function deliveryNote(array $data): static
    {
        $doc = static::make($data['config'] ?? []);
        $doc->commercialHeader((string) ($data['company'] ?? ''), (string) ($data['note_no'] ?? ''));
        $doc->title((string) ($data['title'] ?? '送 货 单'));
        $doc->infoGrid([
            ['label' => '收货单位', 'value' => (string) ($data['customer'] ?? '')],
            ['label' => '送货日期', 'value' => (string) ($data['date'] ?? '')],
            ['label' => '收货地址', 'value' => (string) ($data['address'] ?? '')],
            ['label' => '运输方式', 'value' => (string) ($data['shipping'] ?? '')],
        ]);
        $doc->itemTable(
            is_array($data['items'] ?? null) ? $data['items'] : [],
            ['序号', '货物名称', '规格', '单位', '数量', '单价', '金额']
        );
        $doc->amountSummary(['total' => $data['total'] ?? null, 'total_upper' => $data['total_upper'] ?? null]);
        $doc->stampBlock([
            ['送货人：', '收货人（签字）：'],
            ['送货单位（盖章）：', '收货日期：　　年　　月　　日'],
        ]);

        return $doc;
    }

    /**
     * 一键生成对账单（期初、本期发生、期末与差异确认）
     */
    public static function statement(array $data): static
    {
        $doc = static::make($data['config'] ?? []);
        $doc->commercialHeader((string) ($data['company'] ?? ''), (string) ($data['statement_no'] ?? ''));
        $doc->title((string) ($data['title'] ?? '往 来 对 账 单'));
        $doc->infoGrid([
            ['label' => '对账单位', 'value' => (string) ($data['counterparty'] ?? '')],
            ['label' => '对账期间', 'value' => (string) ($data['period'] ?? '')],
            ['label' => '期初余额', 'value' => (string) ($data['opening_balance'] ?? '')],
            ['label' => '期末余额', 'value' => (string) ($data['closing_balance'] ?? '')],
        ]);
        $doc->itemTable(
            is_array($data['items'] ?? null) ? $data['items'] : [],
            ['日期', '凭证号', '摘要', '借方发生额', '贷方发生额', '余额', '备注']
        );
        if (isset($data['note']) && $data['note'] !== '') {
            $doc->commercialParagraph('核对说明：'.(string) $data['note']);
        }
        $doc->stampBlock([
            ['我方（盖章）：', '对方（盖章）：'],
            ['对账人：', '对账人：'],
            ['日期：', '日期：'],
        ]);

        return $doc;
    }

    /**
     * 一键生成商务函件（公司抬头、函号、称谓、正文、附件与落款）
     */
    public static function businessLetter(array $data): static
    {
        $doc = static::make($data['config'] ?? []);
        $doc->commercialHeader((string) ($data['company'] ?? ''), (string) ($data['doc_number'] ?? ''));
        $doc->title((string) ($data['title'] ?? '商 务 函'));
        if (isset($data['addressee']) && $data['addressee'] !== '') {
            $doc->commercialParagraph((string) $data['addressee'], OfficialStyle::commercialLabel());
        }
        $doc->commercialParagraphs($data['body'] ?? []);
        if (isset($data['closing']) && $data['closing'] !== '') {
            $doc->commercialParagraph((string) $data['closing']);
        }
        if (! empty($data['attachments']) && is_array($data['attachments'])) {
            $doc->commercialParagraph('附件：'.implode('、', array_map('strval', $data['attachments'])));
        }
        if (isset($data['issuer']) && $data['issuer'] !== '') {
            $doc->paragraph((string) $data['issuer'], OfficialStyle::commercialSignature());
            $doc->paragraph((string) ($data['date'] ?? ''), OfficialStyle::commercialSignature(['space_before' => 0]));
        }
        if (isset($data['contact']) && $data['contact'] !== '') {
            $doc->commercialParagraph('联系人：'.(string) $data['contact'], OfficialStyle::commercialBody(['space_before' => 120]));
        }

        return $doc;
    }

    /**
     * 一键生成个人简历（基本信息、求职意向、教育、工作、技能）
     */
    public static function resume(array $data): static
    {
        $doc = static::make($data['config'] ?? []);
        $doc->title((string) ($data['title'] ?? '个 人 简 历'));
        $doc->infoGrid([
            ['label' => '姓名', 'value' => (string) ($data['name'] ?? '')],
            ['label' => '性别', 'value' => (string) ($data['gender'] ?? '')],
            ['label' => '出生年月', 'value' => (string) ($data['birthday'] ?? '')],
            ['label' => '联系电话', 'value' => (string) ($data['phone'] ?? '')],
            ['label' => '电子邮箱', 'value' => (string) ($data['email'] ?? '')],
            ['label' => '现居地', 'value' => (string) ($data['location'] ?? '')],
        ]);
        $sections = [
            'education' => '教育背景',
            'experience' => '工作经历',
            'projects' => '项目经验',
            'skills' => '专业技能',
            'certificates' => '证书与荣誉',
            'summary' => '自我评价',
        ];
        foreach ($sections as $key => $label) {
            if (empty($data[$key])) {
                continue;
            }
            $doc->heading((string) ($data[$key.'_title'] ?? $label), 1);
            $doc->commercialParagraphs($data[$key]);
        }

        return $doc;
    }

    /**
     * 一键生成入职 / 报名登记表（下划线填空 + 勾选项 + 签核栏）
     */
    public static function applicationForm(array $data): static
    {
        $doc = static::make($data['config'] ?? []);
        $doc->title((string) ($data['title'] ?? '入职登记表'));
        if (isset($data['intro']) && $data['intro'] !== '') {
            $doc->commercialParagraph((string) $data['intro']);
        }
        $fields = is_array($data['fields'] ?? null) && $data['fields'] !== []
            ? $data['fields']
            : ['姓名', '性别', '出生日期', '身份证号', '联系电话', '电子邮箱', '现住址', '紧急联系人'];
        $doc->fillRows($fields, is_array($data['values'] ?? null) ? $data['values'] : []);
        foreach ((array) ($data['sections'] ?? []) as $heading => $lines) {
            $doc->heading((string) $heading, 1);
            $doc->commercialParagraphs($lines);
        }
        if (! empty($data['choices']) && is_array($data['choices'])) {
            $doc->checkboxLine((string) ($data['choice_label'] ?? '请选择：'), $data['choices'], [
                'checked' => $data['checked'] ?? null,
                'style' => OfficialStyle::commercialBody(['indent_first' => 0]),
            ]);
        }
        $doc->signatureBlock(is_array($data['signatures'] ?? null) ? $data['signatures'] : ['本人签字', '审核人', '日期'], [
            'mode' => 'underline',
            'style' => OfficialStyle::commercialBody(['indent_first' => 0]),
        ]);

        return $doc;
    }

    /**
     * 一键生成证书 / 荣誉证书（带边框、编号、授予内容与签章）
     */
    public static function certificate(array $data): static
    {
        $doc = static::make(array_merge([
            'page' => ['orientation' => 'landscape'],
            'page_number' => false,
        ], is_array($data['config'] ?? null) ? $data['config'] : []));
        $doc->export()->setPageBorders([
            'top' => ['val' => 'double', 'size' => 18, 'color' => 'B8860B', 'space' => 24],
            'left' => ['val' => 'double', 'size' => 18, 'color' => 'B8860B', 'space' => 24],
            'bottom' => ['val' => 'double', 'size' => 18, 'color' => 'B8860B', 'space' => 24],
            'right' => ['val' => 'double', 'size' => 18, 'color' => 'B8860B', 'space' => 24],
        ]);
        $doc->paragraph((string) ($data['title'] ?? '荣 誉 证 书'), OfficialStyle::coverTitle([
            'color' => 'B8860B',
            'space_before' => 1200,
            'font_size' => OfficialStyle::fontSize('一号'),
        ]));
        if (isset($data['cert_no']) && $data['cert_no'] !== '') {
            $doc->paragraph('证书编号：'.(string) $data['cert_no'], OfficialStyle::commercialSubtitle([
                'align' => 'right',
                'space_after' => 480,
            ]));
        }
        $doc->paragraph((string) ($data['recipient'] ?? ''), OfficialStyle::commercialBody([
            'font_size' => OfficialStyle::fontSize('小二'),
            'align' => 'left',
            'indent_first' => '4em',
            'space_after' => 240,
        ]));
        $doc->paragraph((string) ($data['content'] ?? ''), OfficialStyle::commercialBody([
            'font_size' => OfficialStyle::fontSize('小二'),
            'indent_first' => '2em',
            'line_multiple' => 2.0,
        ]));
        if (isset($data['issuer']) && $data['issuer'] !== '') {
            $doc->paragraph((string) $data['issuer'], OfficialStyle::commercialSignature([
                'font_size' => OfficialStyle::fontSize('三号'),
                'space_before' => 600,
            ]));
        }
        if (isset($data['date']) && $data['date'] !== '') {
            $doc->paragraph((string) $data['date'], OfficialStyle::commercialSignature([
                'font_size' => OfficialStyle::fontSize('三号'),
                'space_before' => 0,
            ]));
        }

        return $doc;
    }

    /**
     * 一键生成邀请函 / 请柬（含回执与日程表）
     */
    public static function invitation(array $data): static
    {
        $doc = static::make($data['config'] ?? []);
        $doc->commercialHeader((string) ($data['company'] ?? ''));
        $doc->title((string) ($data['title'] ?? '邀 请 函'));
        if (isset($data['addressee']) && $data['addressee'] !== '') {
            $doc->commercialParagraph((string) $data['addressee'], OfficialStyle::commercialLabel());
        }
        $doc->commercialParagraphs($data['body'] ?? []);
        $schedule = is_array($data['schedule'] ?? null) ? array_values($data['schedule']) : [];
        if ($schedule !== []) {
            $doc->heading('活动日程', 1);
            $rows = [['时间', '议程', '地点 / 主讲']];
            foreach ($schedule as $item) {
                $rows[] = is_array($item) ? array_values($item) : [(string) $item];
            }
            $doc->commercialTable($rows);
        }
        $doc->infoGrid([
            ['label' => '活动时间', 'value' => (string) ($data['time'] ?? '')],
            ['label' => '活动地点', 'value' => (string) ($data['place'] ?? '')],
            ['label' => '联系方式', 'value' => (string) ($data['contact'] ?? '')],
            ['label' => '回执截止', 'value' => (string) ($data['deadline'] ?? '')],
        ]);
        if (isset($data['issuer']) && $data['issuer'] !== '') {
            $doc->paragraph((string) $data['issuer'], OfficialStyle::commercialSignature());
            $doc->paragraph((string) ($data['date'] ?? ''), OfficialStyle::commercialSignature(['space_before' => 0]));
        }

        return $doc;
    }

    /**
     * 一键生成商业计划书 / 项目方案（目录式章节 + 里程碑表）
     */
    public static function proposal(array $data): static
    {
        $doc = static::make($data['config'] ?? []);
        $doc->coverBlock((string) ($data['title'] ?? '项目方案书'), (string) ($data['subtitle'] ?? ''), [
            'company' => (string) ($data['company'] ?? ''),
            'date' => (string) ($data['date'] ?? ''),
        ]);
        foreach ((array) ($data['chapters'] ?? []) as $heading => $body) {
            $doc->heading((string) $heading, 1);
            $doc->commercialParagraphs($body);
        }
        if (! empty($data['milestones']) && is_array($data['milestones'])) {
            $doc->heading('实施计划', 1);
            $rows = [['阶段', '任务', '责任人', '完成时间']];
            foreach (array_values($data['milestones']) as $item) {
                $rows[] = is_array($item) ? array_values($item) : [(string) $item];
            }
            $doc->commercialTable($rows);
        }
        if (! empty($data['budget']) && is_array($data['budget'])) {
            $doc->heading('预算明细', 1);
            $rows = [['项目', '金额', '说明']];
            foreach (array_values($data['budget']) as $item) {
                $rows[] = is_array($item) ? array_values($item) : [(string) $item];
            }
            $doc->commercialTable($rows);
        }

        return $doc;
    }

    /**
     * 一键生成封面（标题、副标题、单位、日期，自动分页）
     */
    public static function cover(array $data): static
    {
        $doc = static::make($data['config'] ?? []);
        $doc->coverBlock(
            (string) ($data['title'] ?? '文档标题'),
            (string) ($data['subtitle'] ?? ''),
            [
                'company' => (string) ($data['company'] ?? ''),
                'author' => (string) ($data['author'] ?? ''),
                'date' => (string) ($data['date'] ?? ''),
            ]
        );

        return $doc;
    }

    /**
     * 一键生成价目表（分类明细与说明）
     */
    public static function priceList(array $data): static
    {
        $doc = static::make($data['config'] ?? []);
        $doc->commercialHeader((string) ($data['company'] ?? ''), (string) ($data['doc_number'] ?? ''));
        $doc->title((string) ($data['title'] ?? '产 品 价 目 表'));
        $doc->commercialSubtitle('生效日期：'.(string) ($data['date'] ?? ''));
        $doc->itemTable(
            is_array($data['items'] ?? null) ? $data['items'] : [],
            ['序号', '产品名称', '规格型号', '单位', '单价（¥）', '起订量', '备注']
        );
        if (isset($data['terms']) && $data['terms'] !== '') {
            $doc->heading('价格说明', 1);
            $doc->commercialParagraphs($data['terms']);
        }

        return $doc;
    }

    /**
     * 公司抬头 + 单据编号行
     */
    public function commercialHeader(string $company, string $docNumber = ''): static
    {
        if ($company !== '') {
            $this->doc->paragraph($company, OfficialStyle::letterhead([
                'font_size' => OfficialStyle::fontSize('二号'),
                'space_after' => 60,
            ]));
        }
        if ($docNumber !== '') {
            $this->doc->paragraph('编号：'.$docNumber, OfficialStyle::commercialSubtitle(['align' => 'right']));
        }
        $this->doc->horizontalRule([
            'color' => '1F3864',
            'style' => 'single',
            'size' => 12,
            'space_before' => 40,
            'space_after' => 160,
        ]);

        return $this;
    }

    /**
     * 商业标题（commercialTitle 预设）
     */
    public function title(string $text, array $options = []): static
    {
        $this->doc->paragraph($text, OfficialStyle::commercialTitle($options));

        return $this;
    }

    /**
     * 商业副标题
     */
    public function subtitle(string $text, array $options = []): static
    {
        $this->doc->paragraph($text, OfficialStyle::commercialSubtitle($options));

        return $this;
    }

    /**
     * 商业副标题（别名，供模板内部调用）
     */
    public function commercialSubtitle(string $text, array $options = []): static
    {
        return $this->subtitle($text, $options);
    }

    /**
     * 商业小标题
     */
    public function heading(string $text, int $level = 1): static
    {
        $this->doc->paragraph($text, OfficialStyle::commercialHeading([
            'font_size' => $level <= 1 ? OfficialStyle::fontSize('四号') : OfficialStyle::fontSize('小四'),
        ]));

        return $this;
    }

    /**
     * 商业正文（字符串按换行拆分）
     */
    public function commercialParagraphs(string|array $paragraphs, array $options = []): static
    {
        if (is_string($paragraphs)) {
            $paragraphs = preg_split('/\R/u', $paragraphs) ?: [$paragraphs];
        }
        foreach ($paragraphs as $paragraph) {
            $this->doc->paragraph((string) $paragraph, OfficialStyle::commercialBody($options));
        }

        return $this;
    }

    /**
     * 单段商业正文
     */
    public function commercialParagraph(string $text, array $options = []): static
    {
        $this->doc->paragraph($text, OfficialStyle::commercialBody($options));

        return $this;
    }

    /**
     * 通用段落（底层透传）
     */
    public function paragraph(string $text, array $options = []): static
    {
        $this->doc->paragraph($text, $options);

        return $this;
    }

    /**
     * 合同当事方信息区块
     */
    public function partyBlock(string $label, array $fields): static
    {
        $this->doc->paragraph($label, OfficialStyle::commercialHeading(['space_before' => 120]));
        foreach ($fields as $key => $value) {
            $this->doc->paragraph(
                (is_string($key) ? $key.'：' : '').(is_array($value) ? implode('、', array_map('strval', $value)) : (string) $value),
                OfficialStyle::commercialBody(['indent_first' => '2em'])
            );
        }

        return $this;
    }

    /**
     * 双列信息网格（标签加粗 + 值，空白可手写）
     */
    public function infoGrid(array $fields, array $options = []): static
    {
        $rows = [];
        foreach (array_chunk(array_values($fields), 2) as $chunk) {
            $row = [];
            foreach ($chunk as $field) {
                $label = is_array($field) ? (string) ($field['label'] ?? '') : (string) $field;
                $value = is_array($field) ? (string) ($field['value'] ?? '') : '';
                $row[] = ['text' => $label, 'bold' => true, 'bg' => 'F2F5FA', 'align' => 'center'];
                $row[] = $value !== '' ? ['text' => $value, 'align' => 'left'] : ['text' => '　　　　　　　　　　', 'align' => 'left'];
            }
            if (count($row) === 2) {
                $row[] = '';
                $row[] = '';
            }
            $rows[] = $row;
        }
        if ($rows === []) {
            return $this;
        }
        $this->doc->table($rows, array_merge([
            'header' => false,
            'font_size' => OfficialStyle::fontSize('五号'),
            'widths' => array_fill(0, 4, 2211),
            'row_heights' => array_fill(0, count($rows), 440),
        ], $options));

        return $this;
    }

    /**
     * 明细表：自动适配关联数组键名与列标题
     */
    public function itemTable(array $items, array $headers = [], array $options = []): static
    {
        if ($headers !== []) {
            $rows = [$headers];
        } else {
            $rows = [];
        }
        foreach (array_values($items) as $item) {
            $rows[] = is_array($item) ? array_values($item) : [(string) $item];
        }
        if ($rows === []) {
            return $this;
        }
        $this->doc->table($rows, array_merge(OfficialStyle::commercialTable(), $options));

        return $this;
    }

    /**
     * 金额汇总（小计 / 折扣 / 税额 / 合计 / 大写）
     */
    public function amountSummary(array $data): static
    {
        $lines = [];
        if (($data['subtotal'] ?? null) !== null && $data['subtotal'] !== '') {
            $lines[] = '小计：'.(string) $data['subtotal'];
        }
        if (($data['discount'] ?? null) !== null && $data['discount'] !== '') {
            $lines[] = '折扣：'.(string) $data['discount'];
        }
        if (($data['tax'] ?? null) !== null && $data['tax'] !== '') {
            $lines[] = '税额：'.(string) $data['tax'];
        }
        if (($data['tax_rate'] ?? null) !== null && $data['tax_rate'] !== '') {
            $lines[] = '税率：'.(string) $data['tax_rate'];
        }
        if (($data['total'] ?? null) !== null && $data['total'] !== '') {
            $lines[] = '合计：'.(string) $data['total'];
        }
        if (($data['total_upper'] ?? null) !== null && $data['total_upper'] !== '') {
            $lines[] = '金额大写：'.(string) $data['total_upper'];
        }
        foreach ($lines as $index => $line) {
            $isTotal = str_starts_with($line, '合计') || str_starts_with($line, '金额大写');
            $this->doc->paragraph($line, OfficialStyle::commercialTotal([
                'space_before' => $isTotal && $index > 0 ? 60 : 100,
            ]));
        }

        return $this;
    }

    /**
     * 双列盖章签字表（每子数组为一行左右两栏内容）
     */
    public function stampBlock(array $rows): static
    {
        $tableRows = [];
        foreach ($rows as $row) {
            $tableRows[] = [(string) ($row[0] ?? ''), (string) ($row[1] ?? '')];
        }
        if ($tableRows === []) {
            return $this;
        }
        $this->doc->paragraph('', OfficialStyle::commercialBody(['space_after' => 120]));
        $this->doc->table($tableRows, array_merge(OfficialStyle::commercialTable(), [
            'header' => false,
            'align' => 'left',
            'widths' => [4422, 4422],
            'row_heights' => array_fill(0, count($tableRows), 620),
        ]));

        return $this;
    }

    /**
     * 填空行：标签 + 下划线空格
     */
    public function fillRows(array $labels, array $values = []): static
    {
        $rows = [];
        foreach (array_chunk(array_values($labels), 2) as $chunk) {
            $row = [];
            foreach ($chunk as $label) {
                $value = (string) ($values[$label] ?? '');
                $row[] = ['text' => (string) $label, 'bold' => true, 'align' => 'center', 'bg' => 'F2F5FA'];
                $row[] = $value !== ''
                    ? ['text' => $value, 'align' => 'left']
                    : ['text' => str_repeat(' ', 22), 'underline' => 'single', 'align' => 'left'];
            }
            if (count($row) === 2) {
                $row[] = '';
                $row[] = '';
            }
            $rows[] = $row;
        }
        if ($rows === []) {
            return $this;
        }
        $this->doc->table($rows, [
            'header' => false,
            'font_size' => OfficialStyle::fontSize('五号'),
            'widths' => array_fill(0, 4, 2211),
            'row_heights' => array_fill(0, count($rows), 460),
        ]);

        return $this;
    }

    /**
     * 封面内容块，自动分页进入正文
     */
    public function coverBlock(string $title, string $subtitle = '', array $options = []): static
    {
        $this->doc->paragraph($title, OfficialStyle::coverTitle());
        if ($subtitle !== '') {
            $this->doc->paragraph($subtitle, OfficialStyle::coverSubtitle());
        }
        foreach (['company', 'author', 'date'] as $key) {
            if (isset($options[$key]) && $options[$key] !== '') {
                $this->doc->paragraph((string) $options[$key], OfficialStyle::commercialSubtitle([
                    'font_size' => OfficialStyle::fontSize('三号'),
                    'space_after' => 200,
                ]));
            }
        }
        $this->doc->pageBreak();

        return $this;
    }

    /**
     * 勾选框行
     */
    public function checkboxLine(string $label, array $choices, array $options = []): static
    {
        $this->doc->checkboxLine($label, $choices, array_merge([
            'style' => OfficialStyle::commercialBody(['indent_first' => 0]),
        ], $options));

        return $this;
    }

    /**
     * 签字栏
     */
    public function signatureBlock(array $labels = ['填报人', '审核人', '填报日期'], array $options = []): static
    {
        $this->doc->signatureBlock($labels, array_merge([
            'style' => OfficialStyle::commercialBody(['indent_first' => 0]),
        ], $options));

        return $this;
    }

    /**
     * 商业表格（底层透传）
     */
    public function commercialTable(array $rows, array $options = []): static
    {
        $this->doc->table($rows, array_merge(OfficialStyle::commercialTable(), $options));

        return $this;
    }

    /**
     * 获取底层 Export 实例
     */
    public function export(): Export
    {
        return $this->doc->export();
    }

    /**
     * 获取内部 OfficialDocument 实例
     */
    public function document(): OfficialDocument
    {
        return $this->doc;
    }

    /**
     * 生成 docx 二进制（零临时文件）
     */
    public function binary(): string
    {
        return $this->doc->binary();
    }

    /**
     * 保存到服务器（0444 只读）
     */
    public function save(string $filePath): int
    {
        return $this->doc->save($filePath);
    }

    /**
     * 浏览器响应对象
     */
    public function response(string $fileName = '商业文档.docx', bool $inline = false): object
    {
        $binary = $this->binary();
        if ($binary === '') {
            throw new WriteException('商业模板内容为空，无法生成文档');
        }

        return Response::make($binary, $fileName, Export::MIME_DOCX, $inline ? 'inline' : 'attachment');
    }

    /**
     * 直接触发浏览器下载
     */
    public function download(string $fileName = '商业文档.docx'): void
    {
        $this->response($fileName, false)->send();
    }
}
