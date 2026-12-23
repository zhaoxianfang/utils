<?php

/**
 * ============================================================================
 * 公文与表单模板生成器（红头文件 / 通知书 / 汇报表 / 公函 / 纪要 / 填空模板）
 * ============================================================================
 *
 * 基于 Word\Export 与 OfficialStyle 构建，提供两套使用方式：
 * 1) 一键工厂：OfficialDocument::redHeader($data)->download('红头文件.docx')
 * 2) 组合式构建：OfficialDocument::make()->redHeader(...)->title(...)->body(...)->binary()
 *
 * 所有文本由底层自动 XML 转义；填空下划线由带 underline 的空格 run 生成，
 * 支持「下划线空格」「手写空白」「虚线空格」「表格空白格」「□ 勾选项」等形态。
 *
 * @package     zxf\Utils\Office\Word
 */

declare(strict_types=1);

namespace zxf\Utils\Office\Word;

use zxf\Utils\Office\Word\Exception\WriteException;

/**
 * 公文与内容模板高层生成器
 */
final class OfficialDocument
{
    /** @var Export 底层 Word 导出器 */
    private Export $export;

    /** @var array<string,mixed> 全局配置 */
    private array $config;

    /**
     * @param  array<string,mixed>  $config  可选：page / page_number / watermark / properties / red_line / table
     */
    public function __construct(array $config = [])
    {
        $this->config = $config;
        $this->export = new Export;
        $page = OfficialStyle::page(isset($config['page']) && is_array($config['page']) ? $config['page'] : []);
        $this->export->setPage(
            $page['size'],
            (string) ($page['orientation'] ?? 'portrait'),
            (array) ($page['margins'] ?? []),
            (int) ($page['columns'] ?? 1),
            $page['column_space'] ?? 720
        );
        if (isset($page['borders']) && is_array($page['borders'])) {
            $this->export->setPageBorders($page['borders']);
        }
        if (isset($page['vertical_align'])) {
            $this->export->setPageVerticalAlign((string) $page['vertical_align']);
        }
        if (! array_key_exists('page_number', $config) || $config['page_number'] !== false) {
            $pageNumber = is_array($config['page_number'] ?? null) ? $config['page_number'] : [];
            $this->export->setFooter(OfficialStyle::pageNumberFooter($pageNumber));
        }
        if (isset($config['properties']) && is_array($config['properties'])) {
            $this->export->setProperties($config['properties']);
        }
        if (isset($config['watermark']) && ($config['watermark'] === true || is_array($config['watermark']) || is_string($config['watermark']))) {
            $this->export->setWatermark(is_array($config['watermark']) || is_string($config['watermark']) ? $config['watermark'] : ['text' => '内部资料']);
        }
    }

    /**
     * 创建组合式构建实例
     */
    public static function make(array $config = []): static
    {
        return new static($config);
    }

    /**
     * 一键生成红头文件（含发文机关标志、发文字号、红色分隔线、红色/黑色标题、版记）
     *
     * @param  array<string,mixed>  $data
     */
    public static function redHeader(array $data): static
    {
        $doc = static::make($data['config'] ?? []);
        $doc->redHeaderBlock(
            (string) ($data['agency'] ?? ''),
            (string) ($data['doc_number'] ?? ''),
            [
                'signer' => $data['signer'] ?? null,
                'line' => $data['red_line'] ?? null,
            ]
        );
        $doc->title((string) ($data['title'] ?? ''));
        if (isset($data['subtitle']) && $data['subtitle'] !== '') {
            $doc->subtitle((string) $data['subtitle']);
        }
        if (isset($data['addressee']) && $data['addressee'] !== '') {
            $doc->addressee((string) $data['addressee']);
        }
        $doc->bodyParagraphs($data['body'] ?? []);
        if (! empty($data['attachments']) && is_array($data['attachments'])) {
            $doc->attachments($data['attachments']);
        }
        if (isset($data['seal']) && $data['seal'] !== false) {
            $doc->seal(is_string($data['seal']) ? $data['seal'] : '（印章）', ['lines' => (int) ($data['seal_lines'] ?? 1)]);
        }
        if (isset($data['issuer']) && $data['issuer'] !== '') {
            $doc->signature((string) $data['issuer'], (string) ($data['date'] ?? ''));
        }
        if (isset($data['annotation']) && $data['annotation'] !== '') {
            $doc->annotation((string) $data['annotation']);
        }
        if (isset($data['copy_to']) && $data['copy_to'] !== '') {
            $doc->distribution([
                'copy_to' => (string) $data['copy_to'],
                'print_issuer' => (string) ($data['print_issuer'] ?? ''),
                'print_date' => (string) ($data['print_date'] ?? ''),
            ]);
        }

        return $doc;
    }

