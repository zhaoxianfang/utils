# 公文格式、红头文件、通知书、汇报表与内容填空模板完整参考

> 命名空间：`zxf\Utils\Office\Word`　|　核心类：`OfficialStyle`、`OfficialDocument`、`Word::official()`
> 适用：GB/T 9704-2012《党政机关公文格式》排版、企事业单位红头文件、通知/函/纪要、汇报表格、手写空格与下划线填空模板
> Microsoft Word / WPS 双端兼容；纯内存生成，零服务器临时文件

---

## 一、总览与两套用法

`OfficialDocument` 是基于 `Word\Export` 的高层公文生成器，提供：

| 用法 | 入口 | 适用场景 |
|---|---|---|
| 一键工厂 | `OfficialDocument::redHeader($data)` 等 6 个静态方法 | 数据结构固定、一次生成完整公文/表单 |
| 组合构建 | `Word::official($config)->redHeaderBlock(...)->title(...)->body(...)` | 需要自由穿插表格、图片、分页、水印、自定义块 |

完整文件格式清单：

| 工厂方法 | 生成文档 | 典型组成 |
|---|---|---|
| `OfficialDocument::redHeader(array $data)` | **红头文件 / 下行文** | 发文机关标志（红头）+ 发文字号 + 签发人 + 红色分隔线 + 标题 + 主送 + 正文 + 附件说明 + 印章留白 + 署名日期 + 附注 + 版记 |
| `OfficialDocument::notice(array $data)` | **通知书 / 会议通知** | 标题 + 文号 + 主送 + 正文 + 要求条目 + 附件 + 落款 + 联系人 + 可选回执联（勾选框、填空、签字栏） |
| `OfficialDocument::report(array $data)` | **汇报表 / 统计报表** | 标题 + 填报单位/统计周期 + 数据表 + 合计行 + 填报说明 + 签字栏 + 日期 |
| `OfficialDocument::blankTemplate(array $data)` | **内容模板 / 填空表** | 标题 + 副标题 + 填写说明 + 填空网格 + 分组填空行 + 勾选框 + 下划线/手写空白行 + 签字栏 + 附注 |
| `OfficialDocument::officialLetter(array $data)` | **公函 / 便函** | 红头区块 + 函件标题 + 主送 + 正文 + 结语 + 落款 + 联系人 |
| `OfficialDocument::minutes(array $data)` | **会议纪要** | 标题 + 会议要素表（时间/地点/主持人/出席等）+ 正文 + 议定事项 + 落款 + 抄送 |

**公共输出方法（所有工厂与组合实例均支持）**：

| 方法 | 参数 | 返回 | 说明 |
|---|---|---|---|
| `binary()` | 无 | `string` | 生成 docx 二进制（纯内存，零临时文件） |
| `save(string $filePath)` | 落盘路径 | `int` | 经 FileGuard 原子写入并设 `0444` 只读 |
| `response(string $fileName = '公文.docx', bool $inline = false)` | 文件名、是否预览 | `object` | 框架下载/内联响应对象 |
| `download(string $fileName = '公文.docx')` | 文件名 | `void` | 直接触发浏览器下载 |
| `export()` | 无 | `Export` | 获取底层 `Word\Export` 实例，追加任意原生内容块 |

---

## 二、OfficialStyle 样式预设完整枚举

### 2.1 常量

| 常量 | 值 | 说明 |
|---|---|---|
| `FONT_TITLE` | `方正小标宋简体` | 公文标题 / 红头字体（系统缺失时由 Office 回退宋体） |
| `FONT_BODY` | `仿宋_GB2312` | 正文、发文字号、署名、表格字体 |
| `FONT_HEADING_1` | `黑体` | 一级标题「一、」字体 |
| `FONT_HEADING_2` | `楷体_GB2312` | 二级标题「（一）」字体 |
| `FONT_SONG` | `宋体` | 页码、版记字体 |
| `COLOR_RED` | `FF0000` | 红头标准色 |
| `COLOR_BLACK` | `000000` | 正文/版记标准色 |
| `FONT_SIZES` | 数组 | 中文字号映射：初号 42、小初 36、一号 26、小一 24、二号 22、小二 18、三号 16、小三 15、四号 14、小四 12、五号 10.5、小五 9、六号 7.5 |
| `PAGE` | 数组 | 国标版心：A4 纵向，上 37mm(2098缇)、下 35mm(1984缇)、左 28mm(1587缇)、右 26mm(1474缇)，页眉 851、页脚 992 缇 |

