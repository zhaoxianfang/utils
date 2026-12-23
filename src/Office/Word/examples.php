<?php

/**
 * ============================================================================
 * Word / WPS / Office 工具类完整使用示例
 * ============================================================================
 *
 * 本文件所有示例均可直接运行（需先 composer install）：
 *   php src/Office/Word/examples.php
 *
 * 示例会把生成的 docx 与图片写入项目内固定目录：
 *   src/Office/Word/test_output/
 * 文件默认保留便于用 WPS 文字 / Microsoft Word 打开验证；已开启 FileCleaner
 * 自动清理兜底（7 天 / 200 个 / 200MB，仅清理超时或超额的最旧文件）。
 * 结尾会统一打印每个文件的绝对路径与字节数，方便逐一核对。
 */

declare(strict_types=1);

use zxf\Utils\Office\Word\Exception\InvalidFormatException;
use zxf\Utils\Office\Word\Exception\LimitExceededException;
use zxf\Utils\Office\Word\Exception\SecurityViolationException;
use zxf\Utils\Office\Word\BusinessDocument;
use zxf\Utils\Office\Word\Export;
use zxf\Utils\Office\Word\Import;
use zxf\Utils\Office\Word\OfficialDocument;
use zxf\Utils\Office\Word\Response;
use zxf\Utils\Office\Word\Security;
use zxf\Utils\Office\Word\Style;
use zxf\Utils\Office\Word\Utils;
use zxf\Utils\Office\Word\Word;

require dirname(__DIR__, 3).'/vendor/autoload.php';

/** 示例输出目录：固定在项目内，便于查看验证（由 FileCleaner 按配额自动清理） */
$workDir = dirname(__DIR__, 3).'/src/Office/Word/test_output';
zxf\Utils\Office\FileCleaner::register($workDir, [
    'max_age' => 604800,
    'max_files' => 200,
    'max_bytes' => 209715200,
]);
$imageDir = $workDir.'/images';
if (! is_dir($imageDir) && ! mkdir($imageDir, 0755, true) && ! is_dir($imageDir)) {
    throw new RuntimeException("无法创建示例输出目录：{$imageDir}");
}

/** 本次生成的文件绝对路径清单，结尾统一列出 */
$generatedFiles = [];

/** 简单分隔线输出 */
function section(string $title): void
{
    echo "\n".str_repeat('=', 60)."\n{$title}\n".str_repeat('=', 60)."\n";
}

/**
 * 确认文件真实落盘并登记到清单，避免"报告成功但文件不存在"。
 *
 * @param  array<int,string>  $generatedFiles
 */
function reportFile(string $path, array &$generatedFiles): void
{
    $real = realpath($path);
    if ($real === false || ! is_file($real)) {
        throw new RuntimeException("文件未成功生成：{$path}");
    }
    $generatedFiles[] = $real;
    echo "已生成文件：{$real}（".number_format(filesize($real))." 字节）\n";
}

/**
 * 用 GD 生成示例图片（PNG/JPEG），保证示例零外部素材依赖
 *
 * @return array<string,string> 用途 => 绝对路径
 */
function makeDemoImages(string $imageDir): array
{
    $paths = [];

    $logo = imagecreatetruecolor(240, 96);
    imagefill($logo, 0, 0, (int) imagecolorallocate($logo, 46, 117, 182));
    imagestring($logo, 5, 80, 40, 'zxf/utils', (int) imagecolorallocate($logo, 255, 255, 255));
    imagepng($logo, $imageDir.'/logo.png');
    $paths['logo'] = $imageDir.'/logo.png';

    $photo = imagecreatetruecolor(400, 260);
    for ($lineIndex = 0; $lineIndex < 260; $lineIndex++) {
        $green = (int) (80 + $lineIndex * 120 / 260);
        $red = (int) (220 - $lineIndex / 2);
        imageline($photo, 0, $lineIndex, 400, $lineIndex, (int) imagecolorallocate($photo, $red, $green, 140));
    }
    imagejpeg($photo, $imageDir.'/photo.jpg', 82);
    $paths['photo'] = $imageDir.'/photo.jpg';

    $icon = imagecreatetruecolor(120, 120);
    imagefill($icon, 0, 0, (int) imagecolorallocate($icon, 240, 200, 80));
    imagefilledellipse($icon, 60, 60, 90, 90, (int) imagecolorallocate($icon, 60, 130, 200));
    imagepng($icon, $imageDir.'/icon.png');
    $paths['icon'] = $imageDir.'/icon.png';

    return $paths;
}

/* ====================================================================== 一、门面快速上手 */

section('一、统一门面 Word 快速上手');

$images = makeDemoImages($imageDir);

