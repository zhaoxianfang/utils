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
└── Word/                   ← 本模块（与 Excel 完全独立）
    ├── Word.php            门面：一行式读写、检测、构建器/读取器工厂
    ├── Export.php          构建器：块渲染、页面/分节/页眉页脚/水印/封面/附件
    ├── Import.php          读取器：段落/表格/样式/分节/图片/附件/批注/超链接
    ├── Security.php        继承 ZipSecurity + Word 专属 DDE 域指令扫描
    ├── Style.php           WordprocessingML 样式与单位 XML 片段生成
    ├── Utils.php           单位换算（磅/缇/EMU/像素）与纸张规格
    ├── Response.php        继承 DownloadResponse，Word 专属 MIME 与白名单
    ├── Exception/          5 个语义异常（均继承 RuntimeException）
    ├── docs/               本超级详细文档
    ├── README.md           精简使用手册
    └── examples.php        可直接运行的功能示例
```

## 类关系

```
Word\Word (门面)
   ├── Word\Export ──► Word\Style ──► Word\Utils ──► OfficeUtil
   │                 ├─► ZipWriter（纯内存打包，无临时文件）
   │                 └─► FileGuard（仅 save() 落盘时）
   ├── Word\Import ──► Word\Security ──► ZipSecurity ──► OfficeUtil
   │                 └─► FileGuard
   ├── Word\Response ──► DownloadResponse ──► FileGuard
   └── Detector (结构级类型判定)
```

## 独立性保证

Word 模块源码中**零处引用** `zxf\\Utils\\Office\\Excel` 命名空间；Excel 模块亦零处引用 Word。
两侧仅共同依赖 `zxf\\Utils\\Office` 根层的共享基础设施（Detector / FileGuard / FileCleaner /
OfficeUtil / ZipWriter / DownloadResponse / ZipSecurity），且这些基类**不反向依赖**任何子模块。
单元测试 `OfficeCleanerGuardTest::testIndependenceAndSharedInfrastructure` 静态扫描两侧全部 PHP 源码强制断言此约束。

## 设计原则

1. **简单易读**：不引入复杂抽象层；所有 OOXML 片段由直白的字符串拼接生成，便于排查。
2. **零重复逻辑**：Word 与 Excel 完全相同的工具、安全基类、响应基类均抽至根层共享，子模块只保留各自差异。
3. **安全默认**：所有落盘文件 0444 只读；宏、嵌入对象、危险域指令默认拒绝；XML 解析禁用外部实体；解压项限流。
4. **双厂商兼容**：严格遵循 ECMA-376，针对 WPS 文字与 Microsoft Word 的实际解析差异做兼容处理（页眉 VML 水印、页码 `w:pgNumType`、分节 `sectPr`）。