### 2.2 全部方法（均返回样式数组，可传 `$override` 覆盖任意键）

| 方法 | 默认排版 | 用途 |
|---|---|---|
| `fontSize(string\|float\|int $size): float` | 中文字号转磅，数字原样返回 | 字号换算 |
| `page(array $override = []): array` | 国标 A4 版心，支持 `'37mm'` 等长度单位并归一为缇 | 页面设置 |
| `redHeader(array $override = []): array` | 二号小标宋、红色、加粗、居中、固定行距 34 磅 | 发文机关标志 |
| `docNumber(array $override = []): array` | 三号仿宋、居中、固定行距 28.5 磅 | 发文字号 |
| `signer(array $override = []): array` | 三号仿宋、右对齐 | 签发人 |
| `redLine(array $override = []): array` | 红色单线、2.25 磅（`size=18`）、段后 360 缇 | 红头红色分隔线（传 `addHorizontalRule`） |
| `title(array $override = []): array` | 二号小标宋、居中、固定行距 32 磅 | 公文标题 |
| `subtitle(array $override = []): array` | 三号楷体、居中 | 副标题 |
| `addressee(array $override = []): array` | 三号仿宋、顶格 | 主送机关 |
| `body(array $override = []): array` | 三号仿宋、两端对齐、首行缩进 2 字符、固定行距 28.5 磅 | 正文 |
| `heading(int $level = 1, array $override = []): array` | 1 黑体 / 2 楷体加粗 / 3 仿宋加粗 / 4 仿宋，均首行缩进 2 字符、与下段同页 | 公文层级标题 |
| `attachmentNote(array $override = []): array` | 正文样式 + 段前 140 缇 | 附件说明 |
| `signature(array $override = []): array` | 三号仿宋、右对齐、右缩进 2 字符 | 署名与成文日期（留用印空间） |
| `annotation(array $override = []): array` | 小四仿宋、左缩进 2 字符 | 附注、联系人 |
| `distribution(array $override = []): array` | 四号仿宋、固定行距 22 磅 | 版记文字 |
| `distributionLine(array $override = []): array` | 黑色细单线（`size=8`） | 版记分隔线 |
| `pageNumberFooter(array $override = []): array` | 四号宋体居中、`— {PAGE} —` | 公文页脚页码 |
| `table(array $override = []): array` | 四号仿宋、黑色细框、表头浅灰底加粗、居中 | 公文表格选项 |
| `blankRun(int $chars = 12, string $mode = 'underline', array $override = []): array` | 见下表 | 下划线/手写空白 run 片段 |

`blankRun()` 的 `$mode`：

| 模式 | 输出 | 效果 |
|---|---|---|
| `underline` | 空格 + `<w:u w:val="single"/>` | 连续下划线填空（打印/手写均可） |
| `dotted` | 空格 + `<w:u w:val="dotted"/>` | 虚线填空 |
| `space` | 全角留白空格，无下划线 | 纯手写空白区域 |

`$chars` 自动钳制在 `1..80`；所有空格 run 均带 `xml:space="preserve"`，Word / WPS 不会折叠空白。

---

## 三、OfficialDocument 组合方法完整枚举