$quickPath = $workDir.'/01_门面快速上手.docx';
Word::write($quickPath, [
    ['type' => 'heading', 'text' => '季度经营简报', 'level' => 1],
    ['type' => 'paragraph', 'text' => "本季度营收 1,480 万元，环比增长 18.4%。\n下季度预测详见附表。"],
    ['type' => 'table', 'rows' => [
        ['指标', 'Q3', 'Q4', '环比'],
        ['营业收入', '1,250.5', '1,480.3', '+18.4%'],
        ['净利润', '208.1', '261.4', '+25.6%'],
    ], 'header' => true],
    ['type' => 'image', 'path' => $images['photo'], 'width' => '10cm', 'align' => 'center', 'alt' => '季度趋势图'],
], [
    'page' => ['size' => 'A4', 'margins' => ['top' => '2.54cm', 'bottom' => '2.54cm', 'left' => '3.17cm', 'right' => '3.17cm']],
    'properties' => ['title' => '季度经营简报', 'creator' => 'zxf/utils'],
    'header' => ['text' => '内部资料 · 请勿外传'],
    'footer' => ['page_number' => 'X/Y'],
]);
reportFile($quickPath, $generatedFiles);

// 一行式读取
$quickData = Word::read($quickPath);
echo "读取结果：vendor={$quickData['vendor']}，段落 ".count($quickData['paragraphs'])
    .'，表格 '.count($quickData['tables']).'，图片 '.count($quickData['images'])
    .'，全文 '.$quickData['stats']['chars']." 字\n";
echo "Word::meta：".json_encode(array_intersect_key(Word::meta($quickPath), ['title' => 1, 'vendor' => 1]), JSON_UNESCAPED_UNICODE)."\n";
echo "Word::vendor：".Word::vendor($quickPath)."；Word::canRead：".var_export(Word::canRead($quickPath), true)."\n";
echo "首表第二行：".json_encode(array_map(static fn ($cell) => $cell['text'], Word::tables($quickPath)[1]), JSON_UNESCAPED_UNICODE)."\n";

/* ====================================================================== 二、链式导出与文本样式 */

section('二、链式导出：标题层级与富文本样式全览');

$stylePath = $workDir.'/02_文本样式全览.docx';
$export = new Export();
$export->setProperties(['title' => '文本样式全览', 'creator' => 'zxf/utils Word 示例'])
    ->setPage('A4')
    ->setBaseStyle(['font' => '等线', 'font_east_asia' => '等线', 'size' => 11, 'color' => '333333'])
    ->addHeading('1. 字符样式', 1)
    ->addParagraph([
        ['text' => '红色加粗。', 'bold' => true, 'color' => 'FF0000'],
        ['text' => '蓝色下划线。', 'color' => '0070C0', 'underline' => 'single'],
        ['text' => '删除线。', 'strike' => true],
        ['text' => '黄色高亮。', 'highlight' => 'yellow'],
        ['text' => '上标x²', 'vert_align' => 'superscript'],
        ['text' => '下标y₁', 'vert_align' => 'subscript'],
        ['text' => '16pt 放大。', 'size' => 16],
        ['text' => '全部大写的英文 CAPS。', 'caps' => true],
    ])
    ->addHeading('2. 段落排版', 1)
    ->addParagraph('居中对齐 + 1.5 倍行距 + 段前段后 6 磅的段落。', ['align' => 'center', 'line_multiple' => 1.5, 'space_before' => 6, 'space_after' => 6])
    ->addParagraph('首行缩进两字符（中文排版惯例，indent_first_chars 按字符而非缇换算，跨字号稳定）。首行缩进两字符。', ['indent_first_chars' => 2])
    ->addParagraph('悬挂缩进段落：悬挂缩进常用于参考文献与列表式行文。', ['indent_hanging' => 480, 'indent_left' => 480])
    ->addParagraph('两端对齐 + 固定行距 22 磅 + 左缩进 1cm。', ['align' => 'justify', 'line_exact' => 22, 'indent_left' => '1cm'])
    ->addParagraph('灰底段落（shading 底纹 + 四边框）。', ['shading' => ['fill' => 'F2F2F2'], 'borders' => ['top' => ['val' => 'single', 'size' => 4, 'color' => 'BFBFBF'], 'bottom' => ['val' => 'single', 'size' => 4, 'color' => 'BFBFBF']]])
    ->addHeading('3. 引用 / 分隔线 / 命名色', 2)
    ->addQuote('引用段落自带左缩进 + 灰色左竖线 + 斜体灰字。')
    ->addHorizontalRule(['color' => '2E75B6', 'size' => 12])
    ->addParagraph([['text' => '命名色演示：', 'bold' => true], ['text' => 'red/green/blue/orange', 'color' => 'orange']])
    ->addParagraph([
        ['text' => '超链接（简洁写法，text run 直接带 url）：'],
        ['text' => 'GitHub', 'url' => 'https://github.com'],
        ['text' => ' 与显式 type=link 写法等效。'],
    ]);
$export->save($stylePath);
reportFile($stylePath, $generatedFiles);

/* ====================================================================== 三、表格与列表 */

section('三、表格（合并/底色/斑马纹/边框）与多级列表');

