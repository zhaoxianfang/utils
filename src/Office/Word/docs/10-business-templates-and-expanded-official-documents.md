# Word 扩展红头文件、法定公文与商业模板完整参考

本文档系统记录 `OfficialStyle`、`OfficialDocument`、`BusinessDocument` 三个高层模板类在标准 GB/T 9704 公文与商业单据场景下的全部能力、样式预设、方法参数与可运行示例。所有模板输出均为合法 `.docx`（OOXML），零服务器临时文件、零第三方依赖，落盘文件自动 `0444` 只读。

## 一、类与入口

| 类 / 入口 | 文件 | 职责 |
|---|---|---|
| `OfficialStyle` | `src/Office/Word/OfficialStyle.php` | 30 个样式工厂与填空 run 片段工厂，返回可直接传给 `Export` 的样式数组 |
| `OfficialDocument` | `src/Office/Word/OfficialDocument.php` | 19 个一键公文/红头/表单工厂 + 30 个组合式构建方法 |
| `BusinessDocument` | `src/Office/Word/BusinessDocument.php` | 14 个一键商业模板工厂 + 18 个组合式商业构建方法 |
| `Word::official(array $config = [])` | `Word.php` | 获取 `OfficialDocument` 实例 |
| `Word::business(array $config = [])` | `Word.php` | 获取 `BusinessDocument` 实例 |

## 二、OfficialStyle 样式预设全枚举

### 2.1 国标公文样式

| 方法 | 说明 | 关键默认值 |
|---|---|---|
| `fontSize(string\|float\|int $size): float` | 中文字号转磅值 | 初号 42 / 小初 36 / 一号 26 / 小一 24 / 二号 22 / 小二 18 / 三号 16 / 小三 15 / 四号 14 / 小四 12 / 五号 10.5 / 小五 9 / 六号 7.5 |
| `page(array $override = []): array` | GB/T 9704 A4 版心 | 上 37mm、下 35mm、左 28mm、右 26mm |
| `redHeader()` | 标准红头 | 二号小标宋、红色 `FF0000`、居中加粗 |
| `redHeaderJoint()` | 联合发文红头 | 小一小标宋、红色、行距 36 磅 |
| `letterhead()` | 信函式红头 | 一号小标宋、红色、居中加粗 |
| `letterheadLine()` | 信函式红色粗线 | 24（3 磅）、红色 |
| `orderHeader()` | 命令（令）红头 | 小初小标宋、红色、行距 50 磅 |
| `redLine()` | 标准红色分隔线 | 18（2.25 磅）、红色 |
| `docNumber()` | 发文字号 | 三号仿宋、居中 |
| `signer()` | 签发人 | 三号仿宋、右对齐 |
| `title()` | 公文标题 | 二号小标宋、居中 |
| `subtitle()` | 副标题 / 文种 | 三号楷体、居中 |
| `addressee()` | 主送机关 | 三号仿宋、顶格左对齐 |
| `body()` | 公文正文 | 三号仿宋、首行缩进 2 字符、固定行距 28.5 磅、两端对齐 |
| `heading(int $level = 1)` | 1~4 级标题 | 1 黑体 / 2 楷体加粗 / 3 仿宋加粗 / 4 仿宋 |
| `attachmentNote()` | 附件说明 | 三号仿宋、段前 140 twips |
| `signature()` | 署名与成文日期 | 三号仿宋、右对齐、右缩进 2em 留用印位 |
| `annotation()` | 附注 | 小四仿宋、左缩进 2em |
| `distribution()` / `distributionLine()` | 版记与黑色细线 | 四号仿宋 / 8（1 磅） |
| `pageNumberFooter()` | 公文页码 | 四号宋体居中、形如「— 1 —」 |
| `table()` | 公文表格 | 四号仿宋、细黑框、表头浅灰底 |
| `blankRun(int $chars = 12, string $mode = 'underline')` | 填空空格 run | `underline` 下划线 / `space` 手写留白 / `dotted` 虚线 |

### 2.2 商业模板样式

| 方法 | 关键默认值 |
|---|---|
| `commercialTitle()` | 黑体小初、居中加粗、段后 160 |
| `commercialSubtitle()` | 宋体小四、居中 |
| `commercialBody()` | 宋体小四、1.5 倍行距、两端对齐 |
| `commercialHeading()` | 黑体四号、加粗、段前 180、与下段同页 |
| `commercialLabel()` | 黑体小四、不缩进 |
| `commercialTotal()` | 黑体小四、右对齐、段前 120 |
| `commercialTable()` | 宋体五号、表头 `E8EEF7` 蓝灰底、深蓝字 `1F3864`、细边框 |
| `commercialSignature()` | 宋体小四、右对齐、段前 160 |
| `coverTitle()` | 小标宋初号、居中、段前 2400 |
| `coverSubtitle()` | 楷体二号、居中 |

## 三、OfficialDocument 红头与公文文种全枚举

### 3.1 基础公文（原有 6 个）

