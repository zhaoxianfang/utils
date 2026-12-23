# 完整示例集（Word）

> 可直接运行的完整脚本见 `src/Office/Word/examples.php`；以下为核心片段索引与说明。

## 1. 基础排版与样式

```php
use zxf\\Utils\\Office\\Word\\Word;

Word::write('/data/基础.docx', [
    ['type' => 'heading', 'text' => '一级标题', 'level' => 1, 'style' => ['color' => '1F3864']],
    ['type' => 'paragraph', 'text' => '普通段落，含 <>&"\\' 特殊字符'],
    ['type' => 'paragraph', 'runs' => [
        ['text' => '红色加粗', 'bold' => true, 'color' => 'C00000'],
        ['text' => ' 与蓝色斜体', 'italic' => true, 'color' => '0070C0'],
    ], 'style' => ['align' => 'center', 'line_spacing' => 1.5]],
    ['type' => 'rule'],
    ['type' => 'page_break'],
    ['type' => 'paragraph', 'text' => '新页面内容'],
]);
```

## 2. 表格、图片、列表与书签

```php
$export = \\zxf\\Utils\\Office\\Word\\Export::make()
    ->addHeading('销售报表', 1)
    ->addTable([['地区', '金额'], ['华东', 1280.5]], ['header' => true, 'widths' => [2400, 2400]])
    ->addImage('/data/chart.png', ['width' => 400])
    ->addList(['第一项', '第二项'], ['ordered' => true])
    ->addBookmark('summary', '汇总说明')
    ->addComment('请复核金额', ['author' => '财务']);
$export->save('/data/综合.docx');
```

## 3. 封面、水印、页码格式与分节

```php
Word::write('/data/正式报告.docx', $blocks, [
    'cover' => ['title' => '年度经营报告', 'subtitle' => '2026', 'meta' => ['部门' => '财务部']],
    'watermark' => ['text' => '机密 & 内部', 'color' => 'C00000', 'opacity' => 0.5, 'rotation' => 315],
    'page' => ['size' => 'A4', 'number_format' => 'upperRoman', 'start_page' => 1],
    'footer' => ['page_number' => 'X/Y'],
    'header_first' => '封面不显示页眉',
    'header_even' => ['text' => '偶数页页眉', 'page_number' => 'PAGE'],
]);
```

## 4. 附件插入与 opt-in 解析

```php
$export = \\zxf\\Utils\\Office\\Word\\Export::make()
    ->addParagraph('随附合同扫描件')
    ->addAttachment('/data/合同.txt', ['name' => '合同摘要.txt']);
$export->save('/data/带附件.docx');

// 默认拒绝嵌入对象；仅在可信来源下 opt-in 只读解析
$data = Word::read('/data/带附件.docx', [
    'attachments' => true,
    'attachment_binary' => true,
    'save_attachments' => '/data/extracted',
]);
```

## 5. 导入解析、代码文件过滤与自动清理

```php
use zxf\\Utils\\Office\\{Detector, FileCleaner, FileGuard};

if (Detector::isCodeFile($upload) || ! Detector::isDocument($upload)) {
    throw new RuntimeException('仅允许上传合法的 Word 文档');
}
$data = Word::read($upload, ['images' => true, 'comments' => true, 'save_images' => '/data/img']);
FileGuard::protectUploadDir('/data/exports');
FileCleaner::register('/data/exports', ['max_age' => 86400, 'max_files' => 500, 'max_bytes' => 524288000]);
```