    /**
     * 一键生成通知书（可选附带回执联）
     */
    public static function notice(array $data): static
    {
        $doc = static::make($data['config'] ?? []);
        $title = (string) ($data['title'] ?? '通知');
        $doc->title((isset($data['agency']) && $data['agency'] !== '' ? $data['agency'].'关于' : '').$title);
        if (isset($data['doc_number']) && $data['doc_number'] !== '') {
            $doc->paragraph((string) $data['doc_number'], OfficialStyle::docNumber(['space_after' => 200]));
        }
        if (isset($data['addressee']) && $data['addressee'] !== '') {
            $doc->addressee((string) $data['addressee']);
        }
        $doc->bodyParagraphs($data['body'] ?? []);
        if (! empty($data['requirements']) && is_array($data['requirements'])) {
            foreach (array_values($data['requirements']) as $index => $text) {
                $doc->heading(($index + 1).'．'.(string) $text, 3);
            }
        }
        if (! empty($data['attachments']) && is_array($data['attachments'])) {
            $doc->attachments($data['attachments']);
        }
        if (isset($data['issuer']) && $data['issuer'] !== '') {
            $doc->signature((string) $data['issuer'], (string) ($data['date'] ?? ''));
        }
        if (isset($data['contact']) && $data['contact'] !== '') {
            $doc->annotation('（联系人：'.(string) $data['contact'].'）');
        }
        if (! empty($data['receipt'])) {
            $doc->pageBreak();
            $doc->title('回　执', ['font_size' => OfficialStyle::fontSize('三号')]);
            $doc->body('请于'.(string) ($data['deadline'] ?? '     年   月   日').'前将本回执反馈至指定联系人。');
            $doc->blankLines(2, ['mode' => 'space', 'chars' => 36]);
            $doc->checkboxLine('是否参加：', ['是', '否']);
            $doc->fillLine('经办人签字', 14);
            $doc->fillLine('联系电话', 20);
            $doc->fillLine('反馈日期', 8, '年', ['suffix_after' => '月', 'extra_blank' => 4, 'extra_suffix' => '日']);
        }

        return $doc;
    }

    /**
     * 一键生成汇报表（含填报信息、数据表、合计行、说明与签字栏）
     */
    public static function report(array $data): static
    {
        $doc = static::make($data['config'] ?? []);
        $doc->title((string) ($data['title'] ?? '工作汇报表'));
        if (isset($data['unit']) || isset($data['period'])) {
            $doc->fillLine('填报单位', 26, (string) ($data['unit'] ?? ''), ['label_separator' => '：']);
            $doc->fillLine('统计周期', 22, (string) ($data['period'] ?? ''), ['label_separator' => '：']);
        }
        $headers = is_array($data['headers'] ?? null) ? array_values($data['headers']) : [];
        $rows = is_array($data['rows'] ?? null) ? array_values($data['rows']) : [];
        if ($headers !== []) {
            $tableRows = [$headers];
            foreach ($rows as $row) {
                $tableRows[] = is_array($row) ? array_values($row) : [(string) $row];
            }
            if (! empty($data['totals']) && is_array($data['totals'])) {
                $tableRows[] = array_values($data['totals']);
            }
            $doc->table($tableRows, is_array($data['table'] ?? null) ? $data['table'] : []);
        }
        if (isset($data['summary']) && $data['summary'] !== '') {
            $doc->heading('填报说明', 2);
            $doc->bodyParagraphs($data['summary']);
        }
        if (! empty($data['signatures'])) {
            $doc->blankLines(1, ['mode' => 'space', 'chars' => 30]);
            $doc->signatureBlock(is_array($data['signatures']) ? $data['signatures'] : ['填报人', '审核人', '填报日期']);
        }
        if (isset($data['date']) && $data['date'] !== '') {
            $doc->paragraph((string) $data['date'], OfficialStyle::signature(['space_before' => 160]));
        }

        return $doc;
    }

    /**
     * 一键生成内容模板（下划线空格 / 手写留白 / 勾选框 / 填写表格）
     */
    public static function blankTemplate(array $data): static
    {
        $doc = static::make($data['config'] ?? []);
        $doc->title((string) ($data['title'] ?? '信息登记表'));
        if (isset($data['subtitle']) && $data['subtitle'] !== '') {
            $doc->subtitle((string) $data['subtitle']);
        }
        if (isset($data['intro']) && $data['intro'] !== '') {
            $doc->body((string) $data['intro']);
        }
        if (! empty($data['fields']) && is_array($data['fields'])) {
            $doc->fillGrid($data['fields'], is_array($data['fields_options'] ?? null) ? $data['fields_options'] : []);
        }
        foreach ((array) ($data['sections'] ?? []) as $section) {
            if (! is_array($section)) {
                $doc->heading((string) $section, 2);

                continue;
            }
            if (isset($section['heading'])) {
                $doc->heading((string) $section['heading'], (int) ($section['level'] ?? 2));
            }
            foreach ((array) ($section['lines'] ?? []) as $line) {
                if (is_array($line)) {
                    $doc->fillLine(
                        (string) ($line['label'] ?? ''),
                        (int) ($line['blank'] ?? 12),
                        (string) ($line['suffix'] ?? ''),
                        ['mode' => $line['mode'] ?? 'underline', 'label_separator' => $line['separator'] ?? '：']
                    );
                } else {
                    $doc->fillLine((string) $line, 14);
                }
            }
            if (isset($section['choices']) && is_array($section['choices'])) {
                $doc->checkboxLine((string) ($section['choice_label'] ?? '请选择：'), $section['choices'], [
                    'checked' => $section['checked'] ?? null,
                ]);
            }
            if (isset($section['blank_rows'])) {
                $doc->blankLines((int) $section['blank_rows'], [
                    'mode' => $section['blank_mode'] ?? 'underline',
                    'chars' => (int) ($section['blank_chars'] ?? 40),
                ]);
            }
        }
        if (! empty($data['checkboxes']) && is_array($data['checkboxes'])) {
            $doc->checkboxLine((string) ($data['choice_label'] ?? ''), $data['checkboxes'], ['checked' => $data['checked'] ?? null]);
        }
        if (isset($data['handwrite_lines'])) {
            $doc->blankLines((int) $data['handwrite_lines'], [
                'mode' => $data['handwrite_mode'] ?? 'underline',
                'chars' => (int) ($data['handwrite_chars'] ?? 40),
                'label' => (string) ($data['handwrite_label'] ?? ''),
            ]);
        }
        if (isset($data['footer_note']) && $data['footer_note'] !== '') {
            $doc->annotation((string) $data['footer_note']);
        }
        if (! empty($data['signature_labels'])) {
            $doc->signatureBlock($data['signature_labels']);
        }

        return $doc;
    }