| 工厂方法 | 说明 |
|---|---|
| `redHeader(array $data)` | 标准红头文件（机关标志、发文字号、签发人、红线、附件、印章、版记） |
| `notice(array $data)` | 通知书（可附回执联、勾选框、填写栏） |
| `report(array $data)` | 汇报表（填报信息、数据表、合计行、说明、签字栏） |
| `blankTemplate(array $data)` | 内容填空模板（下划线、手写留白、勾选框、填写表格） |
| `officialLetter(array $data)` | 公函 |
| `minutes(array $data)` | 会议纪要 |

### 3.2 扩展红头样式（4 个）

| 工厂方法 | 版式特征 | 关键参数 |
|---|---|---|
| `jointRedHeader(array $data)` | 联合发文：多机关依次居中红头、联合发文字号、多机关并列署名与印章 | `agencies`（数组或顿号串）、`doc_number`、`title`、`body`、`seal_lines`、`date`、`copy_to` |
| `letterheadRedHeader(array $data)` | 信函式：机关全称 + 红色粗线 + 发文字号居右 | `agency`、`doc_number`、`title`、`addressee`、`closing`、`issuer`、`contact` |
| `minutesRedHeader(array $data)` | 纪要式：会议名称 + 红色「会 议 纪 要」+ 期号 + 会议要素表 + 议定事项 | `meeting`、`red_title`、`doc_number`、`time`、`place`、`host`、`attendees`、`decisions` |
| `orderHeader(array $data)` | 命令（令）式：机关名称 + 第 N 号 + 首长签署 | `agency`、`order_no`、`title`、`body`、`signer`、`issuer` |

### 3.3 扩展法定公文文种（9 个）

| 工厂方法 | 文种 | 红头样式 | 特有逻辑 |
|---|---|---|---|
| `command(array $data)` | 命令（令） | `order` | 自动拼「机关名 + 令」标题，输出签署人 |
| `decision(array $data)` | 决定 | `standard` | 强制主送机关，支持 `sections` 多段标题 |
| `announcement(array $data)` | 公告 | `standard` | 无主送机关，面向社会 |
| `publicNotice(array $data)` | 通告 | `standard` | 无主送机关，限定范围告知 |
| `opinion(array $data)` | 意见 | `standard` | 支持 `sections` 章节式结构 |
| `approval(array $data)` | 批复 | `letterhead` | 依据 `reply_to` 自动插入「你单位《…》收悉。经研究，现批复如下：」 |
| `request(array $data)` | 请示 | `standard` | 上行文，`issuer` 自动作为 `signer` 输出签发人 |
| `circular(array $data)` | 通报 | `standard` | 支持主送、正文、落款与版记 |
| `dispatchForm(array $data)` | 发文稿纸 | 表单式 | 发文字号/密级/紧急程度/标题网格 + 拟稿/核稿/会签/签发流转表 |

上述通用文种均支持以下公共参数：`config`、`agency`、`doc_number`、`red_header`（false 关闭红头）、`red_header_style`（`standard`/`joint`/`letterhead`/`minutes`/`order`）、`title`、`subtitle`、`addressee`、`body`、`sections`、`attachments`、`seal`、`seal_lines`、`issuer`、`date`、`annotation`、`contact`、`copy_to`、`print_issuer`、`print_date`。

### 3.4 组合式构建方法（30 个）

`redHeaderBlock()`、`title()`、`subtitle()`、`addressee()`、`body()`、`bodyParagraphs()`、`heading()`、`attachments()`、`signature()`、`seal()`、`annotation()`、`distribution()`、`fillLine()`、`blankLines()`、`checkboxLine()`、`fillGrid()`、`signatureBlock()`、`bodyRuns()`、`paragraph()`、`table()`、`horizontalRule()`、`pageBreak()`、`export()`、`binary()`、`save()`、`response()`、`download()` 及 `make()`。

## 四、BusinessDocument 商业模板全枚举

### 4.1 一键工厂（14 个）

| 工厂方法 | 模板 | 主要参数 |
|---|---|---|
| `contract(array $data)` | 商务合同 | `company`、`doc_number`、`title`、`party_a`、`party_b`、`clauses`、`amount`、`amount_upper`、`attachments`、`date` |
| `quotation(array $data)` | 报价单 | `customer`、`quote_no`、`date`、`valid_until`、`items`、`subtotal`、`discount`、`tax_rate`、`total`、`total_upper`、`terms` |
| `invoice(array $data)` | 发票 / 收据 | `invoice_no`、`buyer`、`buyer_tax_no`、`seller`、`seller_tax_no`、`items`、`tax`、`total`、`total_upper`、`payment_method` |
| `purchaseOrder(array $data)` | 采购订单 | `order_no`、`supplier`、`delivery_date`、`delivery_address`、`items`、`total`、`terms` |
| `deliveryNote(array $data)` | 送货单 | `note_no`、`customer`、`address`、`shipping`、`items`、`total` |
| `statement(array $data)` | 往来对账单 | `statement_no`、`counterparty`、`period`、`opening_balance`、`closing_balance`、`items`、`note` |
| `businessLetter(array $data)` | 商务函件 | `company`、`doc_number`、`title`、`addressee`、`body`、`closing`、`attachments`、`issuer`、`contact` |
| `resume(array $data)` | 个人简历 | `name`、`gender`、`birthday`、`phone`、`email`、`location`、`education`、`experience`、`projects`、`skills`、`certificates`、`summary` |
| `applicationForm(array $data)` | 入职 / 报名登记表 | `title`、`intro`、`fields`、`values`、`sections`、`choices`、`checked`、`signatures` |
| `certificate(array $data)` | 荣誉证书 | 横向 A4 + 金色双线页边框；`title`、`cert_no`、`recipient`、`content`、`issuer`、`date` |
| `invitation(array $data)` | 邀请函 / 请柬 | `addressee`、`body`、`schedule`、`time`、`place`、`contact`、`deadline`、`issuer` |
| `proposal(array $data)` | 商业计划书 / 项目方案 | 自动封面 + 分页；`title`、`subtitle`、`chapters`、`milestones`、`budget` |
| `cover(array $data)` | 独立封面 | `title`、`subtitle`、`company`、`author`、`date` |
| `priceList(array $data)` | 产品价目表 | `company`、`doc_number`、`date`、`items`、`terms` |

