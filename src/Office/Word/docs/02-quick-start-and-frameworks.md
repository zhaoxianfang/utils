# 快速上手与多框架接入

## 安装与引导

```bash
composer install
require '/path/to/vendor/autoload.php';
```

本库不依赖任何框架；`Response::make()` 会**自动探测**宿主框架并返回其原生响应对象。

## 原生 PHP

```php
use zxf\\Utils\\Office\\Word\\Word;
use zxf\\Utils\\Office\\Word\\Response;

$binary = Word::binary([['type' => 'paragraph', 'text' => 'Hello Word']]);
Response::make($binary, 'hello.docx')->send(); // 发送下载头 + 二进制
```

## Laravel / ThinkPHP / Symfony / Yii

```php
// Laravel：Response::make() 自动返回 Illuminate\\Http\\Response
return Response::make($binary, '报表.docx');

// ThinkPHP：自动返回 think\\Response 实例
return Response::make($binary, '报表.docx');

// Symfony / Yii 等：取原生值对象再按框架方式包装
$response = new Response($binary, '报表.docx');
return new \\Symfony\\Component\\HttpFoundation\\Response(
    $response->body(), 200, $response->headers()
);
```

`headers()` 已包含：`Content-Type`、`Content-Disposition`（ASCII + UTF-8 `filename*` 双写）、
`Content-Length`、`Cache-Control: no-store`、`X-Content-Type-Options: nosniff`，防 HTTP 头注入。

## 零临时文件直出下载（推荐）

`Word::download()`、`Word::response()`、`Export::downloadAs()`、`Export::responseFromArray()`
与链式 `Export::download()` 均由数组数据经共享 `ZipWriter` **纯内存**打包，
Web 环境不写任何服务器临时文件、不需要 `ext-zip`，直接把 docx 二进制作为 HTTP 响应输出：

```php
use zxf\Utils\Office\Word\Word;
use zxf\Utils\Office\Word\Export;

// 原生 PHP：直接由数据构造并输出浏览器下载，全程无临时文件
Word::download('季度报告.docx', [
    ['type' => 'heading', 'text' => '季度经营分析', 'level' => 1],
    ['type' => 'paragraph', 'text' => '营收稳健增长。'],
], ['footer' => ['page_number' => 'X/Y']])->send();

// Laravel / ThinkPHP：直接 return，框架按原生响应对象发送（零临时文件）
return Word::download('季度报告.docx', $blocks, $options);

// 链式构建器同样零临时文件
(new Export())->addBlock(['type' => 'paragraph', 'text' => 'Hello'])->download('hello.docx');
```

> 需要把结果**保存到服务器**时，才调用 `Word::write()` / `Export::save()`，
> 落盘文件统一 0444 只读并受 `FileGuard` 与 `FileCleaner` 保护。
> 图片尺寸探测由 `OfficeUtil::imageSize()` 纯内存解析头信息，同样不写临时文件。

## CLI 环境

```php
// send() 在 CLI 下自动落盘到 sys_get_temp_dir()，并把路径写入 STDERR
Response::make($binary, '报表.docx')->send();

// 或显式落盘到业务目录（自动 0444 只读）
$path = Response::saveCli($binary, '报表.docx', '/data/www/storage/exports');
```

## 目录加固与自动清理（生产建议）

```php
use zxf\\Utils\\Office\\FileGuard;
use zxf\\Utils\\Office\\FileCleaner;

// 部署时一次性加固：生成 .htaccess（禁脚本执行 + 附件化）与 index.html，返回 nginx 片段
FileGuard::protectUploadDir('/data/www/storage/exports');

// 应用入口注册 shutdown 自动清理：7 天 / 500 个 / 500MB
FileCleaner::register('/data/www/storage/exports', [
    'max_age' => 604800, 'max_files' => 500, 'max_bytes' => 524288000,
]);
```