    /**
     * 一键生成公函（函件格式）
     */
    public static function officialLetter(array $data): static
    {
        $doc = static::make($data['config'] ?? []);
        $doc->redHeaderBlock((string) ($data['agency'] ?? ''), (string) ($data['doc_number'] ?? ''), [
            'signer' => $data['signer'] ?? null,
        ]);
        $doc->title((string) ($data['title'] ?? '关于××事项的函'));
        $doc->addressee((string) ($data['addressee'] ?? ''));
        $doc->bodyParagraphs($data['body'] ?? []);
        if (isset($data['closing']) && $data['closing'] !== '') {
            $doc->paragraph((string) $data['closing'], OfficialStyle::body(['space_before' => 80]));
        }
        if (isset($data['issuer']) && $data['issuer'] !== '') {
            $doc->signature((string) $data['issuer'], (string) ($data['date'] ?? ''));
        }
        if (isset($data['contact']) && $data['contact'] !== '') {
            $doc->annotation('（联系人：'.(string) $data['contact'].'）');
        }

        return $doc;
    }

    /**
     * 一键生成会议纪要（含会议要素表与议定事项）
     */
    public static function minutes(array $data): static
    {
        $doc = static::make($data['config'] ?? []);
        $doc->title((string) ($data['title'] ?? '会议纪要'));
        $fields = [];
        foreach (['time' => '时　　间', 'place' => '地　　点', 'host' => '主 持 人',
            'attendees' => '出席人员', 'absent' => '缺席人员', 'recorder' => '记 录 人'] as $key => $label) {
            if (isset($data[$key])) {
                $fields[] = ['label' => $label, 'value' => (string) $data[$key]];
            }
        }
        if ($fields !== []) {
            $doc->fillGrid($fields, ['pairs_per_row' => 1, 'blank_chars' => 24]);
        }
        $doc->bodyParagraphs($data['body'] ?? []);
        if (! empty($data['decisions']) && is_array($data['decisions'])) {
            $doc->heading('会议议定事项', 2);
            foreach (array_values($data['decisions']) as $index => $text) {
                $doc->body(($index + 1).'．'.(string) $text);
            }
        }
        if (isset($data['issuer']) && $data['issuer'] !== '') {
            $doc->signature((string) $data['issuer'], (string) ($data['date'] ?? ''));
        }
        if (isset($data['copy_to']) && $data['copy_to'] !== '') {
            $doc->distribution(['copy_to' => (string) $data['copy_to']]);
        }

        return $doc;
    }

    /**
     * 一键生成联合发文红头（多机关并列标志 + 联合发文字号 + 会签栏）
     */
    public static function jointRedHeader(array $data): static
    {
        $doc = static::make(is_array($data['config'] ?? null) ? $data['config'] : []);
        $agencies = self::agencyList($data['agencies'] ?? $data['agency'] ?? []);
        if ($agencies !== []) {
            $agencyStyle = is_array($data['agency_style'] ?? null) ? $data['agency_style'] : [];
            foreach ($agencies as $agency) {
                $doc->paragraph($agency, OfficialStyle::redHeaderJoint($agencyStyle));
            }
        }
        $docNumber = (string) ($data['doc_number'] ?? '');
        if ($docNumber !== '') {
            $doc->paragraph($docNumber, OfficialStyle::docNumber(is_array($data['doc_number_style'] ?? null) ? $data['doc_number_style'] : []));
        }
        if (($data['red_line'] ?? null) !== false) {
            $doc->horizontalRule(OfficialStyle::redLine(is_array($data['red_line'] ?? null) ? $data['red_line'] : []));
        }
        $doc->title((string) ($data['title'] ?? ''));
        if (isset($data['subtitle']) && $data['subtitle'] !== '') {
            $doc->subtitle((string) $data['subtitle']);
        }
        if (isset($data['addressee']) && $data['addressee'] !== '') {
            $doc->addressee((string) $data['addressee']);
        }
        $doc->bodyParagraphs($data['body'] ?? []);
        if (! empty($data['attachments']) && is_array($data['attachments'])) {
            $doc->attachments($data['attachments']);
        }
        if (($data['seal'] ?? null) !== false) {
            $doc->seal(is_string($data['seal'] ?? null) ? (string) $data['seal'] : '（印章）', [
                'lines' => (int) ($data['seal_lines'] ?? 2),
            ]);
        }
        foreach ($agencies as $agency) {
            $doc->signature($agency, '');
        }
        if (isset($data['date']) && $data['date'] !== '') {
            $doc->signature('', (string) $data['date']);
        }
        if (isset($data['annotation']) && $data['annotation'] !== '') {
            $doc->annotation((string) $data['annotation']);
        }
        if (isset($data['copy_to']) && $data['copy_to'] !== '') {
            $doc->distribution([
                'copy_to' => (string) $data['copy_to'],
                'print_issuer' => (string) ($data['print_issuer'] ?? ''),
                'print_date' => (string) ($data['print_date'] ?? ''),
            ]);
        }

        return $doc;
    }