### 4.2 组合式商业方法（18 个）

`commercialHeader()`、`title()`、`subtitle()`、`commercialSubtitle()`、`heading()`、`commercialParagraphs()`、`commercialParagraph()`、`paragraph()`、`partyBlock()`、`infoGrid()`、`itemTable()`、`amountSummary()`、`stampBlock()`、`fillRows()`、`coverBlock()`、`checkboxLine()`、`signatureBlock()`、`commercialTable()`、`export()`、`document()`、`binary()`、`save()`、`response()`、`download()`。

## 五、可运行示例

```php
use zxf\Utils\Office\Word\OfficialDocument;
use zxf\Utils\Office\Word\BusinessDocument;
use zxf\Utils\Office\Word\Word;

// 1. 联合发文红头
OfficialDocument::jointRedHeader([
    'agencies' => ['××省教育厅', '××省财政厅'],
    'doc_number' => '教财联〔2026〕1号',
    'title' => '关于联合开展专项检查的通知',
    'body' => ['请各单位按分工抓好落实。'],
    'copy_to' => '各直属单位',
])->download('联合发文.docx');

// 2. 上行请示（自动签发人）
OfficialDocument::request([
    'agency' => '××县教育局',
    'doc_number' => '××请〔2026〕4号',
    'title' => '关于追加教育经费的请示',
    'addressee' => '××县人民政府：',
    'body' => ['本年度教学设备更新需求迫切，恳请批准追加预算。'],
    'issuer' => '张局长',
    'date' => '2026年12月23日',
])->download('请示.docx');

// 3. 商务合同
BusinessDocument::contract([
    'company' => '××科技有限公司',
    'title' => '技术服务合同',
    'party_a' => ['名称' => '甲方公司', '地址' => '北京市'],
    'party_b' => ['名称' => '乙方公司', '地址' => '上海市'],
    'clauses' => [
        ['title' => '第一条 服务内容', 'body' => ['乙方向甲方提供系统开发与运维服务。']],
        '第二条 保密义务',
    ],
    'amount' => '¥100,000.00',
    'amount_upper' => '壹拾万元整',
    'date' => '2026年12月23日',
])->download('技术服务合同.docx');

// 4. 报价单
BusinessDocument::quotation([
    'company' => '××科技有限公司',
    'quote_no' => 'Q-2026-001',
    'customer' => '××集团',
    'items' => [['1', '服务器', 'X1', '2', '5000', '10000', '含税']],
    'subtotal' => '10000',
    'total' => '10000',
    'total_upper' => '壹万元整',
])->download('报价单.docx');

// 5. 组合式商业文档
Word::business(['watermark' => '样张'])
    ->commercialHeader('××科技', 'Q-2026-99')
    ->title('组合式商业文档')
    ->infoGrid([['label' => '客户', 'value' => '××集团']])
    ->itemTable([['1', '服务', '1', '800', '800']], ['序号', '项目', '数量', '单价', '金额'])
    ->amountSummary(['total' => '800', 'total_upper' => '捌佰元整'])
    ->stampBlock([['甲方（盖章）：', '乙方（盖章）：']])
    ->download('组合文档.docx');
```

## 六、输出与文件安全

- `binary(): string`：纯内存生成 `.docx` 二进制，不产生服务器临时文件，适合直接 HTTP 响应下载。
- `save(string $filePath): int`：经 `FileGuard::writeReadOnly()` 原子写入，权限 `0444` 可读不可执行。
- `response(string $fileName, bool $inline = false): object` / `download(string $fileName): void`：生成标准响应头（`Content-Type: application/vnd.openxmlformats-officedocument.wordprocessingml.document`）。
- 全部文本由底层 `OfficeUtil::escapeXml()` 转义；`OfficialStyle::blankRun()` 用 `xml:space="preserve"` 空格 run 保证手写留白与下划线在 Word/WPS 中一致显示。