$tablePath = $workDir.'/03_表格与列表.docx';
Export::write($tablePath, [
    ['type' => 'heading', 'text' => '预算表：合并单元格与配色', 'level' => 1],
    ['type' => 'table', 'header' => true, 'zebra' => 'F2F7FB', 'header_bg' => '2E75B6', 'header_color' => 'FFFFFF',
        'widths' => ['35%', '20%', '20%', '25%'],
        'rows' => [
            ['科目', 'Q3', 'Q4', '备注'],
            [['text' => '人力成本（跨两列合计）', 'colspan' => 2, 'align' => 'center'], '320.5', '8% 年终奖计提'],
            ['市场费用', ['text' => '88.2', 'bg' => 'FFF2CC'], '102.4', ['text' => '含投放', 'color' => 'C00000', 'bold' => true]],
            [['text' => '合计', 'rowspan' => 2, 'valign' => 'center', 'bold' => true], '408.7', '422.9', '单位：万元'],
            ['412.9', '435.1', '含预提'],
        ]],
    ['type' => 'table', 'borders' => false, 'rows' => [['无边框表格（仅内容对齐）'], ['适合做“版式容器”使用']]],
    ['type' => 'heading', 'text' => '多级列表', 'level' => 1],
    ['type' => 'list', 'ordered' => false, 'items' => [
        '一级无序项',
        ['text' => '二级嵌套项（加粗）', 'level' => 1, 'bold' => true],
        ['text' => '三级嵌套项', 'level' => 2],
    ]],
    ['type' => 'list', 'ordered' => true, 'start' => 1, 'items' => ['立项评审', '预算审批', '排期启动']],
], ['page' => ['size' => 'A4'], 'footer' => ['page_number' => 'PAGE']]);
reportFile($tablePath, $generatedFiles);

$tableData = Import::read($tablePath, ['images' => false]);
$firstRow = $tableData['tables'][0]['rows'][1];
echo "回读合并：'{$firstRow[0]['text']}' colspan=".(int) ($firstRow[0]['colspan'] ?? 1)
    .'；rowspan 单元格第二行='.(int) ($tableData['tables'][0]['rows'][3][0]['rowspan'] ?? 1)."\n";

/* ====================================================================== 四、图片全家桶 */

section('四、图片：inline / anchor / run 内嵌 / 单位写法 / 去重 / 回读落盘');

$imagePath = $workDir.'/04_图片全家桶.docx';
$imgExport = new Export();
$imgExport->setProperties(['title' => '图片全家桶'])
    ->addHeading('同图三次引用（SHA-256 去重，包内仅 1 份 media）', 1)
    ->addImage($images['logo'], ['width' => '5cm', 'align' => 'center'])
    ->addImage($images['logo'], ['height' => '1cm', 'align' => 'right'])   // 只给高度，等比换算
    ->addParagraph([
        ['text' => '段落里内嵌 icon（type=image run）：'],
        ['type' => 'image', 'path' => $images['icon'], 'width' => '24pt'],
        ['text' => '，与文字同流排布。'],
    ])
    ->addHeading('anchor 浮动图片（offset + behind 背景式）', 1)
    ->addImage($images['photo'], ['mode' => 'anchor', 'width' => '6cm', 'offset_x' => '1.5cm', 'offset_y' => '1cm', 'behind' => true, 'alt' => '背景图'])
    ->addParagraph(str_repeat('浮动图压在下方的正文文字，验证 anchor + behindDoc 双属性在 Word 与 WPS 中的渲染一致性。', 3))
    ->addHeading('data 二进制直插（无文件场景）', 1)
    ->addImage(['data' => (string) file_get_contents($images['icon']), 'width' => '3cm', 'align' => 'center']);
$imgExport->save($imagePath);
reportFile($imagePath, $generatedFiles);

// 回读：清单 + 二进制 + 落盘
$imgData = Import::read($imagePath, ['binary' => true, 'save_images' => $imageDir.'/extracted']);
echo '回读图片 '.count($imgData['images'])." 张：\n";
foreach ($imgData['images'] as $imageIndex => $image) {
    echo sprintf("  #%d %s %s %dx%dpx mode=%s 二进制=%dB 落盘=%s\n",
        $imageIndex + 1,
        $image['format'] ?? '?',
        basename((string) ($image['part'] ?? '?')),
        (int) ($image['width_px'] ?? 0),
        (int) ($image['height_px'] ?? 0),
        $image['mode'] ?? '?',
        strlen((string) ($image['binary'] ?? '')),
        ! empty($image['saved_path']) ? basename($image['saved_path']) : '-');
}
$zip = new ZipArchive;
$zip->open($imagePath);
$mediaCount = 0;
for ($entryIndex = 0; $entryIndex < $zip->numFiles; $entryIndex++) {
    if (str_starts_with((string) $zip->getNameIndex($entryIndex), 'word/media/')) {
        $mediaCount++;
    }
}
$zip->close();
echo "包内 media 部件 {$mediaCount} 个（4 次 logo 引用 + 1 次 icon 引用去重为 2，photo 独立 1）\n";

/* ====================================================================== 五、页眉页脚 / 目录 / 书签 */

section('五、页眉页脚（含图片与链接）、目录域、书签跳转');