    /**
     * 一键生成信函式红头（发文机关全称 + 红色粗分隔线 + 发文字号居右）
     */
    public static function letterheadRedHeader(array $data): static
    {
        $doc = static::make(is_array($data['config'] ?? null) ? $data['config'] : []);
        $agency = (string) ($data['agency'] ?? '');
        if ($agency !== '') {
            $doc->paragraph($agency, OfficialStyle::letterhead(is_array($data['agency_style'] ?? null) ? $data['agency_style'] : []));
        }
        if (($data['red_line'] ?? null) !== false) {
            $doc->horizontalRule(OfficialStyle::letterheadLine(is_array($data['red_line'] ?? null) ? $data['red_line'] : []));
        }
        $docNumber = (string) ($data['doc_number'] ?? '');
        if ($docNumber !== '') {
            $doc->paragraph($docNumber, OfficialStyle::docNumber(['align' => 'right', 'space_after' => 240]));
        }
        $doc->title((string) ($data['title'] ?? ''), OfficialStyle::title(['space_before' => 120]));
        if (isset($data['addressee']) && $data['addressee'] !== '') {
            $doc->addressee((string) $data['addressee']);
        }
        $doc->bodyParagraphs($data['body'] ?? []);
        if (isset($data['closing']) && $data['closing'] !== '') {
            $doc->paragraph((string) $data['closing'], OfficialStyle::body(['space_before' => 80]));
        }
        if (isset($data['issuer']) && $data['issuer'] !== '') {
            $doc->signature((string) $data['issuer'], (string) ($data['date'] ?? ''));
        }
        if (isset($data['contact']) && $data['contact'] !== '') {
            $doc->annotation('（联系人：'.(string) $data['contact'].'）');
        }

        return $doc;
    }

    /**
     * 一键生成纪要式红头（会议名称 + 红色「纪要」标志 + 期号）
     */
    public static function minutesRedHeader(array $data): static
    {
        $doc = static::make(is_array($data['config'] ?? null) ? $data['config'] : []);
        $meeting = (string) ($data['meeting'] ?? $data['agency'] ?? '');
        if ($meeting !== '') {
            $doc->paragraph($meeting, OfficialStyle::redHeaderJoint());
        }
        $doc->paragraph((string) ($data['red_title'] ?? '会 议 纪 要'), OfficialStyle::orderHeader([
            'font_size' => OfficialStyle::fontSize('小初'),
            'space_after' => 100,
        ]));
        if (isset($data['doc_number']) && $data['doc_number'] !== '') {
            $doc->paragraph((string) $data['doc_number'], OfficialStyle::docNumber());
        }
        if (($data['red_line'] ?? null) !== false) {
            $doc->horizontalRule(OfficialStyle::redLine());
        }
        if (isset($data['title']) && $data['title'] !== '') {
            $doc->title((string) $data['title'], OfficialStyle::title(['font_size' => OfficialStyle::fontSize('小二')]));
        }
        $fields = [];
        foreach (['time' => '时　　间', 'place' => '地　　点', 'host' => '主 持 人',
            'attendees' => '出席人员', 'absent' => '缺席人员', 'recorder' => '记 录 人'] as $key => $label) {
            if (isset($data[$key])) {
                $fields[] = ['label' => $label, 'value' => (string) $data[$key]];
            }
        }
        if ($fields !== []) {
            $doc->fillGrid($fields, ['pairs_per_row' => 1, 'blank_chars' => 24]);
        }
        $doc->bodyParagraphs($data['body'] ?? []);
        if (! empty($data['decisions']) && is_array($data['decisions'])) {
            $doc->heading('会议议定事项', 2);
            foreach (array_values($data['decisions']) as $index => $text) {
                $doc->body(($index + 1).'．'.(string) $text);
            }
        }
        if (isset($data['issuer']) && $data['issuer'] !== '') {
            $doc->signature((string) $data['issuer'], (string) ($data['date'] ?? ''));
        }
        if (isset($data['copy_to']) && $data['copy_to'] !== '') {
            $doc->distribution(['copy_to' => (string) $data['copy_to']]);
        }

        return $doc;
    }

    /**
     * 一键生成命令（令）红头文件（机关首长签署令）
     */
    public static function orderHeader(array $data): static
    {
        $doc = static::make(is_array($data['config'] ?? null) ? $data['config'] : []);
        $agency = (string) ($data['agency'] ?? '');
        if ($agency !== '') {
            $doc->paragraph($agency, OfficialStyle::orderHeader());
        }
        if (isset($data['order_no']) && $data['order_no'] !== '') {
            $doc->paragraph('第'.(string) $data['order_no'].'号', OfficialStyle::subtitle([
                'font' => OfficialStyle::FONT_BODY,
                'font_size' => OfficialStyle::fontSize('三号'),
                'space_after' => 200,
            ]));
        }
        $doc->title((string) ($data['title'] ?? '令'));
        $doc->bodyParagraphs($data['body'] ?? []);
        if (isset($data['signer']) && $data['signer'] !== '') {
            $doc->paragraph('签　署：'.(string) $data['signer'], OfficialStyle::signature());
        }
        if (isset($data['issuer']) && $data['issuer'] !== '') {
            $doc->signature((string) $data['issuer'], (string) ($data['date'] ?? ''));
        }

        return $doc;
    }

    /**
     * 一键生成「命令（令）」公文
     */
    public static function command(array $data): static
    {
        $data['title'] ??= (isset($data['agency']) ? (string) $data['agency'] : '').'令';

        return static::orderHeader($data);
    }

    /**
     * 一键生成「决定」公文（带红头、主送、正文、落款与版记）
     */
    public static function decision(array $data): static
    {
        return static::officialDocument($data, [
            'default_title' => '关于××事项的决定',
            'red_header_style' => 'standard',
            'addressee_required' => true,
        ]);
    }