| 方法 | 参数 | 说明 |
|---|---|---|
| `make(array $config = []): static` | `page` / `page_number` / `watermark` / `properties` / `red_line` / `table` | 创建组合式实例；`page_number => false` 关闭页码 |
| `redHeaderBlock(string $agency, string $docNumber = '', array $options = []): static` | `signer` 签发人、`line` 分隔线覆盖（`false` 关闭）、`agency`/`doc_number` 样式覆盖 | 输出红头 + 发文字号（带签发人时右对齐制表位）+ 红色分隔线 |
| `title(string $text, array $options = []): static` | 文本、样式覆盖 | 公文标题 |
| `subtitle(string $text, array $options = []): static` | 文本、样式覆盖 | 副标题 |
| `addressee(string $text, array $options = []): static` | 文本、样式覆盖 | 主送机关（顶格） |
| `body(string $text, array $options = []): static` | 文本（按 `\n` 拆段）、样式覆盖 | 正文段落，首行缩进 2 字符 |
| `bodyParagraphs(string\|array $paragraphs, array $options = []): static` | 字符串或段落数组（支持富文本 runs） | 批量正文 |
| `heading(string $text, int $level = 1, array $options = []): static` | 文本、层级 1..4、样式覆盖 | 公文层级标题 |
| `attachments(array $items, array $options = []): static` | 附件名称数组 | 自动编号；条目自带 `1.` / `1、` 时不重复编号 |
| `signature(string $issuer, string $date = '', array $options = []): static` | 发文机关、成文日期 | 右对齐署名与日期 |
| `seal(string $placeholder = '（印章）', array $options = []): static` | 占位文字、`lines` 留白行数（0..6） | 印章留白区 |
| `annotation(string $text, array $options = []): static` | 附注文本 | 联系人、说明 |
| `distribution(array $options = []): static` | `copy_to` / `print_issuer` / `print_date` | 上下分隔线 + 抄送 + 印发机关与日期 |
| `fillLine(string $label, int $blankChars = 12, string $suffix = '', array $options = []): static` | 见下节 | 单行下划线填空 |
| `blankLines(int $count = 1, array $options = []): static` | `mode` / `chars` / `label` / `line_exact` / `blank_style` | 多行手写或下划线空白行 |
| `checkboxLine(string $label, array $choices, array $options = []): static` | `checked` 已选项索引或文本、`style` | `□` / `☑` 勾选框行 |
| `fillGrid(array $fields, array $options = []): static` | `pairs_per_row`(1..4) / `blank_chars` / `mode` / `table` | 填空表格网格 |
| `signatureBlock(array $labels, array $options = []): static` | 标签数组、`blank_chars` / `mode` | 一行并列签字栏 |
| `bodyRuns(array $runs, array $options = []): static` | 富文本 runs | 底层富文本段落 |
| `paragraph(string $text, array $options = []): static` | 文本、样式 | 底层通用段落 |
| `table(array $rows, array $options = []): static` | 行数据、表格选项 | 公文表格（合并 `OfficialStyle::table()`） |
| `horizontalRule(array $style = []): static` | 线样式 | 分隔线 |
| `pageBreak(): static` | 无 | 分页符（用于回执联、附页） |

### 3.1 `fillLine()` 选项全枚举

| 键 | 类型 / 默认 | 说明 |
|---|---|---|
| `label_separator` | `string` / `'：'` | 标签后的分隔符 |
| `mode` | `string` / `'underline'` | `underline` 下划线、`dotted` 虚线、`space` 手写空白 |
| `label_bold` | `bool` / `false` | 标签是否加粗 |
| `blank_style` | `array` / `[]` | 覆盖填空 run 的字号、颜色等字符样式 |
| `style` | `array` / `[]` | 覆盖整段段落样式 |
| `suffix_after` | `string` / `''` | 在首个填空后追加文字（如「年」） |
| `extra_blank` | `int` / 无 | 追加第二段下划线空格（如「月」前的空格） |
| `extra_suffix` | `string` / `''` | 追加第二段后缀（如「日」） |

### 3.2 `fillGrid()` 字段格式

`$fields` 每项可为：
- 字符串：`'姓名'` → 标签 + 空白填写格；
- 数组：`['label' => '班级', 'value' => '六年级一班']` → 标签 + 预填值；
- 数组：`['label' => '联系电话', 'blank' => 24]` → 标签 + 指定宽度的空白格（或下划线格）。

---

## 四、6 个一键工厂的数据键全枚举

### 4.1 `OfficialDocument::redHeader(array $data)`

| 键 | 类型 | 说明 |
|---|---|---|
| `agency` | `string` | 发文机关标志（红头），如 `××市人民政府文件` |
| `doc_number` | `string` | 发文字号，如 `×政发〔2026〕12号` |
| `signer` | `string` | 签发人（上行文，与发文字号同行右侧） |
| `red_line` | `array` / `false` | 红色分隔线样式覆盖，`false` 关闭分隔线 |
| `title` / `subtitle` | `string` | 公文标题 / 副标题 |
| `addressee` | `string` | 主送机关 |
| `body` | `string` / `array` | 正文（字符串按换行拆段；数组逐段输出，支持富文本 runs） |
| `attachments` | `array` | 附件说明条目 |
| `seal` | `string` / `false` | 印章占位文字，`false` 关闭 |
| `seal_lines` | `int` | 印章上方留白行数 |
| `issuer` / `date` | `string` | 发文机关署名 / 成文日期 |
| `annotation` | `string` | 附注（联系人、电话等） |
| `copy_to` / `print_issuer` / `print_date` | `string` | 版记：抄送、印发机关、印发日期 |
| `config` | `array` | 传入 `make()` 的全局配置（页面、页码、水印、属性） |

