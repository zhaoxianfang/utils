# Word / WPS 文档类库 · 超级详细文档

> 命名空间：`zxf\\Utils\\Office\\Word`　|　零第三方依赖　|　支持 PHP 8.2 ~ 8.6　|　与 Excel 模块完全独立

## 文档导航

| 编号 | 文档 | 内容 |
|---|---|---|
| 00 | 目录与快速导航 | 本文：模块定位、5 分钟上手、文档索引 |
| 01 | 架构与文件结构 | 文件职责、类关系、共享基础设施边界、独立性实证 |
| 02 | 快速上手与多框架 | 原生 PHP / Laravel / ThinkPHP / Symfony / Yii / CLI 接入 |
| 03 | 全部方法与接口 | 全部 6 个类共 90 个公开方法的签名与参数表 |
| 04 | 导出选项字典 | 所有导出配置、页面/样式/页眉页脚/水印/封面/内容块/样式字段全枚举 |
| 05 | 导入选项与返回结构 | 所有读取配置、安全选项、返回结构全字段解析 |
| 06 | 安全与性能 | 防注入/防伪装/0444 只读/自动清理/内存与磁盘保护 |
| 07 | 完整示例集 | 覆盖全部功能的分层可运行示例代码 |
| 08 | 样式、段落排版与页面设置完整参考 | 字符/段落样式全部键、单位换算、页面边框/分栏/页眉页脚与示例 |
| 09 | 公文格式、红头文件与内容填空模板 | GB/T 9704 版心、红头/通知/汇报表/公函/纪要/填空模板全部方法、参数与示例 |
| 10 | 扩展红头、法定公文与商业模板完整参考 | 联合发文/信函式/纪要式/命令式红头、9 类法定公文、14 类商业模板、30 个样式预设与示例 |

## 5 分钟上手

```php
use zxf\\Utils\\Office\\Word\\Word;

// 1. 一行写出文档（自动 0444 只读落盘）
Word::write('/data/exports/报告.docx', [
    ['type' => 'heading', 'text' => '一、总览', 'level' => 1],
    ['type' => 'paragraph', 'text' => '本季度营收稳健增长，中英文 mixed <>&"\\' 均安全转义。'],
    ['type' => 'table', 'rows' => [['地区', '金额'], ['华东', '¥1,280.00']], 'header' => true],
    ['type' => 'image', 'path' => '/data/images/chart.png', 'width' => 420],
], [
    'cover' => ['title' => '季度经营分析报告', 'subtitle' => '2026 Q3'],
    'page' => ['size' => 'A4', 'orientation' => 'portrait', 'number_format' => 'upperRoman'],
    'watermark' => ['text' => '机密', 'color' => 'C00000', 'opacity' => 0.45, 'rotation' => 315],
    'footer' => ['page_number' => 'X/Y'],
]);

// 2. 一行读取解析
$data = Word::read('/data/exports/报告.docx', ['images' => true, 'comments' => true]);
echo $data['text'];
```

## 与其他文档的关系

- 上级概览：`src/Office/Word/README.md`、`README.md`
- 可运行示例：`src/Office/Word/examples.php`
- 共享基础设施：`src/Office/{Detector,FileGuard,FileCleaner,OfficeUtil,DownloadResponse,ZipSecurity}.php`