    /**
     * 一键生成「公告」公文（面向社会公开发布，无主送机关）
     */
    public static function announcement(array $data): static
    {
        return static::officialDocument($data, [
            'default_title' => '公告',
            'red_header_style' => 'standard',
            'addressee_required' => false,
        ]);
    }

    /**
     * 一键生成「通告」公文（一定范围内应当遵守或周知的事项）
     */
    public static function publicNotice(array $data): static
    {
        return static::officialDocument($data, [
            'default_title' => '通告',
            'red_header_style' => 'standard',
            'addressee_required' => false,
        ]);
    }

    /**
     * 一键生成「意见」公文（上行 / 下行 / 平行通用）
     */
    public static function opinion(array $data): static
    {
        return static::officialDocument($data, [
            'default_title' => '关于××工作的意见',
            'red_header_style' => 'standard',
            'addressee_required' => true,
        ]);
    }

    /**
     * 一键生成「批复」公文（答复下级请示事项，引用来文）
     */
    public static function approval(array $data): static
    {
        $doc = static::officialDocument($data, [
            'default_title' => '关于××请示的批复',
            'red_header_style' => 'letterhead',
            'addressee_required' => true,
        ]);
        if (isset($data['reply_to']) && $data['reply_to'] !== '') {
            $doc->body('你单位《'.(string) $data['reply_to'].'》收悉。经研究，现批复如下：');
        }

        return $doc;
    }

    /**
     * 一键生成「请示」公文（上行文，自动带签发人）
     */
    public static function request(array $data): static
    {
        if (! isset($data['signer']) && isset($data['issuer'])) {
            $data['signer'] = (string) $data['issuer'];
        }

        return static::officialDocument($data, [
            'default_title' => '关于××事项的请示',
            'red_header_style' => 'standard',
            'addressee_required' => true,
        ]);
    }

    /**
     * 一键生成「通报」公文（表彰先进 / 批评错误 / 传达重要情况）
     */
    public static function circular(array $data): static
    {
        return static::officialDocument($data, [
            'default_title' => '关于××情况的通报',
            'red_header_style' => 'standard',
            'addressee_required' => true,
        ]);
    }

    /**
     * 一键生成发文稿纸（拟稿、核稿、会签、签发、印发流转栏）
     */
    public static function dispatchForm(array $data): static
    {
        $doc = static::make(is_array($data['config'] ?? null) ? $data['config'] : []);
        $doc->title((string) ($data['title'] ?? '发 文 稿 纸'), [
            'font' => OfficialStyle::FONT_HEADING_1,
            'font_size' => OfficialStyle::fontSize('二号'),
            'space_before' => 0,
        ]);
        $fields = [];
        foreach (['doc_number' => '发文字号', 'urgency' => '紧急程度', 'secret' => '密　　级',
            'addressee' => '主送机关', 'copy_to' => '抄送机关', 'subject' => '文件标题'] as $key => $label) {
            $fields[] = ['label' => $label, 'value' => (string) ($data[$key] ?? ''), 'blank' => $key === 'subject' ? 28 : 18];
        }
        $doc->fillGrid($fields, ['pairs_per_row' => 2, 'blank_chars' => 18]);
        $doc->bodyParagraphs($data['body'] ?? []);
        $doc->heading('审核流转', 2);
        $doc->table([
            ['环节', '意见', '签名', '日期'],
            ['拟稿', '', '', ''],
            ['部门核稿', '', '', ''],
            ['会签', '', '', ''],
            ['签发', '', '', ''],
        ], ['row_heights' => [480, 720, 720, 720, 720]]);
        if (isset($data['print_issuer']) && $data['print_issuer'] !== '') {
            $doc->annotation('印发机关：'.(string) $data['print_issuer']
                .(isset($data['print_date']) ? '　印发日期：'.(string) $data['print_date'] : ''));
        }

        return $doc;
    }