### 4.2 `OfficialDocument::notice(array $data)`

| 键 | 说明 |
|---|---|
| `agency` | 标题前缀，如 `'市教育局'` → `市教育局关于开展……的通知` |
| `title` | 通知标题（默认「通知」） |
| `doc_number` / `addressee` / `body` / `attachments` / `issuer` / `date` | 同红头文件 |
| `requirements` | 要求条目数组，自动编号 `1．2．…` |
| `contact` | 联系人附注 |
| `receipt` | `true` 时追加回执联（独立分页，含回执标题、截止日期、勾选框、经办人/电话/日期填空） |
| `deadline` | 回执反馈截止日期文本 |
| `config` | 全局配置 |

### 4.3 `OfficialDocument::report(array $data)`

| 键 | 说明 |
|---|---|
| `title` | 汇报表标题（默认「工作汇报表」） |
| `unit` / `period` | 填报单位 / 统计周期（生成两行填空：标签 + 下划线 + 实际值） |
| `headers` | 表头行数组 |
| `rows` | 数据行二维数组 |
| `totals` | 可选合计行 |
| `table` | 额外表格选项覆盖 |
| `summary` | 填报说明（标题「填报说明」+ 正文段落） |
| `signatures` | 签字栏标签数组，`true` 使用默认 `['填报人','审核人','填报日期']` |
| `date` | 落款日期 |
| `config` | 全局配置 |

### 4.4 `OfficialDocument::blankTemplate(array $data)`

| 键 | 说明 |
|---|---|
| `title` / `subtitle` / `intro` | 标题、副标题、填写说明正文 |
| `fields` / `fields_options` | 填空表格网格字段与 `fillGrid()` 选项 |
| `sections` | 分组数组，每项支持 `heading` / `level` / `lines` / `choices` / `choice_label` / `checked` / `blank_rows` / `blank_mode` / `blank_chars`；`lines` 每项可为字符串或 `['label','blank','suffix','mode','separator']` |
| `checkboxes` / `choice_label` / `checked` | 顶层勾选框行 |
| `handwrite_lines` / `handwrite_mode` / `handwrite_chars` / `handwrite_label` | 手写空白行数、模式（`underline`/`space`/`dotted`）、每行空格数、行首标签 |
| `footer_note` | 页尾附注 |
| `signature_labels` | 签字栏标签数组 |
| `config` | 全局配置 |

### 4.5 `OfficialDocument::officialLetter(array $data)`

`agency`、`doc_number`、`signer`、`title`、`addressee`、`body`、`closing`（结语）、`issuer`、`date`、`contact`、`config`。

### 4.6 `OfficialDocument::minutes(array $data)`

`title`、`time`（时间）、`place`（地点）、`host`（主持人）、`attendees`（出席人员）、`absent`（缺席人员）、`recorder`（记录人）、`body`、`decisions`（议定事项数组，自动编号）、`issuer`、`date`、`copy_to`、`config`。

---

## 五、底层新增原语（Word\Export）

为公文场景新增 3 项底层能力，原生 `Word::builder()` 亦可直接使用：

1. **分隔线扩展**：`addHorizontalRule(['color'=>'FF0000','style'=>'double','size'=>18,'space'=>1,'indent_left'=>..., 'align'=>...])`，`style` 支持 `single`/`double`/`thick`/`dotted`/`dashed`/`triple` 等（由 `Style::buildBorders` 白名单校验），`size` 钳制 `1..96`（1/8 磅）。
2. **页脚页码前后缀**：`setFooter(['page_number'=>true,'page_number_prefix'=>'— ','page_number_suffix'=>' —'])`，生成 `— 1 —` 形式的只读 `PAGE` 域。
3. **runs 只读域类型**：`['type'=>'field','instruction'=>'PAGE'|'NUMPAGES'|'SECTIONPAGES'|'FILENAME']`，指令白名单限制，杜绝 `DDE` 等危险域注入。

---

## 六、完整可运行示例

