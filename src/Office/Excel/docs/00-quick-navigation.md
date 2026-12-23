# Excel / WPS 表格类库 · 超级详细文档

> 命名空间：`zxf\\Utils\\Office\\Excel`　|　零第三方依赖　|　支持 PHP 8.2 ~ 8.6　|　与 Word 模块完全独立

## 文档导航

| 编号 | 文档 | 内容 |
|---|---|---|
| 00 | 目录与快速导航 | 本文：模块定位、5 分钟上手、文档索引 |
| 01 | 架构与文件结构 | 文件职责、类关系、共享基础设施边界、独立性实证 |
| 02 | 快速上手与多框架 | 原生 PHP / Laravel / ThinkPHP / Symfony / Yii / CLI 接入 |
| 03 | 全部方法与接口 | 全部 106 个公开方法的签名与参数表 |
| 04 | 导出选项字典 | 所有导出/工作表配置、样式/公式/条件格式/数据验证/图片/附件全枚举 |
| 05 | 导入与 CSV 选项字典 | 所有读取选项、Csv 全部选项、返回结构、WPS/Office/365 三通道图片 |
| 06 | 安全与性能 | 公式注入/CSV 注入/0444 只读/自动清理/内存与磁盘保护 |
| 07 | 完整示例集 | 覆盖全部功能的分层可运行示例代码 |
| 08 | 单元格生成与处理完整参考 | 单元格全部操作、类与方法、样式键、类型、富文本、批注、公式、结构化解析与示例 |
| 09 | 财务复杂公式与数据格式 | 180+ 财务/统计/债券/日期函数、数组常量、迭代计算、会计格式、8 类 Finance 财务模型 |
| 10 | 复杂表格数据处理与智能识别 | 表头/16 类列类型识别、数据画像、清洗去重、18 种筛选、排序、9 种聚合、透视/逆透视、关联、差异比对与结构化互转 |

## 5 分钟上手

```php
use zxf\\Utils\\Office\\Excel\\Excel;

// 1. 零配置快速导出（自动列宽、冻结、筛选、0444 只读落盘）
Excel::quick('/data/exports/订单.xlsx', [
    ['订单号', '客户', '金额', '日期'],
    ['SO-001', '甲公司', 1250.5, '2026-01-05'],
    ['SO-002', '乙公司', 980, '2026-01-06'],
]);

// 2. 分组聚合透视
$pivot = Excel::pivot($rows, ['客户'], [
    '总金额' => ['column' => '金额', 'func' => 'sum'],
    '单数'   => ['column' => '订单号', 'func' => 'count'],
    '最大单' => ['column' => '金额', 'func' => 'max'],
]);
Excel::write('/data/exports/透视.xlsx', $pivot);

// 3. 读取解析
$data = Excel::read('/data/exports/订单.xlsx', ['header' => true, 'include_image_data' => true]);
```

## 与其他文档的关系

- 上级概览：`src/Office/Excel/README.md`、`README.md`
- 可运行示例：`src/Office/Excel/examples.php`
- 共享基础设施：`src/Office/{Detector,FileGuard,FileCleaner,OfficeUtil,DownloadResponse,ZipSecurity}.php`