    /**
     * 通用公文组合：按不同红头样式组装法定公文要素
     *
     * @param  array<string,mixed>  $data
     * @param  array<string,mixed>  $defaults
     */
    private static function officialDocument(array $data, array $defaults = []): static
    {
        $doc = static::make(is_array($data['config'] ?? null) ? $data['config'] : []);
        $style = (string) ($data['red_header_style'] ?? $defaults['red_header_style'] ?? 'standard');
        $agency = (string) ($data['agency'] ?? '');
        $docNumber = (string) ($data['doc_number'] ?? '');

        if (($data['red_header'] ?? true) !== false) {
            if ($style === 'joint') {
                $doc = static::jointRedHeader($data);

                return $doc;
            }
            if ($style === 'minutes') {
                return static::minutesRedHeader($data);
            }
            if ($style === 'letterhead') {
                $doc->redHeaderBlock($agency, '', ['agency' => OfficialStyle::letterhead()]);
                if (($data['red_line'] ?? null) !== false) {
                    $doc->horizontalRule(OfficialStyle::letterheadLine());
                }
                if ($docNumber !== '') {
                    $doc->paragraph($docNumber, OfficialStyle::docNumber(['align' => 'right']));
                }
            } elseif ($style === 'order') {
                $doc->redHeaderBlock($agency, $docNumber, ['agency' => OfficialStyle::orderHeader()]);
            } else {
                $doc->redHeaderBlock($agency, $docNumber, [
                    'signer' => $data['signer'] ?? null,
                    'line' => $data['red_line'] ?? null,
                    'agency' => is_array($data['agency_style'] ?? null) ? $data['agency_style'] : [],
                ]);
            }
        } elseif ($docNumber !== '') {
            $doc->paragraph($docNumber, OfficialStyle::docNumber());
        }

        $doc->title((string) ($data['title'] ?? $defaults['default_title'] ?? '公文'));
        if (isset($data['subtitle']) && $data['subtitle'] !== '') {
            $doc->subtitle((string) $data['subtitle']);
        }
        if (($defaults['addressee_required'] ?? false) || (isset($data['addressee']) && $data['addressee'] !== '')) {
            $doc->addressee((string) ($data['addressee'] ?? ''));
        }
        $doc->bodyParagraphs($data['body'] ?? []);
        if (! empty($data['sections']) && is_array($data['sections'])) {
            foreach ($data['sections'] as $heading => $sectionBody) {
                $doc->heading((string) $heading, 1);
                $doc->bodyParagraphs($sectionBody);
            }
        }
        if (! empty($data['attachments']) && is_array($data['attachments'])) {
            $doc->attachments($data['attachments']);
        }
        if (($data['seal'] ?? null) !== false && ($style !== 'letterhead' || ($data['seal'] ?? false) === true)) {
            $doc->seal(is_string($data['seal'] ?? null) ? (string) $data['seal'] : '（印章）', [
                'lines' => (int) ($data['seal_lines'] ?? 1),
            ]);
        }
        if (isset($data['issuer']) && $data['issuer'] !== '') {
            $doc->signature((string) $data['issuer'], (string) ($data['date'] ?? ''));
        }
        if (isset($data['annotation']) && $data['annotation'] !== '') {
            $doc->annotation((string) $data['annotation']);
        }
        if (isset($data['contact']) && $data['contact'] !== '') {
            $doc->annotation('（联系人：'.(string) $data['contact'].'）');
        }
        if (isset($data['copy_to']) && $data['copy_to'] !== '') {
            $doc->distribution([
                'copy_to' => (string) $data['copy_to'],
                'print_issuer' => (string) ($data['print_issuer'] ?? ''),
                'print_date' => (string) ($data['print_date'] ?? ''),
            ]);
        }

        return $doc;
    }

    /**
     * 归一化联合发文机关列表（支持数组或顿号分隔字符串）
     *
     * @return array<int,string>
     */
    private static function agencyList(array|string $agencies): array
    {
        if (is_string($agencies)) {
            $agencies = preg_split('/[、,，\n]+/u', $agencies) ?: [];
        }
        $result = [];
        foreach ($agencies as $agency) {
            $agency = trim((string) $agency);
            if ($agency !== '') {
                $result[] = $agency;
            }
        }

        return $result;
    }

    /**
     * 红头区块：发文机关标志 + 发文字号（可带签发人） + 红色分隔线
     */
    public function redHeaderBlock(string $agency, string $docNumber = '', array $options = []): static
    {
        $agencyStyle = is_array($options['agency'] ?? null) ? $options['agency'] : [];
        $docNumberStyle = is_array($options['doc_number'] ?? null) ? $options['doc_number'] : [];
        if ($agency !== '') {
            $this->export->addParagraph($agency, OfficialStyle::redHeader($agencyStyle));
        }
        $signer = isset($options['signer']) && $options['signer'] !== '' ? (string) $options['signer'] : null;
        if ($docNumber !== '' || $signer !== null) {
            $runs = [];
            if ($docNumber !== '') {
                $runs[] = ['text' => $docNumber];
            }
            if ($signer !== null) {
                if ($runs !== []) {
                    $runs[] = ['type' => 'tab'];
                }
                $runs[] = ['text' => '签发人：'.$signer];
            }
            $this->export->addParagraph($runs, OfficialStyle::docNumber(array_merge(
                $signer !== null ? ['align' => 'left', 'tabs' => [['position' => 8845, 'alignment' => 'right']]] : [],
                $docNumberStyle
            )));
        }
        if (($options['line'] ?? null) !== false) {
            $lineStyle = is_array($options['line'] ?? null) ? $options['line'] : (is_array($this->config['red_line'] ?? null) ? $this->config['red_line'] : []);
            $this->export->addHorizontalRule(OfficialStyle::redLine($lineStyle));
        }

        return $this;
    }

    /**
     * 公文标题
     */
    public function title(string $text, array $options = []): static
    {
        $this->export->addParagraph($text, OfficialStyle::title($options));

        return $this;
    }

    /**
     * 副标题
     */
    public function subtitle(string $text, array $options = []): static
    {
        $this->export->addParagraph($text, OfficialStyle::subtitle($options));

        return $this;
    }

    /**
     * 主送机关（顶格）
     */
    public function addressee(string $text, array $options = []): static
    {
        $this->export->addParagraph($text, OfficialStyle::addressee($options));

        return $this;
    }

    /**
     * 正文（按 \n 拆分为多个首行缩进段落）
     */
    public function body(string $text, array $options = []): static
    {
        return $this->bodyParagraphs($text, $options);
    }

    /**
     * 批量正文段落（字符串按换行拆分，数组逐项渲染）
     *
     * @param  string|array<int,string|array<string,mixed>>  $paragraphs
     */
    public function bodyParagraphs(string|array $paragraphs, array $options = []): static
    {
        if (is_string($paragraphs)) {
            $paragraphs = preg_split('/\R/u', $paragraphs) ?: [$paragraphs];
        }
        foreach ($paragraphs as $item) {
            if (is_array($item)) {
                $this->export->addParagraph($item, array_merge(OfficialStyle::body(), $options));

                continue;
            }
            $text = (string) $item;
            if (trim($text) === '') {
                $this->export->addParagraph('', OfficialStyle::body(['indent_first' => 0]));

                continue;
            }
            $this->export->addParagraph($text, OfficialStyle::body($options));
        }

        return $this;
    }

