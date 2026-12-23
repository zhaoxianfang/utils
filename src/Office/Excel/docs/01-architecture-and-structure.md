# 架构与文件结构

## 目录树

```
src/Office/
├── Detector.php            共享：文件类型结构级判定（防扩展名伪装、代码文件过滤）
├── FileGuard.php           共享：系统目录写保护、0444 只读、磁盘预算、.htaccess/nginx
├── FileCleaner.php         共享：过期/超额文件自动清理、shutdown 钩子
├── OfficeUtil.php          共享：XML 转义、文件名清洗、数值无损格式化、内存图片尺寸探测
├── ZipWriter.php           共享：纯内存 ZIP 打包器（零临时文件、无需 ext-zip）
├── DownloadResponse.php    共享：多框架响应适配与 CLI 安全落盘基类
├── ZipSecurity.php         共享：ZIP 炸弹/XXE/图片 magic/路径穿越防护基类
└── Excel/                  ← 本模块（与 Word 完全独立）
    ├── Excel.php           门面：一行式读写、转换、quick/pivot、检测
    ├── Export.php          构建器：OOXML 包生成、样式/公式/条件格式/双厂商图片/附件
    ├── Import.php          读取器：流式/筛选/样式/公式/WPS DISPIMG/MS 365 图片/附件
    ├── Csv.php             CSV 流式读写与公式注入防护
    ├── Formula.php         纯 PHP 安全公式解析与求值引擎（导出缓存值/导入补全）
    ├── FormulaError.php    公式求值内部错误信号（携带 Excel 错误码）
    ├── Structured.php      结构化二维数组解析器（sheet_序号/row_序号/坐标或自定义列名）
    ├── Macro.php           VBA 宏静态分析与安全剥离（CFB + MS-OVBA 只读解析）
    ├── Security.php        继承 ZipSecurity + Excel 专属公式风险分级
    ├── Cell.php            坐标/区域解析与共享工具委托
    ├── Style.php           样式常量与快捷构造
    ├── Response.php        继承 DownloadResponse，Excel 专属 MIME 与白名单
    ├── Exception/          5 个语义异常（均继承 RuntimeException）
    ├── docs/               本超级详细文档
    ├── README.md           精简使用手册
    └── examples.php        可直接运行的功能示例
```

## 类关系

```
Excel\Excel (门面)
   ├── Excel\Export ──► Excel\Cell ──► OfficeUtil
   │                 ├─► Excel\Formula（写入公式缓存值）
   │                 ├─► ZipWriter（纯内存打包，无临时文件）
   │                 └─► FileGuard（仅 save() 落盘时）
   ├── Excel\Import ──► Excel\Security ──► ZipSecurity ──► OfficeUtil
   │                 ├─► Excel\Formula（补全缺失缓存值）
   │                 └─► FileGuard
   ├── Excel\Structured ──► Excel\Excel / Excel\Cell（自定义列名与图片路径回填）
   ├── Excel\Macro ────► Excel\Security / ZipWriter / FileGuard（只读宏分析与剥离）
   ├── Excel\Csv ────► Excel\Formula ──► FileGuard
   ├── Excel\Response ──► DownloadResponse ──► FileGuard
   └── Detector (结构级类型判定)
```

## 独立性保证

Excel 模块源码中**零处引用** `zxf\\Utils\\Office\\Word` 命名空间；Word 模块亦零处引用 Excel。
两侧仅共同依赖 `zxf\\Utils\\Office` 根层共享基础设施（含 ZipWriter）；单元测试
`OfficeCleanerGuardTest::testIndependenceAndSharedInfrastructure` 静态扫描两侧全部 PHP 源码强制断言。

## 双厂商图片承载机制

| 模式 | 常量 | 承载结构 | 兼容厂商 |
|---|---|---|---|
| 标准绘图 | `Export::IMAGE_MODE_EXCEL` | `xl/drawings/drawingN.xml` + `<xdr:twoCellAnchor>` | Microsoft Excel / WPS / LibreOffice |
| 单元格内嵌 | `Export::IMAGE_MODE_WPS` | `xl/cellimages.xml` + `xl/_rels/workbook.xml.rels` 私有关系 `http://www.wps.cn/officeDocument/2020/cellImage` + `_xlfn.DISPIMG("ID_xxx",1)` | WPS 表格（核心关系缺失会导致图片不显示） |

导入侧支持**三通道**回读：WPS `DISPIMG` / `cellimages.xml`、Microsoft 365 `richValueRel` / `INCELL`、标准 `drawing` 锚点。