```php
<?php
require '/Users/aha/www/utils/vendor/autoload.php';

use zxf\Utils\Office\Word\OfficialDocument;
use zxf\Utils\Office\Word\Word;

// 1) 红头文件：一键生成并纯内存下载
OfficialDocument::redHeader([
    'agency' => '××市人民政府文件',
    'doc_number' => '×政发〔2026〕12号',
    'title' => '关于推进2026年度数字政府建设的实施意见',
    'addressee' => '各区、县人民政府，市政府各委、办、局：',
    'body' => [
        '一、总体要求',
        '坚持以数字化驱动政务服务升级，全面提升行政效能。',
        '（一）夯实数据底座。统一政务数据标准，推进系统互联互通。',
    ],
    'attachments' => ['1. 2026年度重点任务清单', '2. 责任分工表'],
    'issuer' => '××市人民政府',
    'date' => '2026年12月23日',
    'annotation' => '（联系人：张明，联系电话：010-12345678）',
    'copy_to' => '市委办公厅，市人大常委会办公厅，市政协办公厅。',
    'print_issuer' => '××市人民政府办公室',
    'print_date' => '2026年12月23日印发',
])->save('/tmp/红头文件.docx');

// 2) 通知书（带回执联、勾选框与下划线填空）
OfficialDocument::notice([
    'title' => '关于开展年度安全检查的通知',
    'addressee' => '各部门、各下属单位：',
    'body' => '定于本月开展年度安全检查，请各单位提前完成自查。',
    'requirements' => ['压实安全责任', '限时完成隐患整改'],
    'issuer' => '安全管理办公室',
    'date' => '2026年12月23日',
    'contact' => '李华，分机 8001',
    'receipt' => true,
    'deadline' => '2026年12月30日',
])->save('/tmp/通知书.docx');

// 3) 汇报表（数据表格 + 合计 + 签字栏）
OfficialDocument::report([
    'title' => '季度经营汇报表',
    'unit' => '财务部',
    'period' => '2026年第四季度',
    'headers' => ['业务板块', '营业收入', '成本', '毛利润'],
    'rows' => [
        ['云服务', 8420.50, 4534.20, 3886.30],
        ['企业软件', 5190.20, 1984.10, 3206.10],
    ],
    'totals' => ['合计', 13610.70, 6518.30, 7092.40],
    'summary' => '一、数据口径与财务决算一致。',
    'signatures' => ['填报人', '审核人', '填报日期'],
])->save('/tmp/经营汇报表.docx');

// 4) 内容模板（下划线空格 + 手写空白 + 勾选框 + 填空网格）
OfficialDocument::blankTemplate([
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
        'blank_rows' => 2,
        'blank_mode' => 'underline',
        'blank_chars' => 36,
    ]],
    'handwrite_lines' => 2,
    'handwrite_mode' => 'space',
    'footer_note' => '（本表一式两份，教务处留存一份）',
    'signature_labels' => ['填表人', '体育教师', '日期'],
])->save('/tmp/体测登记表.docx');

// 5) 公函 / 会议纪要
OfficialDocument::officialLetter([
    'agency' => '××市教育局',
    'title' => '关于协助提供场地资料的函',
    'addressee' => '××体育中心：',
    'body' => '因开展学生体质监测需要，拟借用贵中心场地，请予支持。',
    'closing' => '特此函达。',
    'issuer' => '××市教育局',
    'date' => '2026年12月23日',
])->save('/tmp/公函.docx');

OfficialDocument::minutes([
    'title' => '年度信息化专题会议纪要',
    'time' => '2026年12月23日 09:30',
    'place' => '三楼会议室',
    'host' => '李主任',
    'attendees' => '张明、王芳、赵强',
    'body' => '会议听取了年度信息化建设情况汇报。',
    'decisions' => ['2027年一季度完成统一身份认证系统上线。'],
    'issuer' => '信息化领导小组',
    'copy_to' => '各成员单位。',
])->save('/tmp/会议纪要.docx');

// 6) 组合构建：自定义双红线、虚线填空与水印
$doc = Word::official(['watermark' => ['text' => '内部资料']])
    ->redHeaderBlock('××集团文件', '×集发〔2026〕3号', ['line' => ['style' => 'double', 'size' => 12]])
    ->title('关于规范报表填报管理的通知')
    ->addressee('各子公司：')
    ->heading('一、填报要求', 1)
    ->body('请于每月五日前报送上月经营数据。')
    ->fillLine('填报单位', 24, '（盖章）', ['mode' => 'dotted'])
    ->checkboxLine('报送方式：', ['电子邮箱', '纸质件', '系统直报'], ['checked' => [0]])
    ->signatureBlock(['填报人', '审核人', '报送日期'])
    ->distribution(['copy_to' => '集团财务部、审计部。']);
$doc->save('/tmp/集团通知.docx');

echo '读取校验：', mb_strlen(Word::read('/tmp/红头文件.docx')['text']), " 字\n";
```