    /**
     * 公文层级标题（1 黑体 / 2 楷体加粗 / 3 仿宋加粗 / 4 仿宋）
     */
    public function heading(string $text, int $level = 1, array $options = []): static
    {
        $this->export->addParagraph($text, OfficialStyle::heading($level, $options));

        return $this;
    }

    /**
     * 附件说明
     */
    public function attachments(array $items, array $options = []): static
    {
        if ($items === []) {
            return $this;
        }
        $multiple = count($items) > 1;
        foreach (array_values($items) as $index => $item) {
            $text = (string) $item;
            // 附件条目自带「1. / 1、」编号时保留原编号，避免重复编号
            $alreadyNumbered = preg_match('/^\s*\d+\s*[.．、]\s*/u', $text) === 1;
            $prefix = $multiple && ! $alreadyNumbered ? ($index + 1).'．' : '';
            $this->export->addParagraph(
                ($index === 0 ? '附件：' : '　　　').$prefix.$text,
                OfficialStyle::attachmentNote($options)
            );
        }

        return $this;
    }

    /**
     * 发文机关署名与成文日期（右对齐，留用印空间）
     */
    public function signature(string $issuer, string $date = '', array $options = []): static
    {
        if ($issuer !== '') {
            $this->export->addParagraph($issuer, OfficialStyle::signature($options));
        }
        if ($date !== '') {
            $this->export->addParagraph($date, OfficialStyle::signature(array_merge($options, ['space_before' => 0])));
        }

        return $this;
    }

    /**
     * 印章留白区（默认在落款前输出 1~2 行空白，附「（印章）」占位说明）
     */
    public function seal(string $placeholder = '（印章）', array $options = []): static
    {
        $lines = max(0, min(6, (int) ($options['lines'] ?? 1)));
        for ($i = 0; $i < $lines; $i++) {
            $this->export->addParagraph('', OfficialStyle::signature(['space_before' => 120]));
        }
        if ($placeholder !== '') {
            $this->export->addParagraph($placeholder, OfficialStyle::signature([
                'font_size' => OfficialStyle::fontSize('小四'),
                'color' => '808080',
                'space_before' => 0,
                'space_after' => 120,
            ]));
        }

        return $this;
    }

    /**
     * 附注
     */
    public function annotation(string $text, array $options = []): static
    {
        $this->export->addParagraph($text, OfficialStyle::annotation($options));

        return $this;
    }

    /**
     * 版记：上下分隔线 + 抄送 + 印发机关与印发日期
     */
    public function distribution(array $options = []): static
    {
        $this->export->addHorizontalRule(OfficialStyle::distributionLine());
        if (isset($options['copy_to']) && $options['copy_to'] !== '') {
            $this->export->addParagraph('抄送：'.(string) $options['copy_to'], OfficialStyle::distribution());
        }
        $printer = (string) ($options['print_issuer'] ?? '');
        $printDate = (string) ($options['print_date'] ?? '');
        if ($printer !== '' || $printDate !== '') {
            $this->export->addParagraph($printer.'　　'.$printDate, OfficialStyle::distribution(['indent_left' => '1em']));
        }
        $this->export->addHorizontalRule(OfficialStyle::distributionLine());

        return $this;
    }

    /**
     * 单行填空：标签 + 下划线空格（或手写空白） + 后缀
     */
    public function fillLine(string $label, int $blankChars = 12, string $suffix = '', array $options = []): static
    {
        $separator = (string) ($options['label_separator'] ?? '：');
        $mode = (string) ($options['mode'] ?? 'underline');
        $runs = [];
        if ($label !== '') {
            $runs[] = ['text' => $label.$separator, 'bold' => (bool) ($options['label_bold'] ?? false)];
        }
        $runs[] = OfficialStyle::blankRun($blankChars, $mode, $options['blank_style'] ?? []);
        if ($suffix !== '') {
            $runs[] = ['text' => $suffix];
        }
        if (isset($options['suffix_after']) && $options['suffix_after'] !== '') {
            $runs[] = ['text' => (string) $options['suffix_after']];
        }
        if (isset($options['extra_blank'])) {
            $runs[] = OfficialStyle::blankRun((int) $options['extra_blank'], $mode);
        }
        if (isset($options['extra_suffix']) && $options['extra_suffix'] !== '') {
            $runs[] = ['text' => (string) $options['extra_suffix']];
        }
        $style = OfficialStyle::body(array_merge(['indent_first' => 0, 'line_exact' => 28.5],
            is_array($options['style'] ?? null) ? $options['style'] : []));

        return $this->bodyRuns($runs, $style);
    }

    /**
     * 多行手写/下划线空白行
     */
    public function blankLines(int $count = 1, array $options = []): static
    {
        $count = max(0, min(100, $count));
        $mode = (string) ($options['mode'] ?? 'underline');
        $chars = (int) ($options['chars'] ?? 40);
        $label = (string) ($options['label'] ?? '');
        for ($i = 0; $i < $count; $i++) {
            $runs = [];
            if ($label !== '') {
                $runs[] = ['text' => $label.'：'];
            }
            $runs[] = OfficialStyle::blankRun($chars, $mode, is_array($options['blank_style'] ?? null) ? $options['blank_style'] : []);
            $this->bodyRuns($runs, OfficialStyle::body(['indent_first' => 0, 'line_exact' => (float) ($options['line_exact'] ?? 30)]));
        }

        return $this;
    }