$tocPath = $workDir.'/05_目录页眉书签.docx';
$tocExport = new Export();
$tocExport->setProperties(['title' => '目录与导航示例'])
    ->setHeader([
        'runs' => [
            ['text' => 'zxf/utils ', 'bold' => true, 'size' => 9],
            ['type' => 'image', 'path' => $images['logo'], 'width' => '2cm'],
            ['type' => 'link', 'text' => ' 文档中心', 'url' => 'https://docs.example.com'],
        ],
        'align' => 'center',
    ])
    ->setFooter(['page_number' => 'X/Y', 'align' => 'center'])
    ->addToc(['title' => '目录', 'depth' => 2])
    ->addHeading('第一章 体系结构', 1)
    ->addParagraph('本章讲解总体分层。')
    ->addHeading('1.1 读取层', 2)
    ->addParagraph('Import 基于 DOMXPath 精确结构匹配解析。')
    ->addHeading('1.2 写入层', 2)
    ->addParagraph('Export 块驱动，按 OOXML 顺序合规拼装。')
    ->addPageBreak()
    ->addBookmark('appendix')
    ->addHeading('附录 A 单位速查', 1)
    ->addParagraph([['text' => '回到目录顶部：', 'bold' => false], ['text' => '跳转第一章', 'anchor' => 'appendix']])
    ->addParagraph('（在 Word 中打开时，目录区域按 F9 即可生成条目；settings.xml 已写 updateFields 提示自动更新。）');
$tocExport->save($tocPath);
reportFile($tocPath, $generatedFiles);

$tocData = Import::read($tocPath, ['binary' => true]);
$headerEntry = $tocData['headers'][0] ?? [];
echo '页眉图片回读：'.count($headerEntry['images'] ?? []).
    ' 张（宿主 '.(($headerEntry['images'][0]['host_part'] ?? '无')).'，二进制 '.strlen((string) ($headerEntry['images'][0]['binary'] ?? ''))."B）\n";
echo '页眉链接回读：'.json_encode(array_column($headerEntry['links'] ?? [], 'url'))."\n";
echo '书签回读：'.json_encode(array_column($tocData['bookmarks'], 'name'), JSON_UNESCAPED_UNICODE)."\n";

/* ====================================================================== 六、页面布局 */

section('六、页面布局：横版 / 分栏 / Letter / 自定义边距');

$layoutPath = $workDir.'/06_页面布局.docx';
Export::write($layoutPath, [
    ['type' => 'heading', 'text' => '横版 Letter + 双栏', 'level' => 1],
    ['type' => 'paragraph', 'text' => '本档页面为 Letter 横版（12240×8391 缇），正文双栏、栏间距 0.5 英寸。页脚纯页码并关闭页眉默认下边框演示（本页眉无 border 键走默认下边框）。'],
    ['type' => 'paragraph', 'text' => '双栏排版常用于报纸式摘要、宣传页。跨栏回流由 Word / WPS 自动完成，导出端只声明 sectPr.cols。'],
    ['type' => 'page_break'],
    ['type' => 'heading', 'text' => 'A5 小册子', 'level' => 1],
    ['type' => 'paragraph', 'text' => '页面尺寸 A5（8391×11906 缇），适合移动端阅读的小册子。导入端按 Utils::PAGE_SIZES 全表反查识别纸型。'],
], [
    'page' => ['size' => 'Letter', 'orientation' => 'landscape', 'columns' => 2, 'column_space' => 720],
    'header' => ['text' => '横版分栏页眉'],
    'footer' => ['page_number' => 'PAGE', 'align' => 'right', 'border' => false],
]);
reportFile($layoutPath, $generatedFiles);

$layoutData = Import::read($layoutPath, ['images' => false]);
echo '页面回读：size='.$layoutData['page']['size'].' '.$layoutData['page']['orientation']
    .' columns='.$layoutData['page']['columns']."\n";
file_put_contents($workDir.'/06b_A5小册子.docx', Export::binaryFromArray(
    [['type' => 'heading', 'text' => 'A5 页面', 'level' => 1]],
    ['page' => ['size' => 'A5']]
));
reportFile($workDir.'/06b_A5小册子.docx', $generatedFiles);
echo 'A5 回读：size='.(Word::meta($workDir.'/06b_A5小册子.docx')['page']['size'] ?? '读不到')."\n";

/* ====================================================================== 七、读取实战 */

section('七、导入实战：段落 runs 样式、批注式解析选项、隐藏文字、上限');

