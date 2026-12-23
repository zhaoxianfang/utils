# 完整示例集（Excel）

> 可直接运行的完整脚本见 `src/Office/Excel/examples.php`；以下为核心片段索引与说明。

## 1. 零配置 quick 与透视 pivot

```php
use zxf\\Utils\\Office\\Excel\\Excel;

$path = Excel::quick('/data/订单.xlsx', $rows); // 自动列宽 + 冻结 A2 + 自动筛选
$pivot = Excel::pivot($rows, ['客户'], [
    '总金额' => ['column' => '金额', 'func' => 'sum'],
    '单数'   => ['column' => '订单号', 'func' => 'count'],
    '平均单' => ['column' => '金额', 'func' => 'avg'],
    '最大单' => ['column' => '金额', 'func' => 'max'],
    '最小单' => ['column' => '金额', 'func' => 'min'],
]);
Excel::write('/data/透视.xlsx', $pivot);
```

## 2. 多工作表、样式、公式、条件格式与数据验证

```php
use zxf\\Utils\\Office\\Excel\\Export;
use zxf\\Utils\\Office\\Excel\\Style;

Export::make()
    ->addSheet('销售明细', $rows, [
        'header' => true,
        'widths' => 'auto',
        'freeze' => 'A2',
        'autofilter' => true,
        'formulas' => ['F2' => 'D2*E2'],
        'styles' => ['A1:F1' => ['bold' => true, 'color' => 'FFFFFF', 'fill' => '1F3864']],
        'conditional_formats' => [['range' => 'D2:D100', 'type' => 'cellIs', 'operator' => 'greaterThan', 'formula' => '1000', 'color' => 'C00000']],
        'data_validations' => [['range' => 'C2:C100', 'type' => 'list', 'formula1' => '"完成,进行中,待审"']],
        'comments' => ['F2' => '含税金额'],
        'merges' => ['A101:F101'],
    ])
    ->addSheet('汇总', $summary, ['header' => true, 'widths' => 'auto'])
    ->save('/data/全功能报表.xlsx');
```

## 3. 双厂商图片与附件

```php
// WPS 单元格内嵌图片（含私有 cellImage 关系，WPS 打开可见）
Export::make()->setImageMode(Export::IMAGE_MODE_WPS)
    ->addSheet('图片矩阵', [['编号', '图片'], [1, null]], [
        'images' => [['cell' => 'B2', 'path' => '/data/logo.png']],
    ])->save('/data/WPS_多表带图片导出.xlsx');

// Microsoft Excel 标准绘图模式 + 附件
Export::make()->setImageMode(Export::IMAGE_MODE_EXCEL)
    ->addSheet('资产', [['编号', '照片'], [1, null]], [
        'images' => [['cell' => 'B2', 'path' => '/data/photo.jpg']],
        'attachments' => [['cell' => 'C2', 'path' => '/data/资产清单.txt']],
    ])->save('/data/Office_带图片附件.xlsx');
```

## 4. 导入解析、CSV 转换与安全过滤

```php
use zxf\\Utils\\Office\\{Detector, FileCleaner, FileGuard};
use zxf\\Utils\\Office\\Excel\\{Excel, Csv};

if (Detector::isCodeFile($upload) || ! Excel::isExcel($upload)) {
    throw new RuntimeException('仅允许合法表格文件');
}
$data = Excel::read($upload, [
    'header' => true,
    'include_formulas' => true,
    'image_path' => '/data/extracted_images',
    'attachments' => true,
    'attachment_path' => '/data/extracted_attachments',
]);

Csv::write('/data/明细.csv', $data['销售明细']['rows'], ['escape_formula' => true]);
Excel::fromCsv('/data/明细.csv', '/data/明细.xlsx');

FileGuard::protectUploadDir('/data/exports');
FileCleaner::register('/data/exports', ['max_age' => 86400, 'max_files' => 500]);
```

## 5. 上传表格直接解析为结构化二维数组（含自定义列名与单元格图片）

```php
use zxf\Utils\Office\Excel\Excel;

// 5.1 默认坐标键：sheet1 => ['title' => '表1', 'rows' => ['row_1' => ['A1' => '...', ...]]]
$raw = Excel::structured('/data/upload/体测报告.xlsx', [
    'image_path' => '/data/uploads/excel_images',  // 单元格图片 0444 落盘并回填路径
    'image_namer' => fn ($sheet, $row, $col, $letter, $ext) => "{$col}.{$ext}",
]);

// 5.2 自定义列名：按工作表顺序配置，1 起始序号或列字母均可
$named = Excel::structured('/data/upload/体测报告.xlsx', [
    'image_path' => '/data/uploads/excel_images',
    'image_url_prefix' => '/uploads/excel_images',
    'columns' => [
        [1 => 'index', 2 => 'name', 3 => 'avatar', 4 => 'gender', 5 => 'age',
         6 => 'height', 7 => 'body_weight', 8 => 'vital_capacity', 9 => 'result'],
        ['A' => 'item', 'B' => 'value'],
    ],
    'skip_empty_rows' => true,
]);

$row3 = $named['sheet1']['rows']['row_3'];
// ['index' => '1001', 'name' => '张三', 'avatar' => '/uploads/excel_images/3.png', 'result' => '合格', ...]
```

## 6. 行/列/单元格高级样式与 VBA 宏静态分析

```php
use zxf\Utils\Office\Excel\Export;
use zxf\Utils\Office\Excel\Excel;

Export::make()->addSheet('工资表', [
    ['姓名', '基本工资'],
    ['张三', 12000],
], [
    'styles'        => ['A2' => ['vert_align' => 'superscript', 'quote_prefix' => true,
                                 'protection' => ['locked' => false, 'hidden' => true]]],
    'rowStyles'     => ['1:1' => ['bold' => true, 'fill' => 'D9E1F2']],
    'columnStyles'  => ['B:B' => ['format' => '"¥"#,##0.00', 'align' => 'right']],
    'widths'        => ['A' => 18, 'B' => 20],
])->save('/data/工资表.xlsx');

// 宏只读静态分析：绝不执行 VBA
$report = Excel::macroInfo('/data/upload/历史报表.xlsm', ['include_source' => true]);
if ($report['risk_level'] === 'high') {
    Excel::stripMacros('/data/upload/历史报表.xlsm', '/data/exports/历史报表_无宏.xlsx');
}
```
