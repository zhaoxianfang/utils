# 快速上手与多框架接入

## 安装与引导

```bash
composer install
require '/path/to/vendor/autoload.php';
```

`Response::make()` 自动探测 Laravel / ThinkPHP 并返回原生响应对象；其他框架使用 `headers()` + `body()` 包装。

## 原生 PHP / Laravel / ThinkPHP

```php
use zxf\\Utils\\Office\\Excel\\{Excel, Response};

$binary = Excel::binary(['销售' => [['地区', '金额'], ['华东', 1280.5]]]);
Response::make($binary, '销售报表.xlsx')->send();
```

## Symfony / Yii

```php
$response = new Response($binary, '销售报表.xlsx');
return new \\Symfony\\Component\\HttpFoundation\\Response($response->body(), 200, $response->headers());
```

## 零临时文件直出下载（推荐）

`Excel::download()`、`Excel::response()`、`Export::downloadAs()`
与链式 `Export::download()` 均由数组数据经共享 `ZipWriter` **纯内存**打包，
Web 环境不写任何服务器临时文件、不需要 `ext-zip`，直接把 xlsx/csv 二进制作为 HTTP 响应输出：

```php
use zxf\\Utils\\Office\\Excel\\Excel;
use zxf\\Utils\\Office\\Excel\\Export;

// 原生 PHP：直接由数据构造并输出浏览器下载，全程无临时文件
Excel::download('销售报表.xlsx', [
    '销售' => ['rows' => [['地区', '金额'], ['华东', 1280.5]], 'merge' => ['A1:B1']],
])->send();

// CSV 同样零临时文件（含公式注入防护）
Excel::download('明细.csv', [['地区', '金额'], ['华东', 1280.5]])->send();

// Laravel / ThinkPHP：直接 return，框架按原生响应对象发送（零临时文件）
return Excel::download('销售报表.xlsx', $sheets, $options);

// 链式构建器同样零临时文件
Export::make()->addSheet('数据', [['A', 1]])->download('数据.xlsx');
```

> 需要把结果**保存到服务器**时，才调用 `Excel::write()` / `Export::save()`，
> 落盘文件统一 0444 只读并受 `FileGuard` 与 `FileCleaner` 保护。

## CLI 落盘

```php
$path = Response::saveCli($binary, '销售报表.xlsx', '/data/www/storage/exports');
// 非 xlsx/xlsm/csv 后缀自动追加 .xlsx；写盘后强制 0444 只读
```

## 目录加固与自动清理（生产建议）

```php
use zxf\\Utils\\Office\\{FileCleaner, FileGuard};

FileGuard::protectUploadDir('/data/www/storage/exports');
FileCleaner::register('/data/www/storage/exports', [
    'max_age' => 604800, 'max_files' => 500, 'max_bytes' => 524288000,
]);
```