$readPath = $workDir.'/07_导入实战.docx';
Export::write($readPath, [
    ['type' => 'paragraph', 'runs' => [
        ['text' => '可见文字 '],
        ['text' => '隐藏文字', 'vanish' => true],
        ['text' => '与可见尾缀'],
    ], 'align' => 'center', 'line_multiple' => 2],
    ['type' => 'paragraph', 'text' => "段落内软回车1\n软回车2，分页符在下一段之前。"],
    ['type' => 'page_break'],
    ['type' => 'paragraph', 'text' => '分页后的段落。'],
]);
$default = Import::read($readPath, ['images' => false]);
echo '默认读取（隐藏文字剔除）：'.json_encode($default['text'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n";
$withHidden = Import::read($readPath, ['images' => false, 'include_hidden' => true]);
echo 'include_hidden=true：'.(str_contains($withHidden['text'], '隐藏文字') ? '已含隐藏文字' : '仍未含')."\n";
echo "分页符回读：\\f 出现 ".substr_count($default['text'], "\f") . " 次；段落对齐="
    .json_encode($default['paragraphs'][0]['style']['align'] ?? '?')."\n";
echo '首 run 样式：'.json_encode($default['paragraphs'][0]['runs'][1]['style'] ?? [], JSON_UNESCAPED_UNICODE)."\n";

// max_chars 护栏
try {
    Import::read($readPath, ['images' => false, 'max_chars' => 4]);
} catch (LimitExceededException $exception) {
    echo "max_chars 护栏生效：{$exception->getMessage()}\n";
}

/* ====================================================================== 八、安全防线 */

section('八、安全：伪装包 / XXE / 宏 / 路径穿越 / 危险协议链接 / 落盘名清洗');

$evilDir = $workDir.'/evil';
if (! is_dir($evilDir) && ! mkdir($evilDir, 0755, true) && ! is_dir($evilDir)) {
    throw new RuntimeException('无法创建恶意样本目录');
}
$cleanBinary = Export::binaryFromArray([['type' => 'paragraph', 'text' => '基线段落']]);

// 伪装包
$fakePath = $evilDir.'/fake.docx';
file_put_contents($fakePath, 'this is not a zip file at all');
try {
    Word::text($fakePath);
} catch (InvalidFormatException $exception) {
    echo "伪装包被拒：{$exception->getMessage()}\n";
}

// XXE
$xxePath = $evilDir.'/xxe.docx';
file_put_contents($xxePath, $cleanBinary);
$zip = new ZipArchive;
$zip->open($xxePath);
$zip->addFromString('word/document.xml', "<?xml version=\"1.0\"?>\n<!DOCTYPE w:document [<!ENTITY x SYSTEM \"file:///etc/passwd\">]><w:document xmlns:w=\"http://schemas.openxmlformats.org/wordprocessingml/2006/main\"><w:body>&x;</w:body></w:document>");
$zip->close();
try {
    Word::text($xxePath);
} catch (SecurityViolationException $exception) {
    echo "XXE 被拒：{$exception->getMessage()}\n";
}

// 宏：默认拒、显式放行
$macroPath = $evilDir.'/macro.docx';
file_put_contents($macroPath, $cleanBinary);
$zip = new ZipArchive;
$zip->open($macroPath);
$zip->addFromString('word/vbaProject.bin', str_repeat('MA', 2048));
$zip->close();
try {
    Word::text($macroPath);
} catch (SecurityViolationException $exception) {
    echo "宏文档默认被拒：{$exception->getMessage()}\n";
}
$macroText = Word::text($macroPath, ['reject_macros' => false]);
echo "reject_macros=false 显式放行后正常解析（绝不执行宏）：「{$macroText}」\n";

// 路径穿越
$traversalPath = $evilDir.'/traversal.docx';
$zip = new ZipArchive;
$zip->open($traversalPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
$zip->addFromString('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"/>');
$zip->addFromString('word/document.xml', '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p/></w:body></w:document>');
$zip->addFromString('../escape.txt', 'x');
$zip->close();
try {
    Word::text($traversalPath);
} catch (SecurityViolationException $exception) {
    echo "路径穿越被拒：{$exception->getMessage()}\n";
}

// 危险协议链接（导出期拦截）
try {
    Export::binaryFromArray([['type' => 'paragraph', 'runs' => [['type' => 'link', 'text' => '点我', 'url' => 'javascript:alert(1)']]]]);
} catch (SecurityViolationException $exception) {
    echo "危险协议链接被拒：{$exception->getMessage()}\n";
}

// 落盘名清洗
$security = new Security();
echo 'safeFileName("../../evil.php") → '.$security->safeFileName('../../evil.php')."\n";

/* ====================================================================== 九、Response 与下载 */

section('九、Response 响应适配与 download()');

$response = new Response($cleanBinary, '示例/../下载 文档.docx');
echo "清洗后文件名：{$response->fileName()}\n";
echo '响应头：'.json_encode($response->headers(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n";
// 非框架 / CLI 场景：send() 自动落盘
if (PHP_SAPI === 'cli') {
    $saved = Response::saveCli($cleanBinary, 'CLI落盘示例.docx', $workDir);
    reportFile($saved, $generatedFiles);
}
// Web 场景（Laravel 内）：Word::download($name, $blocks, $options) 直接返回响应对象

/* ====================================================================== 十、单位换算 / 工具 */

section('十、单位换算与工具函数');

echo '1pt = '.Utils::pointsToTwips(1)." 缇；A4 宽 = ".Utils::A4_WIDTH." 缇\n";
echo '1cm = '.Utils::cmToEmu(1)." EMU；96dpi 下 1px = ".Utils::pxToEmu(1)." EMU\n";
echo "lengthToEmu('2in') = ".var_export(Utils::lengthToEmu('2in'), true)."\n";
echo "lengthToEmu('3parsecs') = ".var_export(Utils::lengthToEmu('3parsecs'), true)."（未知单位返回 null）\n";
echo "normalizeColor('#abc') = ".Utils::normalizeColor('#abc')."; Style::resolveColor('red') = ".Style::resolveColor('red')."\n";
echo 'resolvePageSize(A4, landscape) = '.json_encode(Utils::resolvePageSize('A4', true))."\n";

/* ====================================================================== 十一、进阶排版 */

section('十一、多分节 / 首页与奇偶页眉 / 批注 / 分栏符 / 页码起始');

$advancedPath = $workDir.'/11_进阶排版.docx';
$advanced = new Export();
$advanced->setPage('A4')
    ->setHeader('企业文件 · 请勿外传')                 // 默认页眉（奇数页）
    ->setHeader('【首页】年度经营分析', 'first')        // 首页页眉（自动开启首页不同 titlePg）
    ->setHeader('企业文件 · 偶数页', 'even')            // 偶数页页眉（自动开启奇偶页不同）
    ->setFooter(['page_number' => 'X/Y']);
$advanced->addHeading('第一章 总览', 1, ['comment' => ['text' => '此章需补充数据来源', 'author' => '王主编']]);
$advanced->addParagraph('以下为正文内容，批注可在 Word / WPS 审阅面板查看。');
$advanced->addComment('第二段的措辞再斟酌。', ['author' => '李编辑']);
// 分节：横版 A4 双栏，页码从 101 起，连续型分节符（冻结当时页面设置，其后修改不影响本节）
$advanced->addSectionBreak(['orientation' => 'landscape', 'columns' => 2, 'start_page' => 101, 'type' => 'continuous']);
$advanced->addParagraph([
    ['text' => '左栏文字', 'bold' => true],
    ['type' => 'column_break'],                        // 分栏符：强制换栏
    ['text' => '右栏文字'],
]);
// 再分节：回到竖版 A5 小开本
$advanced->addSectionBreak(['size' => 'A5', 'orientation' => 'portrait', 'columns' => 1]);
$advanced->addParagraph('A5 小开本节尾。');
$advanced->save($advancedPath);
reportFile($advancedPath, $generatedFiles);

$advancedData = Import::read($advancedPath, ['images' => false, 'comments' => true]);
echo '回读分节 '.count($advancedData['page_sections'])." 节：";
foreach ($advancedData['page_sections'] as $sectionIndex => $sectionInfo) {
    echo "#{$sectionIndex} {$sectionInfo['size']}/{$sectionInfo['orientation']}/{$sectionInfo['columns']}栏"
        .(isset($sectionInfo['start_page']) ? '/页码起'.$sectionInfo['start_page'] : '')
        .(isset($sectionInfo['section_type']) && $sectionInfo['section_type'] !== 'nextPage' ? '/'.$sectionInfo['section_type'] : ' ').'；';
}
echo "\n";
echo '页眉类型：'.implode(', ', array_column($advancedData['headers'], 'type'))."\n";
echo '批注 '.count($advancedData['comments'])." 条：";
foreach ($advancedData['comments'] as $commentId => $commentInfo) {
    echo "[#{$commentId} ".htmlspecialchars($commentInfo['author']).'：'.htmlspecialchars(str_replace("\n", '⏎', $commentInfo['text'])).'] ';
}
echo "\n分栏符回读 \\v 出现 ".substr_count($advancedData['text'], "\v")." 次\n";

/* ====================================================================== 十二、文件类型判定与 DDE 拦截 */

section('十二、结构级文件类型判定（Detector）与 DDE 危险域拦截');

// isWord：不信任扩展名，按 ZIP 中央目录结构判定
$liePath = $evilDir.'/冒充表格.xlsx';          // 内容是 docx、扩展名撒谎
file_put_contents($liePath, $cleanBinary);
echo '冒充 .xlsx 的 docx：Word::canRead='.var_export(Word::canRead($liePath), true)
    .'，isWord='.var_export(Word::isWord($liePath), true)."\n";
$noExtPath = $evilDir.'/无扩展名上传文件';      // 上传落地的临时文件常无扩展名
file_put_contents($noExtPath, $cleanBinary);
echo '无扩展名文件：isWord='.var_export(Word::isWord($noExtPath), true)
    .'，inspect kind='.(Word::inspect($noExtPath)['kind'] ?? '?')."\n";

// Detector 精细分发：区分 docx / docm（含宏）
$macroDetect = zxf\Utils\Office\Detector::detect($macroPath);
echo '含宏包 detect：kind='.$macroDetect['kind']
    .'，components='.implode('/', $macroDetect['components'] ?? [])."\n";

// DDE 危险域：读侧默认拒绝（参照 NVISO YARA 规则）
$ddeDoc = "<?xml version=\"1.0\"?>\n<w:document xmlns:w=\"http://schemas.openxmlformats.org/wordprocessingml/2006/main\"><w:body>"
    .'<w:p><w:fldChar w:fldCharType="begin"/></w:p>'
    .'<w:p><w:instrText xml:space="preserve"> DDEAUTO "cmd" "/c calc" </w:instrText></w:p>'
    .'<w:p><w:fldChar w:fldCharType="end"/></w:p>'
    .'</w:body></w:document>';
$ddePath = $evilDir.'/dde.docx';
file_put_contents($ddePath, $cleanBinary);
$zip = new ZipArchive;
$zip->open($ddePath);
$zip->addFromString('word/document.xml', $ddeDoc);
$zip->close();
try {
    Word::text($ddePath);
    echo "⚠ DDE 未被拦截！\n";
} catch (SecurityViolationException $exception) {
    echo "DDE 域默认被拒：{$exception->getMessage()}\n";
}
$ddeReport = Word::read($ddePath, ['reject_dde_fields' => false]);
echo 'reject_dde_fields=false 放行并报告：dangerous_fields='
    .json_encode($ddeReport['dangerous_fields'])."\n";

/* ====================================================================== 十三、页码格式 / 文字水印 / 封面页 */

section('十三、罗马页码 / 文字水印 / 封面页');

$coverPath = $workDir.'/13_封面水印报告.docx';
Word::write($coverPath, [
    ['type' => 'heading', 'text' => '一、总体情况', 'level' => 1],
    ['type' => 'paragraph', 'text' => '封面之后自动换页，正文页码从罗马 I 起算。'],
], [
    'cover' => ['title' => '季度经营分析报告', 'subtitle' => '战略发展部', 'meta' => ['编制：财务部', '审核：董事会'], 'date' => '2026-12-22'],
    'watermark' => ['text' => '机密 & 内部', 'color' => 'C00000', 'opacity' => 0.5],
    'page' => ['size' => 'A4', 'number_format' => 'upperRoman', 'start_page' => 1],
    'footer' => ['page_number' => 'X/Y'],
]);
reportFile($coverPath, $generatedFiles);
$coverData = Word::read($coverPath);
echo '封面标题进入回读文本：'.(str_contains($coverData['text'], '季度经营分析报告') ? '是' : '否')
    .'；页码格式回读：'.($coverData['page']['number_format'] ?? '无')."\n";
echo "水印位于页眉 VML（Word/WPS 打开可见红色斜排『机密 & 内部』），页脚显示 第 I 页 / 共 N 页。\n";

/* ====================================================================== 十四、嵌入附件与安全代码文件过滤 */

section('十四、嵌入附件（OLE Package）与代码文件过滤');

$attachmentFile = $workDir.'/示例附件_说明.txt';
file_put_contents($attachmentFile, "Word 安全附件示例\n包含中文 / English / 特殊字符 <>&\"'\n");
$attachmentDoc = $workDir.'/14_带附件与多样式.docx';
$attachmentExport = new zxf\Utils\Office\Word\Export;
$attachmentExport->addHeading('附件与解析演示', 1)
    ->addParagraph('下方嵌入两个安全附件（Word / WPS 双击可打开），并包含图片与表格。')
    ->addAttachment($attachmentFile)
    ->addAttachment(['path' => $attachmentFile, 'name' => '副本附件.txt'])
    ->addTable([['项目', '说明'], ['附件', 'OLE Package / ProgID=Package'], ['安全', '默认拒绝，opt-in 只读解析']], ['header' => true]);
$attachmentExport->save($attachmentDoc);
reportFile($attachmentDoc, $generatedFiles);

try {
    Word::read($attachmentDoc);
    echo "  ⚠ 默认策略未拒绝嵌入对象！\n";
} catch (zxf\Utils\Office\Word\Exception\SecurityViolationException $exception) {
    echo '  默认安全策略拒绝嵌入对象：'.mb_substr($exception->getMessage(), 0, 48)."…\n";
}
$attachmentData = Word::read($attachmentDoc, ['attachments' => true, 'attachment_binary' => true]);
echo '  opt-in 解析附件数='.count($attachmentData['attachments'])
    .'；首件名称='.($attachmentData['attachments'][0]['name'] ?? '无')
    .'；二进制一致='.(($attachmentData['attachments'][0]['binary'] ?? '') === file_get_contents($attachmentFile) ? '是' : '否')."\n";

$codeProbe = $workDir.'/filter_probe.php';
file_put_contents($codeProbe, "<?php echo 'never execute';\n");
echo '  Detector::isCodeFile(.php)='.var_export(zxf\Utils\Office\Detector::isCodeFile($codeProbe), true)
    .'；isCodeFile(.docx)='.var_export(zxf\Utils\Office\Detector::isCodeFile($attachmentDoc), true)."\n";
@unlink($codeProbe); // 验证完即清理，避免可执行脚本探针长期留在示例目录

/* ================================================== 中文排版进阶样式与多段页眉页脚 */

section('中文排版进阶样式与多段页眉页脚');
$layoutDoc = $workDir.'/进阶排版与页眉页脚.docx';
(new Export)
    ->setHeader([
        'align' => 'left',
        'paragraphs' => [
            ['text' => '项目技术报告', 'align' => 'left'],
            ['text' => '内部资料', 'align' => 'right', 'date' => 'Y年m月d日', 'file_name' => true],
        ],
    ])
    ->setFooter(['text' => '机密', 'page_number' => 'SECTIONPAGES'])
    ->addParagraph('中文避头尾与标点溢出示例', [
        'kinsoku' => true, 'word_wrap' => false, 'overflow_punct' => false,
        'snap_to_grid' => false, 'align' => 'both',
    ])
    ->addParagraph('', [
        'runs' => [
            ['text' => '着重号与字符底纹：', 'bold' => true],
            ['text' => '重点内容', 'emphasis' => 'dot', 'character_shading' => ['fill' => 'FFF2CC'],
                'lang' => ['val' => 'zh-CN', 'east_asia' => 'zh-CN']],
        ],
    ])
    ->save($layoutDoc);
reportFile($layoutDoc, $generatedFiles);
$layoutParsed = Word::read($layoutDoc);
echo '  段落=kingsoku '.var_export($layoutParsed['paragraphs'][0]['style']['kinsoku'] ?? false, true)
    .'，页眉文本='.($layoutParsed['headers'][0]['text'] ?? '')
    .'，页脚文本='.($layoutParsed['footers'][0]['text'] ?? '')."\n";

/* ============================================ 扩展红头、法定公文与商业模板 */

section('扩展红头文件、法定公文与商业模板');
$officialSamples = [
    '联合发文红头.docx' => OfficialDocument::jointRedHeader([
        'agencies' => ['××省教育厅', '××省财政厅'],
        'doc_number' => '教财联〔2026〕1号',
        'title' => '关于联合开展专项检查的通知',
        'body' => ['请各单位按照职责分工抓好落实。'],
        'copy_to' => '各直属单位',
    ]),
    '信函式红头.docx' => OfficialDocument::letterheadRedHeader([
        'agency' => '××集团有限公司',
        'doc_number' => '××函〔2026〕8号',
        'title' => '关于商洽合作事宜的函',
        'addressee' => '××研究院：',
        'body' => ['现就联合研发事宜函告如下。'],
        'issuer' => '××集团有限公司',
        'date' => '2026年12月23日',
    ]),
    '纪要式红头.docx' => OfficialDocument::minutesRedHeader([
        'meeting' => '××项目推进会',
        'doc_number' => '纪要〔2026〕3号',
        'time' => '2026年12月20日',
        'place' => '第一会议室',
        'body' => ['会议听取了项目进展汇报。'],
        'decisions' => ['按期完成阶段验收'],
    ]),
    '命令红头.docx' => OfficialDocument::command([
        'agency' => '××省人民政府',
        'order_no' => '128',
        'body' => ['授予×××同志先进工作者称号。'],
        'signer' => '省长 ×××',
    ]),
    '请示.docx' => OfficialDocument::request([
        'agency' => '××县教育局',
        'doc_number' => '××请〔2026〕4号',
        'title' => '关于追加教育经费的请示',
        'addressee' => '××县人民政府：',
        'body' => ['恳请批准追加本年度设备采购预算。'],
        'issuer' => '张局长',
        'date' => '2026年12月23日',
    ]),
    '发文稿纸.docx' => OfficialDocument::dispatchForm([
        'doc_number' => '××稿〔2026〕9号',
        'subject' => '关于××事项的通知',
        'body' => ['拟稿正文内容。'],
    ]),
];
foreach ($officialSamples as $name => $builder) {
    $path = $workDir.'/'.$name;
    $builder->save($path);
    reportFile($path, $generatedFiles);
}

$businessSamples = [
    '技术服务合同.docx' => BusinessDocument::contract([
        'company' => '××科技有限公司',
        'title' => '技术服务合同',
        'party_a' => ['名称' => '甲方公司', '地址' => '北京市'],
        'party_b' => ['名称' => '乙方公司', '地址' => '上海市'],
        'clauses' => [['title' => '第一条 服务内容', 'body' => ['乙方提供系统开发与运维服务。']], '第二条 保密义务'],
        'amount' => '¥100,000.00',
        'amount_upper' => '壹拾万元整',
    ]),
    '报价单.docx' => BusinessDocument::quotation([
        'company' => '××科技有限公司',
        'customer' => '××集团',
        'items' => [['1', '服务器', 'X1', '2', '5000', '10000', '含税']],
        'subtotal' => '10000',
        'total' => '10000',
        'total_upper' => '壹万元整',
    ]),
    '发票.docx' => BusinessDocument::invoice([
        'company' => '××科技有限公司',
        'buyer' => '××集团',
        'seller' => '××科技有限公司',
        'items' => [['技术服务费', '次', '1', '1000', '1000', '6%']],
        'total' => '1000',
        'total_upper' => '壹仟元整',
    ]),
    '个人简历.docx' => BusinessDocument::resume([
        'name' => '张三', 'phone' => '13800000000',
        'education' => ['2020-2024 ××大学 本科'], 'skills' => ['PHP', 'MySQL'],
    ]),
    '荣誉证书.docx' => BusinessDocument::certificate([
        'title' => '荣 誉 证 书', 'cert_no' => 'C-2026-001',
        'recipient' => '张三 同志：', 'content' => '在年度评选中表现突出，特发此证。',
        'issuer' => '××科技有限公司', 'date' => '2026年12月23日',
    ]),
    '邀请函.docx' => BusinessDocument::invitation([
        'company' => '××科技有限公司', 'title' => '邀 请 函',
        'addressee' => '××先生：', 'body' => ['诚邀您出席年度技术峰会。'],
        'schedule' => [['09:00', '开幕致辞', '主会场']],
    ]),
    '项目方案书.docx' => BusinessDocument::proposal([
        'title' => '数字化项目方案', 'subtitle' => '2026 年度',
        'chapters' => ['项目背景' => ['行业数字化趋势明显。']],
        'milestones' => [['一期', '需求调研', '张三', '2027-01']],
    ]),
];
foreach ($businessSamples as $name => $builder) {
    $path = $workDir.'/'.$name;
    $builder->save($path);
    reportFile($path, $generatedFiles);
}

/* ====================================================================== 收尾 */

section('全部生成文件清单');
echo "输出目录：".realpath($workDir)."\n共 ".count($generatedFiles)." 个文件：\n";
foreach ($generatedFiles as $file) {
    echo '  - '.$file.'（'.number_format(filesize($file))." 字节）\n";
}
echo "以上文件可直接用 WPS 文字 / Microsoft Word 逐一打开验证；已注册 FileCleaner 自动清理（7 天 / 200 个 / 200MB）。\n";