    /**
     * 勾选框行：「是否参加：□ 是　□ 否」
     */
    public function checkboxLine(string $label, array $choices, array $options = []): static
    {
        $checked = $options['checked'] ?? null;
        $checked = is_array($checked) ? $checked : ($checked !== null ? [$checked] : []);
        $runs = [];
        if ($label !== '') {
            $runs[] = ['text' => $label];
        }
        foreach (array_values($choices) as $index => $choice) {
            $isChecked = in_array($index, $checked, true) || in_array((string) $choice, $checked, true);
            $runs[] = ['text' => ($isChecked ? '☑' : '□').' '.(string) $choice.'　　'];
        }
        $style = OfficialStyle::body(array_merge(['indent_first' => 0],
            is_array($options['style'] ?? null) ? $options['style'] : []));

        return $this->bodyRuns($runs, $style);
    }

    /**
     * 填空表格网格：每行若干「标签 + 空白填写格」字段对
     *
     * fields 每项可为字符串（仅标签）、['label'=>'姓名']、['label'=>'单位','value'=>'××公司']
     */
    public function fillGrid(array $fields, array $options = []): static
    {
        $fields = array_values($fields);
        if ($fields === []) {
            return $this;
        }
        $pairsPerRow = max(1, min(4, (int) ($options['pairs_per_row'] ?? 2)));
        $blankChars = max(2, min(60, (int) ($options['blank_chars'] ?? 14)));
        $mode = (string) ($options['mode'] ?? 'space');
        $rows = [];
        foreach (array_chunk($fields, $pairsPerRow) as $chunk) {
            $row = [];
            foreach ($chunk as $field) {
                if (is_array($field)) {
                    $label = (string) ($field['label'] ?? '');
                    $value = (string) ($field['value'] ?? '');
                    $chars = (int) ($field['blank'] ?? $blankChars);
                } else {
                    $label = (string) $field;
                    $value = '';
                    $chars = $blankChars;
                }
                $row[] = ['text' => $label, 'bold' => true, 'align' => 'center', 'bg' => 'F7F7F7'];
                $row[] = $value !== ''
                    ? ['text' => $value, 'align' => 'left']
                    : ['text' => str_repeat(' ', min(80, $chars)), 'underline' => $mode === 'underline' ? 'single' : false, 'align' => 'left'];
            }
            $rows[] = $row;
        }

        return $this->table($rows, array_merge([
            'header' => false,
            'widths' => array_fill(0, $pairsPerRow * 2, (int) round(8845 / ($pairsPerRow * 2))),
            'row_heights' => array_fill(0, count($rows), 480),
        ], is_array($options['table'] ?? null) ? $options['table'] : []));
    }

    /**
     * 签字栏：一行内并列多个「标签 + 下划线空格」
     */
    public function signatureBlock(array $labels = ['填报人', '审核人', '填报日期'], array $options = []): static
    {
        $runs = [];
        foreach (array_values($labels) as $index => $label) {
            if ($index > 0) {
                $runs[] = ['text' => '　　'];
            }
            $runs[] = ['text' => (string) $label.'：'];
            $runs[] = OfficialStyle::blankRun((int) ($options['blank_chars'] ?? 10), $options['mode'] ?? 'underline');
        }

        return $this->bodyRuns($runs, OfficialStyle::body(['indent_first' => 0, 'space_before' => 120]));
    }

    /**
     * 富文本段落（底层透传）
     */
    public function bodyRuns(array $runs, array $options = []): static
    {
        $this->export->addParagraph($runs, $options !== [] ? $options : OfficialStyle::body(['indent_first' => 0]));

        return $this;
    }

    /**
     * 通用段落（底层透传）
     */
    public function paragraph(string $text, array $options = []): static
    {
        $this->export->addParagraph($text, $options);

        return $this;
    }

    /**
     * 公文表格（默认四号仿宋、细黑线、表头灰底）
     */
    public function table(array $rows, array $options = []): static
    {
        $tableStyle = is_array($this->config['table'] ?? null) ? $this->config['table'] : [];
        $this->export->addTable($rows, array_merge(OfficialStyle::table($tableStyle), $options));

        return $this;
    }

    /**
     * 水平分隔线
     */
    public function horizontalRule(array $style = []): static
    {
        $this->export->addHorizontalRule($style);

        return $this;
    }

    /**
     * 分页符
     */
    public function pageBreak(): static
    {
        $this->export->addPageBreak();

        return $this;
    }

    /**
     * 获取底层 Word\Export 实例（用于追加任意原生块）
     */
    public function export(): Export
    {
        return $this->export;
    }

    /**
     * 生成 docx 二进制（零临时文件）
     */
    public function binary(): string
    {
        return $this->export->binary();
    }

    /**
     * 保存到服务器（FileGuard 自动 0444 只读落盘）
     */
    public function save(string $filePath): int
    {
        return $this->export->save($filePath);
    }

    /**
     * 浏览器响应对象（inline=true 预览，false 下载）
     */
    public function response(string $fileName = '公文.docx', bool $inline = false): object
    {
        $binary = $this->binary();
        if ($binary === '') {
            throw new WriteException('公文内容为空，无法生成文档');
        }

        return Response::make($binary, $fileName, Export::MIME_DOCX, $inline ? 'inline' : 'attachment');
    }

    /**
     * 直接触发浏览器下载（零临时文件）
     */
    public function download(string $fileName = '公文.docx'): void
    {
        $this->response($fileName, false)->send();
    }
}
