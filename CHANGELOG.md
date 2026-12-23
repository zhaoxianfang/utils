# 变更记录

本项目的所有重要变更都会记录在此文件中。

## [未发布] — 公式链路修复、工作簿级开关与定义名称求值

- **修复公式不生效**：yoc `ExcelComplexExportController::buildFinancialWorkbook()` 首张工作表补齐 `'formulas' => true`，使 `=C2-D2`、`=E2/C2`、`=SUM(C2:C4)` 等写入 `<f>` 公式与 `<v>` 真实计算缓存值，不再以共享字符串形式展示公式表达式；回读断言新增错误码检查与财务场景精确数值校验。
- **工作簿级公式开关**：`Excel\Export` 新增 `setFormulas(bool $enabled = true)` 与 `Export::saveAs()`/`Excel::write()` 的顶层 `formulas` 布尔选项，开启后所有工作表以 `=` 开头的文本统一写为公式；单表 `'formulas' => false` 可覆盖全局设置，高危公式仍被安全闸拒绝。
- **公式引擎能力扩展**：`Formula` 新增 `setDefinedNames()` 与构造第三参数，支持中文工作簿定义名称、跨表区域与常量表达式（循环定义返回 `#NAME?`）；`tokenize()` 采用严格 UTF-8 逐码点标识符解析，保留游标单调递增防护；`toNumber()`/`DATEVALUE` 支持 `DateTimeInterface` 与 ISO 日期文本按 1900 规则转为序列号，使日期单元格可直接参与 `=G5-G2`、`=YEAR(G5)` 等日期公式；`Export::initFormulaEngine()` 注入定义名称、日期序列号与显式 `['formula'=>...,'value'=>...]` 权威缓存值，`Import::evaluateWorkbookFormulas()` 同步注入定义名称。
- **验证与文档**：新增 `OfficeHardeningTest` 两项回归（工作簿级公式开关与财务链式公式、定义名称/日期计算/显式缓存），全量 **338/338 ALL PASSED**、286 文件 LINT PASSED；更新 Excel 导出选项与 API 文档。

## [未发布] — 第二轮深度风险排查、原子落盘与解析边界加固

- **公式通配符与正则安全**：`Formula::wildcardMatch()` 改为逐字符 `preg_quote()` + 惰性量词 + `~*`/`~?`/`~~` 转义，修复 `"a/b*"` 触发 `preg_match(): Unknown modifier`、`"[a-z]*"` 被误当正则字符类、`"(a+)+"` 回溯耗尽等正则注入/计算错误；`SEARCH` 同步采用相同安全转义；`CHAR()` 限制 1..255，消除 PHP 8.4+ `chr()` 越界弃用警告。
- **XML 合法性与文档完整性**：`OfficeUtil::escapeXml()` 先以 `ENT_SUBSTITUTE` 归一化非法 UTF-8，再剔除 XML 1.0 全部非字符码点（U+FDD0..U+FDEF、U+FFFE/U+FFFF 及 16 个平面末两位），杜绝输入含 U+FFFE 等字符时生成 Word/Excel 报「文件已损坏」的 OOXML；`Word\Security::scanFieldDirectives()` 对相邻 `w:instrText` 按 Word 原语义直接拼接，拦截 `"DD"+"EAUTO"` 拆分绕过。
- **CSV 编码与数据清洗**：`Csv::iterate()` 在 AUTO 编码探测时采样首行之后的非 ASCII 内容（最多 8KB / 16 行），修复首行纯 ASCII 表头 + GB18030 正文整表乱码；字段统一清洗 NUL 与 XML/JSON 不兼容控制字符（保留 `\t\r\n`）。
- **原子只读落盘**：新增 `FileGuard::writeReadOnly()`，统一改造 Word/Excel/CSV/图片/附件/宏剥离/CLI 下载共 8 处落盘点，采用独占创建、分块写入字节数校验、先降权 0444 再原子 rename，消除 TOCTOU 与部分写入风险；`ZipSecurity::buildSavePath()` 追加系统关键目录写保护。
- **畸形输入与资源边界**：`Macro::readCfbStreams()` 限制 FAT 扇区总量 ≤1024，防止畸形 CFB 头部把 FAT 表放大到 GB 级内存；`Structured::format()` 仅以真实行数组长度为准并限制列索引 < XFD，阻断畸形 `max_row` 百万级空循环；`Excel\Import::resolveSharedString()` 对越界/空/负索引返回 `null`，不复用第 0 项；`ZipWriter` DOS 年份钳制到 1980..2107；`Word\Import` 增加 `__destruct` 兜底释放 ZIP 句柄；yoc `StructuredImportController` 限制列名 JSON 64KB/深度 8、URL 前缀 512 字节。
- **验证与扩展**：`OfficeHardeningTest` 扩展至 18 项，全量 **336/336 ALL PASSED**、286 文件 LINT PASSED。

## [未发布] — 全链路健壮性审计、边界修复与安全加固

- **高危漏洞修复**：`Excel\Formula::tokenize()` 改为 ASCII 字节判定并增加 token 数上限保护，彻底消除未加引号中文/全角字符导致游标停滞与内存耗尽（DoS）的问题；`Word\Security::scanFieldDirectives()` 先解码 XML 实体再折叠空白/控制字符，堵住 `DDE&#x9;AUTO`、`&#68;DEAUTO` 等危险域混淆绕过；`Macro::readCfbStreams()` 目录树遍历增加 visited 集合、DIFAT 链增加去重与上限，防止恶意 CFB 循环引用导致无限递归；`Macro::rewriteContentTypes()` / `rewriteWorkbookRels()` 拒绝 DOCTYPE/ENTITY 并禁用网络访问；`ZipSecurity::readOrNull()` 增加实际解压长度二次校验。
- **公式与时间数据修复**：`Formula` 新增 `serialToDate()` 与 `excelDateFormatToPhp()`，`YEAR`/`TEXT`/`WEEKDAY`/`EDATE`/`EOMONTH` 对极端序列号统一返回 `#NUM!` 并消除 `float→int` 溢出 Warning，按 1900 闰日规则与 `Import` 对齐；`TEXT` 的 `mm` 在 `h` 后正确映射为分钟；`DATE` 支持月份/日期 0 或负数向前回退；`Excel\Import::parseIsoDate()` 剥离 ISO 时区后缀并固定 UTC 解析，避免 `Z`/`±HH:MM` 受默认时区影响跨日偏移。
- **图片与数据格式修复**：`OfficeUtil::imageSize()` 增加各格式最小字节长度校验（截断 PNG/GIF/BMP/WebP/JPEG 不再触发 `unpack()` Warning）、支持 OS/2 DIB12 BMP、拒绝零尺寸；`Excel\Export::detectImageDimensions()` 统一复用 `OfficeUtil::imageSize()` 消除重复实现；`Excel\Import` 与 `Macro::strip()` 落盘改为校验实际写入字节数；`Csv::binary()` 拒绝分隔符与包围符相同的非法配置。
- **Word 与空数据边界**：`Word\Export::wordDateFormat()` 将 PHP 双引号字面量映射为 Word 域内单引号字面量，避免提前闭合 `\@` 开关；`Excel\Export` 空工作表保持显式拒绝契约；`OfficeUploadBaseController::handleUpload()` 对覆写选项键做空值防御；yoc `MacroController::strip()` 补齐五级上传校验链（错误码、20MB 上限、文件名/内容代码预筛、Detector 结构判定）与全异常捕获。
- **验证与扩展**：新增 `tests/Unit/OfficeHardeningTest.php`（11 项回归测试），全量 **329/329 ALL PASSED**、286 文件 LINT PASSED；5000×20 表格导出 0.303s / 导入 0.421s（峰值 39.3MB），2000 段 Word 导出 0.013s / 导入 0.016s（峰值 8MB），200 次复合公式求值 0.073s。

## [未发布] — 结构化二维数组解析、自定义列名、排版样式增强与 VBA 宏静态分析

- 新增 `src/Office/Excel/Structured.php` 与 `Excel::structured()`：直接把上传/导入的 `.xlsx/.xlsm/.csv` 解析为 `sheet_序号 => ['title' => 表名, 'rows' => ['row_序号' => [坐标或自定义列名 => 值]]]` 三级二维数组；支持 `image_path` 单元格图片 0444 落盘并回填路径、`image_url_prefix` 转换对外 URL、`columns` 按工作表顺序配置 1 起始列序号或列字母映射、按标题/`sheet_N` 定位列名、`skip_empty_rows`、`keep_null_cells`、`cell_key_mode`。
- 新增 `src/Office/Excel/Macro.php` 与 `Excel::macroInfo()` / `Excel::stripMacros()` / `Import::macroInfo()`：纯只读解析 `xl/vbaProject.bin` 的 OLE2 CFB 目录与 MS-OVBA 压缩流，解压 VBA 模块源码并按危险关键字进行 `none/low/medium/high` 风险分级；`strip()` 同步清理宏部件与 Content_Types / workbook.xml.rels 中的宏引用，输出 0444 只读无宏 `.xlsx`；绝不执行 VBA、COM 或 shell。
- `Word\Style` / `Word\Export` / `Word\Import` 增强中文排版与文字样式：段落新增 `kinsoku`/`word_wrap`/`overflow_punct`/`top_line_punct`/`auto_space_de`/`auto_space_dn`/`bidi`/`adjust_right_ind`/`snap_to_grid`/`text_direction`/`suppress_line_numbers`，文字新增 `emphasis`/`character_shading`/`character_borders`/`fit_text`/`lang`/`east_asian_layout`/`outline`/`shadow`/`no_proof` 等并修正 CT_RPr 元素顺序；页眉页脚支持 `paragraphs` 多段落、`date` 只读日期域、`file_name` 域与 `SECTIONPAGES` 本节页数域。
- `Excel\Export` / `Excel\Import` 增强单元格、行、列样式：新增 `rowStyles`/`columnStyles` 行级与列级默认样式选项，样式键新增 `vert_align`/`font_outline`/`font_shadow`/`fill_pattern`/`quote_prefix`/`justify_last_line`/`reading_order`/`protection.locked|hidden`；导入侧按单元格 > 行 > 列优先级继承并完整回读。
- yoc Files 模块新增两个专一控制器与 8 条路由：`Excel/StructuredImportController`（`/files/office/excel/structured`，上传后按自定义列名与图片路径打印二维数组）与 `Excel/MacroController`（`/files/office/excel/macro`，宏静态分析、示例 xlsm 下载、一键剥离为无宏 xlsx 下载）；`OfficeUploadBaseController` 增加 `collectOptions()` / `securityOptions()` 钩子，每行中文注释。
- 补充 `tests/Unit/ExcelStructuredAndMacroTest.php`（6 项测试）与中文档例/示例；全量 318/318 ALL PASSED、LINT PASSED，源码与 yoc vendor 字节级一致，新增 HTTP 入口与上传/剥离实测通过。

## [未发布] — Excel 公式求值引擎、缓存值补全与样式往返修复

- 新增 `src/Office/Excel/Formula.php` 与 `FormulaError.php`：纯 PHP 词法分析 + 递归下降安全求值引擎，覆盖 80+ 白名单确定性函数、单元格/区域/跨表引用、比较与连接运算、Excel 标准错误码、IF/IFS/IFERROR/IFNA 惰性短路求值；长度/深度/步数/区域上限与循环引用检测齐备，不调用 `eval`，DDE/WEBSERVICE 等特殊公式不参与求值。
- `Excel\Export` 三条公式入口（`formulas` 映射、`cellTypes => formula`、`formulas => true`）统一由 Formula 计算并写入真实 `<v>` 缓存值，按结果类型自动设置 `t="str"` / `t="b"` / `t="e"`，杜绝空缓存或公式表达式字符串泄漏；新增 `setEvaluateFormulas()` 与 `evaluate_formulas` 选项；修复 `resetStyles()` 默认字体/边框索引键与 `registerStyle()` 签名不一致造成的重复字体条目。
- `Excel\Import` 新增 `evaluate_formulas`（默认 true）与 `evaluate_text_formulas`（默认 false）：优先使用文件已有权威缓存值，缓存缺失、为空或泄漏为 `=SUM(...)` 表达式时按全工作簿求值补全；无条件展开 `t="shared"` 共享公式；流式 `iterate()` 支持显式 `evaluate_formulas` 增量求值。
- `Excel\Csv` 新增 `evaluate_formulas`（写）与 `evaluate_text_formulas`（读），危险公式仍受 `escape_formula` 注入防护；修复非首列带引号 CSV 字段（含逗号/转义双引号）被错误拆列的问题。
- `Excel\Import::readCellStyles()` 补全字体名、字号、删除线、下划线、四边边框样式与颜色、缩进、旋转角度，并正确识别 `<b val="0"/>` 等关闭标记，使导出样式完整回读。
- yoc Files 模块：`WordComplexImportController` 段落正文移除 `P001` 行号与 `[对齐=center]` 等样式前缀，样式信息改为正文之后的独立统计；`ExcelComplexExportController` 新增「多函数公式与缓存值」场景及公式缓存值非空/不泄漏断言；`ExcelComplexImportController` 展示公式与计算值；CSV 导入启用安全文本公式求值。
- 补充 `tests/Unit/ExcelFormulaEngineTest.php`（7 项测试）：函数覆盖、错误与安全边界、导出缓存值、空缓存/泄漏缓存导入补全、CSV 求值与注入防护、样式完整往返与 Word 正文纯净度；全量 312/312 ALL PASSED、LINT PASSED。

## [未发布] — docs 英文文件名与 Office 零临时文件直出下载

- 将 `src/Office/Word/docs` 与 `src/Office/Excel/docs` 下全部 16 篇文档重命名为纯 ASCII 英文文件名（如 `00-quick-navigation.md`、`04-export-options.md`），**文件内容仍全部中文**；同步更新 `README.md`、`Word/README.md`、`Excel/README.md`、`Excel/Excel.php` 注释中的全部路径引用，避免 Composer 下载与读取时文件名乱码。
- 新增共享 `src/Office/ZipWriter.php`：纯 PHP 内存构建 PKZIP/OOXML 包（deflate/store 自适应、CRC32、UTF-8 标志、条目名与 4GB 边界校验），**零服务器临时文件、无需 ext-zip**。
- `Word\Export::binary()`、`Excel\Export::output()/save()/download()` 全链路改用 ZipWriter；图片尺寸探测改为 `OfficeUtil::imageSize()` 纯内存解析 PNG/JPEG/GIF/BMP/WEBP 头，移除全部 `tempnam()` + `ZipArchive` 导出临时文件与残留风险。
- 新增 `Word\Export::downloadAs()` / `responseFromArray()`，与 `Word::download()`、`Excel::download()`、`Export::downloadAs()` 一起提供由数组数据直接经浏览器下载的零临时文件入口；保留 `FileGuard` 0444 只读落盘与 `FileCleaner` 自动清理策略（仅 `save()` / `saveCli()` 真正写盘）。
- 补充 `tests/Unit/OfficeMemoryDownloadTest.php`（8 项测试）：ZipWriter 往返、非法条目拦截、Word/Excel/CSV 复杂生成前后临时文件清单一致、响应安全头、图片尺寸纯内存解析、英文文档名与链接有效性；修复 `Word/docs/00-quick-navigation.md` 封面应为导出选项而非内容块的问题。
- yoc Files 模块新增专一控制器 `MemoryDownloadController` 与 4 条路由（`/files/office/memory` 及 word/excel/csv 直出下载），每行中文注释；更新总览页与分类文档。
- 验证：源码与 vendor 副本均 305/305 ALL PASSED、LINT PASSED；14 个复杂 OOXML 下载包 CRC/XML/OPC 关系 0 错误；yoc 30 个路由入口 HTTP 200，浏览器下载前后系统临时目录新增 0 个文件。

## [未发布] — Office 演示单一职责重构与 OOXML 关系修复

- 修复 `Excel\Export::addAttachment()` 同内容多附件共用哈希序号导致 `sheetN.xml.rels` 出现重复关系 ID `rIdOle1` 的 OPC 合规缺陷：每个附件锚点按序号分配唯一 `rId`，媒体部件仍按 SHA-256 去重；新增 `OfficeOoxmlConformanceTest::testMultipleAttachmentsUseUniqueRelationshipIds()` 回归锁定。
- yoc Files 模块 Office 演示由综合大控制器重构为「一控制器一功能」的 13 个专一控制器：Word/Excel 各自独立的复杂生成导出、复杂导入解析、专属安全，另设 CSV/TSV 导入与 5 个单功能共享安全控制器；新增 `OfficeUploadBaseController` 统一五级上传校验链，消除三个导入控制器重复逻辑；删除原混合大控制器。
- 补充 13 个复杂场景（Word 6 个：复杂商务报告、多格式图文画册、复杂页面布局、复杂数据表格报告、进阶排版、附件与元数据；Excel 7 个：复杂财务工作簿、WPS 单元格内嵌图片、Microsoft 365 内嵌图片、标准 drawing 浮动图片、OLE 附件嵌入、数据透视汇总、CSV 复杂数据导出），每个场景独立方法、独立下载入口，每行代码附中文注释。
- 强化上传纯文本入口：读取前 4KB 预筛 `<?php` / `<?=` / `#!` / `<script` / `<%` 脚本载荷，阻止代码伪装 CSV 进入解析链。
- 验证：源码与 vendor 副本均 297/297 全绿，LINT PASSED，源码与 vendor 字节级一致；12 个 OOXML 场景文件官方 XSD 与 OPC 关系一致性 0 错误；yoc 13 个专一页面、25 条下载路由、3 个上传入口全部 0 异常。

## [未发布] — 清理版本类注释与 yoc Files 模块 Office 演示分类重构

- 删除 `src/Office` 全部源码、示例与文档中的作者、版本号、许可协议、起始版本类注释标记，同步 yoc vendor；保留功能性版本常量与本文档变更记录。
- 修复 5 处方法 docblock 中 `@return` 插入 `@param` 多行说明中间导致的注释断裂，并清理文档标题空括号。
- yoc Home 模块的 Excel / Word / Import 演示路由与控制器整体迁移至 `Modules/Files/Routes/web.php` 的 `office` 路由组与 `Modules/Files/Http/Controllers/Office`：
  - 新增 `OfficeBaseController`（断言/报告页/卡片页/目录守卫与自动清理）消除三个控制器的重复辅助逻辑；
  - 新增 `IndexController` 能力总览与 `Security/OfficeGuardController` 共享安全清理分类演示；
  - 演示控制器共 4195 行，**每一行代码后均附中文注释**说明含义、配置键、类型、默认值与可选值；
  - 新增 `Office/docs/` 6 篇分类文档，覆盖全部能力清单、路由、选项字典与安全策略；
  - Excel / Word 演示目录接入 `FileCleaner` 自动清理（7 天 / 300 个 / 200MB）并补充耗时与内存结论。
- 验证：源码与 vendor 副本均 296/296 全绿，LINT PASSED，32 个合法生成文件官方 XSD 0 错误；yoc 20 条 office 路由全部可用，Word 192/192、导入演示 38/38、安全演示 33/33、12 条下载路由 HTTP 200 + `504b0304`，上传合法/非法文件均按预期处理。

## [未发布] — Word v1.5.1：ISO/IEC 29500 XSD 合规修复（解决「文件已损坏/无法打开」）

### 关键缺陷修复（依据官方 ISO/IEC 29500-4 XSD 逐部件校验定位）
- `word/settings.xml` 非法写入 `<w:docGrid>`（`docGrid` 仅属于 `sectPr`），Word / WPS 严格校验会判损坏；已移除。
- `word/fontTable.xml` 的 `w:charset` 误用 `000000`（3 位）与 `GB2312`（非十六进制），违反 `ST_UcharHexNumber`（1-2 位十六进制）；改为 `00` / `86`。
- `word/numbering.xml` 的 `<w:nsid>` 位于 `<w:multiLevelType>` 之后，违反 `CT_AbstractNum` 序列；已调换顺序。
- `wp:anchor` 缺少必需的 `EG_WrapType` 且 `<wp:docPr>` 位置错误；已补 `<wp:wrapNone/>` 并置于 `docPr` 之前。
- 封面页 5 处手写 `<w:pPr>` 中 `<w:jc>` 排在 `<w:pBdr>` / `<w:spacing>` 之前，违反 `CT_PPrBase` 序列；已按 schema 顺序修正。
- `Excel/examples.php` 手工构造的 WPS DISPIMG 示例 `xl/workbook.xml` 缺少 `xmlns:r`，`[Content_Types].xml` 缺少 `cellimages.xml` 覆盖，`workbook.xml.rels` 缺少 WPS 私有关系；已全部补齐，示例文件现可正常打开。
- 新增 `tests/Unit/OfficeOoxmlConformanceTest.php`（4 项测试），锁定以上结构约束；全部 27 个最新示例文件通过官方 XSD 与 OPC 关系一致性校验（0 错误）。

### yoc `ImportController` 浏览器上传改造
- `GET /import` 提供多文件上传表单（Word / Excel / CSV / TSV）；`POST /import` 接收文件并逐步校验：上传错误码与体积 → 文件名清洗与扩展名白名单 → 代码文件预筛 → `Detector::detect` 结构级判定 → `Word/Excel Security::open` OOXML 完整性校验 → 解析并打印段落/样式/表格/图片/附件/批注/页眉页脚/公式等详细内容。
- 上传原文件不落盘（直接读 PHP 临时文件）；解析落盘图片/附件统一 0444 并注册 `FileCleaner` 自动清理；损坏/伪装/注入/空文件均给出明确失败原因，页面输出全量 HTML 转义。
- 原内置全功能演示迁移至 `GET /import/demo`，示例下载路由保持不变。

## [未发布] — Office v2.4 / Word v1.5：结构去重、0444 只读落盘、自动清理与超级详细文档

### 文件结构与代码去重（Word / Excel 保持完全独立）
- 抽取根层共享基础设施：`OfficeUtil`（XML 转义/文件名清洗/数值格式化）、
  `DownloadResponse`（多框架响应与 CLI 落盘基类）、`ZipSecurity`（ZIP 炸弹/XXE/图片 magic/路径穿越防护基类）；
  `Word\Response` 与 `Excel\Response` 由 ~210 行重复实现收缩为 ~60 行薄子类，
  `Word\Security` 与 `Excel\Security` 仅保留各自专属规则（DDE 域 / 公式风险），`Detector` 条目分类逻辑合并为 `classifyEntryName()`。
- `OfficeCleanerGuardTest::testIndependenceAndSharedInfrastructure` 静态扫描断言两侧零交叉引用。

### 安全加固（防注入 / 防伪装 / 只可读不可执行 / 防内存泄漏 / 防文件打满）
- `FileGuard::hardenFile()` 由 0444 升级为 **0444**（所有角色只读、无任何写位与执行位）；
  新增 `prepareTarget()`（拒绝软链、安全移除旧只读文件以支持重复导出）、
  `makeWritable()`、 `assertDiskBudget()`（默认保留 1MB 磁盘余量）；全部写盘出口统一接入。
- `assertSafeTarget()` 系统目录豁免改为**前缀匹配**，堵住 `/etc/.../var/www/...` 子串绕过；
  `protectUploadDir()` 自身也纳入系统目录写保护，并兼容 Windows 盘符变体。
- 新增 `FileCleaner`：按 TTL / 文件数 / 总字节数自动清理，`register()` 挂接 shutdown 钩子；
  不递归、不删软链、不删 `.htaccess`/`index.html`、不触碰系统目录；两套 `examples.php` 已接入。

### 注释与超级详细文档
- 444 个方法全部补齐中文 `@param` 类型与 `@return` 说明；65 个公开方法下方直接枚举 `$options` 全部可选键、
  类型、默认值与含义，与 `docs/` 共用同一份选项字典，保证代码注释与文档一致。
- 新建 `src/Office/Word/docs/`（8 篇，1147+ 行）与 `src/Office/Excel/docs/`（8 篇，1332+ 行）：
  目录导航、架构与独立性、多框架接入、全部 196 个公开方法签名、导出/导入/CSV 全量选项字典、
  安全与性能、分层完整示例集。
- 修复 `Word\Import::parse()` `stats['size']` 字节数与 `FileCleaner::freeSpace()` 浮点返回类型等边界缺陷。

### 版本与验证
- Word `1.5.0` / Excel `2.4.0` / Detector `1.3.0` / FileGuard `1.2.0`；新增回归测试 7 项，**292/292 ALL PASSED + LINT PASSED**，两套 examples 全绿。

## [未发布] — Office v2.3 / Word v1.4：WPS 图片修复、嵌入附件、细粒度解析与代码文件过滤

### 关键缺陷修复（用户实测反馈）

- **WPS 单元格内嵌图片不生效**：根因是 `xl/_rels/workbook.xml.rels` 缺少 WPS 私有关系 `http://www.wps.cn/officeDocument/2020/cellImage`（Target=`cellimages.xml`），WPS 打开时把 `cellimages.xml` 当作孤立部件丢弃。v2.3 已补齐该关系，并把 `cellimages.xml` 严格对齐真实 WPS 样本（`xdr:cNvPr@descr` 与 `@name` 同为 DISPIMG ID、`a:blip` 仅带 `r:embed`、`a:off` 归零、补充 noFill/line）。
- **Word 压测文档大量重复占位段落**：yoc `TestWordController::testPerformance` 改为 12 组真实业务语料轮换 + 多样式，仍保持 2000 块 / 80 表压测规模。
- **`Word\Import::parse()` 的 `stats['size']`**：原实现误用 `strlen((string) filesize(...))` 返回字节数位数，现改为真实文件字节数。
- **Word 图片落盘命名回调**：`save_image_name` 原用 `array_search($image, $images, true)` 在去重写真样本中可能命中错误序号且 O(n²)，改为显式下标。

### Word v1.4 新增（附件 / 细粒度解析）

- `Export::addAttachment()`：以 OOXML OLE Package（`word/embeddings/oleObjectN.bin` + VML 图标 + `o:OLEObject ProgID="Package"`）嵌入安全附件，白名单扩展名、单文件 ≤ 20MB、SHA-256 去重、纯 PHP 生成图标（无需 GD），多次构建字节级幂等。
- `Import::read(['attachments'=>true, 'attachment_binary'=>true, 'save_attachments'=>…])`：opt-in 只读解析嵌入附件（默认安全策略仍拒绝嵌入对象），返回名称/大小/ProgID/二进制/落盘路径，落盘强制 0444。

### Excel v2.3 新增（附件 / 安全写盘）

- `Export::addAttachment($cell, $path)`：锚定单元格 OLE Package 附件（VML `ObjectType="Ole"` + `xl/embeddings/*` + `oleObject` 关系），与批注 VML 共存。
- `Import::read(['attachments'=>true])` 与 `Import::attachments($path)`：解析工作表级附件清单（含锚点单元格、名称、二进制、落盘 0444）；`Security` 新增 `reject_embedded`（默认 true）opt-in 开关。
- `Csv::write()`：新增文本类扩展名白名单、`FileGuard::assertSafeTarget`（系统目录保护）与 `hardenFile`（0444）。
- `Word/Excel Import` 的图片落盘路径同步接入 `FileGuard`。

### 共享与安全

- `Detector::isCodeFile($path)`：代码/脚本/可执行/配置文件扩展名预筛，避免将代码文件送入 Office 解析链；与 `Detector::detect()` 结构级判定形成双闸门。
- 新增 4 项回归测试（Word/Excel 附件往返与默认拒绝、代码文件过滤、CSV 写盘守卫），全量 **285/285 通过、LINT PASSED**。
- yoc 新增同级 `ImportController`（`/import`）：生成富样式 Word + 多表 Excel + WPS 图片版并完整导入打印，38 项断言全过；文档/示例/README 同步更新。

## [未发布] — Office v2.2 / Word v1.3：高级排版便捷化与落盘文件安全守卫

### 模块独立性

- 实证核查：`src/Office/Word` 与 `src/Office/Excel` **零交叉引用**（互不依赖），两侧仅共同依赖上层共享设施 `zxf\Utils\Office\Detector`（类型判定）与 `zxf\Utils\Office\FileGuard`（落盘守卫）；Detector / FileGuard 均不反向引用任何一侧。Word、Excel 可单独按需使用。

### Word v1.3 新增（页码 / 新页 / 水印 / 封面）

- **页码格式**：`setPageNumberFormat()` 输出 sectPr `w:pgNumType w:fmt`（decimal / upperRoman / lowerRoman / upperLetter / lowerLetter / chineseCounting / chineseCountingThousand / chineseLegal / cardinal / ordinal），`addSectionBreak(['number_format'=>…])` 支持节级覆盖（复用白名单校验），门面 `page.number_format` 贯通；读取侧 `page.number_format` 回读。
- **文字水印**：`setWatermark('机密')` 或数组（text/color/opacity/size/rotation），页眉部件注入 Word 官方 VML `_x0000_t136` textpath 样板（负 z-index 衬底、画布按文字长度自适应、默认 -45° 斜排），注入全部页眉变体保证每页可见；文本 XML/属性双重转义，颜色正则校验；门面 `watermark` 选项。
- **封面页**：`setCover(['title','subtitle','meta','date','color','bottom_lines'])` 构建期在 body 最前插入居中大标题块 + 装饰横线 + 元信息 + 自动分页（不污染 blocks 序列，多次构建字节级幂等）；门面 `cover` 选项。
- 新增测试 6 项（pgNumType 分节双输出、幂等、非法值拒绝、水印 VML/转义/参数、封面顺序与分页、封面必填校验）。

### Excel v2.2 新增（便捷化）

- **`Excel::quick($path, $rows)`**：一行式零配置导出——首行表头样式 + `widths='auto'` + `autofilter=true` + 冻结首行，选项可逐项覆盖。
- **`widths => 'auto'`**：整表或单列按内容自适应列宽，CJK 全角按 2 字符计、取样前 200 行、钳制 8~60。
- **`autofilter => true`**：自动取全数据区为筛选范围（字符串显式区域行为不变）。
- **`Excel::pivot($rows, $groupBy, $metrics)`**：明细行内存分组聚合透视（sum / count / avg / max / min，多度量、多分组列、字符串数值参与、浮点整值归一 int），返回可直接喂 `write()` 的工作表定义；未知列/未知函数/空数据拒绝。

### 安全加强（落盘文件"可访问、不可执行"）

- **`zxf\Utils\Office\FileGuard`（新建）**：
  1. `assertSafeTarget()`：写入目标 realpath 归一后命中 `/etc /usr /bin /boot /System C:\Windows` 等系统关键目录一律拒绝（`/var/www` 等网站数据目录豁免；`..` 逃逸与 NUL 归一后仍拦截；macOS `/private/etc` 变体覆盖）；
  2. `hardenFile()`：落盘即 `chmod 0444` 并核验（剥除全部执行位与组/其他写位），覆盖写旧文件同样收紧（预置 0777 → 0444 实证）；
  3. `protectUploadDir()`：上传/导出目录生成幂等标记块 `.htaccess`（`php_flag engine off` + 脚本后缀 `Require all denied` + `SetHandler none` + Office 后缀强制 `attachment`/`nosniff`）+ `index.html` 占位，返回等效 nginx `location` 禁执行片段；二次调用只替换标记块、保留用户自定义规则；`isProtected()` 健康检查。
- **全落盘口接入**：`Word\Export::save` / `Excel\Export::save` / 两侧 `Response::saveCli` 统一「先 assertSafeTarget（mkdir 前拦截）→ 写盘 → hardenFile」；两侧 `saveCli` 补扩展名白名单（`.php` 文件名 → 原名+`.docx`/`.xlsx`）。
- 新增测试 5 项（系统路径四写口拦截+穿越归一、0444 收紧、执行位剥除、.htaccess 幂等与自定义规则保留、saveCli 白名单）。

### 验证

- 全量 **281/281 测试通过**（新增 `tests/Unit/OfficeAdvancedTest.php` 14 项）；`tests/lint.php` 修复头部采样窗口误报后 **LINT PASSED**（277 文件语法全过）。
- 两套 examples 全绿：Word 新增第十三节（封面+水印+罗马页码回读）、Excel 新增示例 18（quick 权限 0444 / pivot 汇总 / /etc 拒绝 / protectUploadDir）。
- 版本号：Excel 门面 **2.1.0 → 2.2.0**、Word 门面 **1.2.0 → 1.3.0**（相关类 docblock `@version` 同步）。

## [未发布] — Office 安全加固：结构级文件类型判定、DDE/危险公式闸与写侧白名单

### 新增能力

- **`zxf\Utils\Office\Detector`（新建）**：零解压结构级文件类型判定引擎。三层判定链——①magic bytes（`PK\x03\x04` / OLE `D0CF11E0` / `{\rtf` / PE / ELF / Mach-O polyglot 识别）→ ②ZIP 中央目录条目名特征（`word/document.xml`、`xl/workbook.xml`、`ppt/`、vbaProject.bin 宏区分、EncryptionInfo 加密区分），免解压即可精确分类 docx/docm/xlsx/xlsm/pptx/encrypted/zip/ole/rtf/text/binary 等 kind → ③CD 偏移被篡改时 ZipArchive 回退。`detect()` 返回 `['kind','components','size','extension','obfuscated','encrypted','dangerous']`；`isSpreadsheet()` / `isDocument()` 快捷判定（可选 `allow_csv`）。
- **门面判定 API**：`Word::isWord()` / `Word::inspect()` / `Excel::isExcel()` / `Excel::inspect()`；`Word::canRead()` 从 magic-only 升级为委托 Detector 的结构级判定（不信任扩展名）；`Excel::detectFormat()` 对未知扩展名走 Detector 兜底。
- **Word DDE 危险域拦截**（读侧 `Security::scanFieldDirectives`，参照 SensePost/NVISO YARA 规则）：`w:instrText` 全部拼接后按单词边界判词（防 rsid 拆段绕过）+ `w:fldSimple` 属性同检 + 全去空白压缩串二次匹配（防制表符拆词）；命中 `DDE/DDEAUTO/INCLUDETEXT/IMPORT/FILTERXML` 默认抛 `SecurityViolationException`，`reject_dde_fields=false` 可放行并计入 `dangerous_fields` 报告。写侧 `Export::renderField()` 纵深防御同词表拒绝。
- **Excel 危险公式闸**（`Security::formulaRisk/checkFormula`，对照 OWASP Formula Injection / 微软 ADV170021 / MITRE T1559.002）：high 级（DDE、XLM 宏函数 EXEC/CALL/REGISTER/RUN/HALT/FOPEN/FWRITE/FCLOSE/SHELL、命令管道、组合外带）默认拒绝；medium 级（单用 WEBSERVICE/FILTERXML/RTD/MSXML）默认记录不拒绝，`reject_external_formulas=true` 可升级为拒绝。读侧 `Import::readSheet/iterate` 过闸并输出 `dangerous_formulas` 报告；写侧 `Export::guardFormulaSafety` 挂入全部 4 处公式写点（high 抛 WriteException、medium 计入 `flaggedFormulas()`）。
- **写侧扩展名安全白名单**：`Word\Export::save()` 与 `Excel\Export::save()` 对非白名单扩展名（docx/docm、xlsx/xlsm）一律安全改写追加 `.docx`/`.xlsx`，防止把"导出"当任意文件写入原语（如 `evil.php`、`.html`）；门面返回实际落盘路径（`savedPath()`）。

### 性能优化

- **Word Import 媒体字节缓存**：`readMediaSafe()` 新增 `mediaCache`，同一图片被正文与页眉/页脚多处引用时仅解压一次；`close()` 清缓存。
- 两侧 `Security::open()` 放行无扩展名文件（交由 ZIP 结构校验兜底），配合 Detector 实现"先判定后分发"的上传流水线。

### 版本与验证

- Excel 门面 `VERSION` 2.0.0 → **2.1.0**；Word 门面 `VERSION` 1.1.0 → **1.2.0**（docblock `@version` 同步）。
- 新增 `tests/Unit/OfficeDetectorTest.php` **19 个测试**：Detector 判定矩阵（docx/xlsx/xlsm/encrypted/ole/rtf/zip/text/PE 伪装/扩展名伪造/伪造 PK 头/无扩展名/NUL/目录/空文件）、Word DDE 拦截（拆段/fldSimple/合法 PAGE 放行/写侧）、Excel 危险公式（分类/绕过变体/读侧分级/iterate 过闸/写侧三路径）、写侧扩展名白名单。
- 全量 **267/267 测试通过**；冒烟脚本 49/49 全绿；既有验证链无回归（word_smoke 20/20、word_edge 16/16、word_evil 4/4、word_new 34/34、真实样本 REAL_OK）；`php -l` 全部通过。
- 文档：根 README Office 小节与模块表补 Detector；`src/Office/Word/README.md` 升 v1.2（新增「文件类型判定」整节、`reject_dde_fields`/`dangerous_fields`/媒体缓存说明）；`src/Office/Excel/README.md` 升 v2.1（新增「文件类型判定」整节、危险公式闸与扩展名白名单说明）。

## [未发布] — 结构重组：Excel / Word 迁入 src/Office 命名空间

- **目录移动**：`src/Files/Excel` → `src/Office/Excel`、`src/Files/Word` → `src/Office/Word`；`src/Files` 保留通用文件工具（`File` / `Path` / `CSV` / `Archive`）。Office 文档读写自成一域，与通用文件操作解耦。
- **命名空间迁移**：`zxf\Utils\Files\Excel*` → `zxf\Utils\Office\Excel*`、`zxf\Utils\Files\Word*` → `zxf\Utils\Office\Word*`（含 `Exception` 子命名空间）。**PSR-4 根映射 `zxf\Utils\ → src/` 不变**，composer 无需重新 dump-autoload；yoc vendor 非权威 classmap 亦自动命中新路径。
- **同步范围**：类库源码全部 docblock/`use`/示例输出路径、`tests/Unit/{ExcelAdvancedTest,ExcelRoundTripTest,ExcelSecurityTest,WordTest}.php`、两套 README 与 examples.php、根 README 新增 `Office` 模块小节、yoc `TestController` / `TestWordController` 引用与 `/test-word` 全套路由。
- **历史条目保留原命名空间表述**（记录当时事实，不做追溯改写）。
- **验证**：全量 **248/248 测试通过**；smoke 20/20、edge 16/16、evil 4/4、new 34/34、真实样本无回归；两套 examples 新路径实跑全过（Excel 7 组 / Word 11 组）；yoc 起服 `/test-word` **155 项断言 0 失败**、4 条下载路由 200 + PK magic；vendor `src/Office`、`src/Files`、`tests` 与源码 diff 字节级一致（.DS_Store 除外）。

## [1.1.0] — Word 类库：进阶排版、深度审计修复与文档补全

### 新增功能

- **多分节**：`Export::addSectionBreak([...])` 生成段落级 sectPr（横竖混排、局部双栏、每节独立页码），页设置快照冻结于块内、数据驱动，同实例多次 `binary()` 字节级幂等；读取侧 `page_sections` 按文档顺序返回全部节（含 `header_refs`/`footer_refs` rId→部件映射、`start_page`、`section_type`、`title_page`、`number_format`、`column_space`）。真实样本实证：Office/WPS 综合报告均为 3 节，此前仅解析首节。
- **首页/奇偶页眉页脚**：`setHeader/setFooter` 增加 `type` 参数（default/first/even）；first 自动写 `w:titlePg`，even 自动写 settings `evenAndOddHeaders`（严格按 CT_Settings schema 位置）；门面选项新增 `header_first/header_even/footer_first/footer_even`；读取侧 `headers[].type` 标注。
- **批注双向**：导出 `addComment()` 独立锚点 + 段落/标题 `comment` 内联（comments.xml 部件 + Content_Types Override + document.xml.rels 关系 + `commentRangeStart/End`、`commentReference` 锚点）；读取侧 `comments=true` 选项输出顶层 `comments`（id→author/initials/date/text）与 `paragraphs[].comments` 挂接。
- **分栏符**：run `type=column_break`（`w:br type="column"`）；回读以 `\v` 与分页符 `\f`、软回车 `\n` 三者区分。
- **页码起始**：`setPageStart()` / `page.start_page` 选项 / 分节覆盖（sectPr `w:pgNumType w:start`）。
- **文本框与内容控件**：读取侧 `wps:txbx → w:txbxContent` 文字并入段落；顶层 `w:sdt`（sdtContent）展开为内部实际元素（Office 自动 TOC 容器不再整块丢失）。
- **Import 返回新增键**：`page_sections`、`comments`（选项开启时）；`headers/footers[].type`。

### 缺陷修复（深度审计）

- `Import::readMediaSafe` 误用类常量 `Security::DEFAULT_MAX_IMAGE_SIZE`，自定义 `max_image_size` 配置失效 → 新增 `Security::imageSizeLimit()`，改用实例配置。
- 同实例二次 `parse()` 媒体计数跨次累计，可能误触发 `max_images` → parse 开头 `security->reset()`。
- `Word::download()` 先 `send()` 又返回响应对象，Laravel 下框架二次发送导致内容重复 → 对齐 `Excel::download` 语义：仅返回响应对象、不主动发送。
- `setBaseStyle` 键名（font/size）与 `Style::defaultStylesXml` 读取键（base_font/base_size）不匹配，自定义基础字体字号对 styles.xml 完全不生效 → 显式映射修复（回归用例 `testBaseStyleAppliedToStylesXml`）。
- Export 同实例多次 `binary()` 含 path 型图片：实测幂等无缺陷（构建期状态全部复位），补充回归用例固化。
- 死代码 `unset($pendingHyperlink)` 删除；`@since 1.0.0` 保留、`@version` 统一升 1.1.0。

### 验证

- 全量 **248/248 测试通过**（Word 用例 27→33，新增多分节/页眉变体/批注往返/分栏符/文本框+sdt/base_style 贯通 6 项）；功能冒烟 34/34、边界 16/16、恶意 4/4、真实样本无回归。
- 自研严格校验器对新增分节/批注/奇偶页眉样本包 0 问题（含 settings 顺序、rels 闭合、Content_Types 覆盖）。
- README 新增「进阶排版」章节与 Import 契约扩展说明；examples.php 新增第十一节实跑通过（`11_进阶排版.docx`）。
- yoc 集成：`TestWordController` 新增第十六节进阶验证（**155 项断言 0 失败**），修复 `Word::images` 门面传参顺序错误（第二参为落盘目录非布尔）；新增 `/test-word/download/advanced` 路由，5 条下载路由均 HTTP 200 + PK magic + 严格校验 0 问题；vendor 与源码字节级 diff 一致。

## [1.0.0] — Word/WPS/Office 文档读写类库（zxf\Utils\Files\Word）

新增 `zxf\Utils\Files\Word` 命名空间，与 Excel 平级、同风格的纯 PHP `.docx`（OOXML / WordprocessingML）读写库，零第三方依赖，兼容 PHP 8.2–8.6。所有结构差异均以真实 Microsoft Office 与 WPS 文字样本逐字节对照实证。

### 类库能力

- **统一门面 `Word`**：`read()` / `text()` / `tables()` / `meta()` / `images()` / `write()` / `binary()` / `download()` / `response()` / `builder()` / `reader()` / `canRead()` / `vendor()`。
- **`Import` 结构化读取**：段落（含 runs 样式）、表格（gridSpan/vMerge 合并还原）、图片（Drawing inline/anchor + VML 双通道，部件级关系解析、`format` magic 探测）、超链接、书签、标题层级、页眉页脚（含其内部图片/链接）、页面设置（纸型全表反查、docGrid、分栏）、核心属性、`include_hidden` 隐藏文字、`max_chars` 护栏、`meta()` 低内存通道。
- **`Export` 块驱动导出**：heading/paragraph(runs 富文本：字号/颜色/粗斜/高亮/上下标/删除线/underline/字距/缩放)/image(inline/anchor/behind/单位串)/table(colspan/rowspan/底色/斑马纹/边框/列宽)/list(有序无序 9 级)/page_break/rule/toc(updateFields)/bookmark(文档内跳转)、页眉页脚（text/runs/page_number 域/三态边框，图片与链接关系按部件 scope 独立编号）、页面设置（A3–Letter 纸型表/横版/边距/分栏）、文档属性、`setLimits` 上限、rPr/pPr/tcPr/CT_Inline/settings 全量 OOXML 顺序合规。
- **`Security`**：XXE（正则 + LIBXML_NONET）、ZIP 炸弹（总量/压缩比双防线）、宏 vbaProject.bin（默认拒，`reject_macros=false` 显式贯通放行）、ActiveX/嵌入对象、路径穿越、重复条目、NUL、危险扩展名、图片 magic 白名单、文件名清洗；文件不存在与超大小语义分离。
- **`Response`**：Laravel / ThinkPHP 探测降级、双 filename 防头注入、CLI 自动落盘。

### 双厂商实证要点

- rels 属性必须大写 `Id/Type/Target`（两厂真实样本一致）；DOMXPath 查 rels 必须注册包默认命名空间前缀。
- `wp:extent` 的 `cx/cy` 为无命名空间属性；页眉/页脚图片链接关系挂 `word/_rels/headerN.xml.rels` 且各部件 rId 独立编号（撞号会错读 styles.xml）。
- docGrid：Office `linePitch=360` vs WPS `type="lines" linePitch=312`，读取原样保留、导出统一 360。
- TOC 域必须包在 `<w:p>` 内（裸 run 直挂 body 被 Word 判损坏）；分页符 `w:br type=page` 回读 `\f` 与软回车 `\n` 区分。
- 厂商识别走 `docProps/app.xml <Application>`（低内存 meta 通道）。

### 验证

- 全量 **242/242 测试通过**（Excel 215 + Word 27）；导出→导入闭环冒烟 20/20、边界 16/16、恶意样本 4/4。
- 自研严格校验器（zip/XML 良构/Type 大写/关系闭合/Content_Types/元素顺序）对全部生成文件 0 问题；python-docx 全部接受。
- 真实样本：Office 版（84 段/8 表/13 图 13 带尺寸/1 链接）与 WPS 版（doc_grid lines/312）解析正确；WPS 原生与 Mac Word（Letter）样本厂商与纸型识别无误。
- 性能：真实样本全读 13–18ms；2000 块 + 80 表构建约 200ms、峰值内存 <12MB。
- 文档：`src/Files/Word/README.md`（类库结构/门面/Import 返回契约/Export 全选项表/双厂商差异对照表/Security/性能/异常体系）+ `examples.php`（10 组可运行实跑全过）。
- yoc 集成：`Modules/Home/Http/Controllers/Web/TestWordController.php`（GET `/test-word` **132 项断言 0 失败**，覆盖双厂商真实样本导入、全排版导出回读、5 种图片格式读写落盘去重、页眉部件图片链接、安全拦截 11 项、上限契约、单位工具、性能计时、Response 适配；`/test-word/download/{full,images,layout}` 均 HTTP 200 + PK magic + 严格校验 0 问题）；vendor 与源码字节级 diff 一致。

## [未发布] — Excel/WPS 读写工具类：按真实规范校正与全面加固

新增 `zxf\Utils\Files\Excel` 命名空间，纯 PHP（内置 zip/dom）实现，零第三方依赖。基于 ECMA-376 / MS-XLSX 规范与 docling 等权威开源实现核实，**纠正了此前对微软 Excel 内嵌图片的臆测实现**，并全面加固安全与兼容性。

### 第十四轮（v2.0）：通用类库架构、流式读写、CSV 与全面安全/性能加固

按用户要求把所有功能封装成通用、易用、灵活、功能强大且完整的类库，框架无关（Laravel / ThinkPHP / 原生 PHP），兼容 PHP 8.6，并全面排查风险、缺陷、异常、性能与内存问题：

- **统一门面 `Excel`**（v2.0 推荐入口）：`read()` / `rows()` / `sheetNames()` / `iterate()` / `meta()` / `write()` / `download()` / `binary()` / `convert()` / `toCsv()` / `fromCsv()` / `response()`，自动识别 `.xlsx` / `.xlsm` / `.csv`。
- **基础设施**：新增 `Cell`（坐标/区域/XML 转义/文件名清洗/浮点精度格式化）、`Style`（数字格式常量与 11 种样式预设）、`Csv`（纯 PHP RFC 4180 状态机，自动 BOM/编码/分隔符探测，规避 PHP 8.4+ `fgetcsv/fputcsv` 的 `escape` 弃用）、`Response`（运行时探测 Laravel / ThinkPHP 返回原生响应，CLI 自动落盘）、`Exception/*`（`ExcelException`、`InvalidFormatException`、`SecurityViolationException`、`LimitExceededException`、`WriteException`）。
- **`Import` 流式与低内存**：`iterate()` 基于 `zip://` + `XMLReader` 逐行生成，5 万行峰值内存从全量读取 67.27 MB 降至 14.28 MB（约降 79%）；`meta()` 用 `XMLReader::next()` 跳过 `sheetData`，O(1) 内存只读 dimension/合并/筛选/冻结/页眉页脚/表格对象/定义名称/文档属性；新增行列范围、最大行数、共享公式展开、公式单元格回读；修复 `rows($path)` 数字序号返回空数组、加载失败 FD 残留。
- **`Export` 高级特性与低内存打包**：逐表构建后立即写入 ZIP，避免所有工作表 XML 常驻内存；新增 Excel 表格对象 `xl/tables/tableN.xml`、条件格式扩展（top10/colorScale/dataBar/iconSet）、显式公式映射与单元格类型控制、打印选项/页边距/页眉页脚/手动分页符/大纲分组/视图选项/全局文档属性/定义名称/计算模式、输出单元格与字节上限；日期值叠加样式时保留 `numFmt`。
- **安全与兼容性加固**：重复 ZIP 条目（大小写不敏感）检测、BMP DIB 头长度校验、NUL 路径前置校验（PHP 8.6 `ValueError`）、XMLReader DTD/ENTITY_REF 拒绝、危险扩展名/宏/嵌入对象/ActiveX/XXE/ZIP 炸弹/图片 magic 白名单/下载头注入/公式与 CSV 注入防护；全量 `RuntimeException` 迁移为语义异常。
- **文档、示例与回归**：`README.md` 全文重写为 v2.0 中文文档；`examples.php` 扩展至 16 个可运行示例；新增 `tests/Unit/ExcelAdvancedTest.php`（9 项）。
- **验证**：全量 **215/215 测试通过**；16 个示例实跑通过并保留产出；yoc vendor 逐字节同步一致；yoc `TestController` 新增「八、v2 通用类库高级能力」章节，HTTP `/test` 200 全部通过、`/test/download/{wps,office,drawing}` 均 HTTP 200 且 ZIP/媒体完整（各 3 表 13 行 5 图）。

### 第十三轮：单元格内嵌图片、表格高级用法与简洁接口

按用户要求，把导出图片真正嵌入单元格内，扩展表格高级功能，并简化对外接口：

- 核实 Microsoft Excel 365「置入单元格」真实 OOXML 结构（下载 docling 仓库经 Excel for Mac 实存验证的 fixture，逐节点分析 `xl/metadata.xml` → `xl/richData/rdrichvalue.xml`、`rdrichvaluestructure.xml`、`richValueRel.xml` → `xl/media`），`Export` 新增默认模式 `IMAGE_MODE_EXCEL`：单元格写 `t="e" vm="N"` + `#VALUE!` 兜底值，配套生成全套 richData 部件；`Import` 对该真实样本读取 3 张图（B2/B3/A1）md5 与源文件一致。
- 三种图片模式：`excel`（默认，Microsoft 365/2024 单元格内嵌）、`wps`（WPS DISPIMG 单元格内嵌）、`drawing`（标准 oneCellAnchor 浮动，跨软件兼容）。极简图片写法 `['C2' => '/path/a.png']`。
- 新增高级特性：区域样式（字体/颜色/填充/对齐/换行/边框）、数字格式、条件格式 dxf、数据验证、超链接（外部 + 内部）、批注（含 VML）、行高、列宽范围、隐藏行列、隐藏工作表、标签颜色、工作表保护（Excel 传统 16 位哈希，与 openpyxl 一致）、打印标题/区域/方向/适应页宽；CT_Worksheet 元素顺序严格按 schema 排列。
- `Import` 同步回读上述元信息，新增 `include_styles` 选项与 `cell_styles` 字段；新增简洁接口 `Import::rows()` / `Import::sheetNames()`，`Export::saveAs()` / `downloadAs()` / `binary()`。
- 实测发现并修复：自定义区域样式覆盖日期数字格式导致读回变序列号；批注富文本 `<rPr>` 用了 `<name>`（openpyxl 严格解析失败，应为 `<rFont>` 或省略）；外部超链接关系被 `parseRels()` 安全过滤导致读不到 URL；`rowHeights` 数字键按 0 起始解释导致行高错位；WPS 模式跨表 `rId` 冲突（上一轮已修）。
- yoc `TestController` 增加 Microsoft 365 真实样本导入、Excel 模式导出闭环、drawing 兼容模式回归、13 项高级特性逐项校验；新增 `/test/download/drawing`。
- 验证：HTTP `/test` 200 无异常、26 个文件保留；三下载路由均 HTTP 200、XML/VML 全部合法、5 个媒体 md5 与源图一致；openpyxl 严格解析全部高级特性正确；206/206 测试通过、LINT 通过、examples.php 示例 10 实跑通过。

### 第十二轮：WPS / Microsoft Excel 双模式图片导出、分组测试与日期时区修复

按用户要求，改用 `/Users/aha/图片` 下 5 张真实图片（8.png、11.jpg、logo.jpg、logo.png、blog-3.jpg）分别针对 WPS 与 Microsoft Excel 做独立导入/导出测试：

- `Export` 新增 `setImageMode()`：`IMAGE_MODE_DRAWING`（默认，标准 OOXML oneCellAnchor）与 `IMAGE_MODE_WPS`（WPS 原生 `=_xlfn.DISPIMG("ID_xxx",1)` + `xl/cellimages.xml` + `cellimages.xml.rels` + Content_Types override），结构对照真实 WPS 文件实现；WPS 模式跨工作表关系 ID 全局唯一，修复了多表 `rId` 冲突导致图片错位的真实缺陷。
- `Import::serialToDateTime()` 固定用 UTC 还原 Excel 无时区墙上时钟，修复东八区环境下 `2026-01-02 10:30:00` 读回 `18:30:00` 的 8 小时偏移（与 README「不受时区偏移影响」一致）；新增回归测试。
- yoc `TestController` 重构为 WPS / Office 两组独立测试：各自导入真实样本（WPS cellimages 6 表/30 合并/7 图；Office drawing 5 表/38 合并/6 图）、导出 3 表 5 图含合并单元格/列宽/冻结/筛选/日期/公式/大整数 → `save()` 本地保存 → `Import` 逐张校验锚点、扩展名与 md5 → 独立浏览器下载路由 `/test/download/wps`、`/test/download/office`（保留旧 `/test/download`）。
- 新增 2 项单元测试（203 项全过），同步 5 个 Excel 文件到 yoc vendor 逐字节一致；README 补充两种图片模式对照表与日期墙钟说明，examples.php 新增示例 9。

### 第十一轮：Export 新增多表单元格图片导出 + 本地保存与浏览器下载实测

用户要求在 yoc 的 `TestController` 中测试「导出带图片、多表数据」「保存到本地文件夹」「直接通过浏览器下载」。核实发现 `Export` 此前不具备图片写入能力，按 ECMA-376 补齐：

- `Export` 新增 `addSheet` 的 `images` 选项、`addImage()`（文件路径）与 `addImageData()`（二进制），生成标准 `oneCellAnchor` drawing + `xl/media` + `drawing/worksheet rels` + Content_Types 声明
- magic bytes 白名单校验（PNG/JPEG/GIF/BMP/WebP），从文件头解析原始像素尺寸并支持 width/height 覆盖，10MB/100 张上限，相同字节按 SHA-256 去重
- 交叉验证：openpyxl 识别锚点 C2/C3/B4 与 EMU 尺寸、媒体 md5 与原图完全一致；`Import` 读回坐标/扩展名/字节一致；新增 3 项单元测试
- `TestController` 重构为综合测试页：`GET /test` 导出 3 表 3 图 → `save()` 落盘 → `Import` 逐张校验字节 md5 与锚点 → 网页 `<pre>` 报告 + 下载入口；`GET /test/download` 直接浏览器下载同一份工作簿
- 文档与示例：README 新增「导出单元格图片」，`examples.php` 新增示例 8，5 个 Excel 文件已同步 yoc vendor 逐字节一致

经验：新增 OOXML 能力必须用权威第三方（openpyxl）+ 自家 Import 双向交叉验证；`ZipArchive` 没有 Python 的 `testzip()`，校验 CRC 须逐条目 `getFromIndex()`；Laravel 控制器直接 `echo` 纯文本要包在 `<pre>` 里返回 HTML，否则 `\n` 被折叠。

### 第十轮：TestController 测试页"功能不生效"根因（Content-Type 呈现层）

用户在 yoc 的 `TestController::test()` 测试全部 Excel 功能时反馈"功能不生效"。HTTP 实测 200、7 个示例全部执行、5 个文件真实落盘、openpyxl 验证 3 个标准 xlsx 均可打开——功能本身正常。真因是 Laravel 默认以 `text/html` 返回，而示例用 `\n` 换行，浏览器按 HTML 渲染会把 `\n` 折叠成空格，整段输出挤成一行，视觉上像"乱码/没生效"（curl 不受影响）。

- `TestController::test()`：用 `ob_start()` 收集全部 `echo`，以 `text/plain; charset=utf-8` 返回，浏览器按行正确显示
- 增加 `try/catch`：异常时回显已收集输出 + 异常类/消息/位置/堆栈，杜绝"无报错空白页"
- 验证：`Content-Type` 已变 `text/plain`、响应分行正常、5 文件真实生成、`php -l` 通过

经验：用户报"功能不生效"但后端实测全正常时，要检查**呈现层**（Content-Type / 换行折叠 / 前端渲染），`text/html` 下 `\n` 被折叠是纯文本测试页最常见的"假故障"。

### 第九轮：全量真实文件验证与导入性能优化

在第八轮修复真实调用链路后，继续用机器上全部真实 xlsx 文件做端到端验证，并针对发现的性能瓶颈优化：

- **全量真实文件导入**：32 个真实 xlsx 批量读取，31 个成功；唯一失败的 `云聚物流合运单.xlsx` 经 openpyxl 验证本身不是合法 zip（BadZipFile），属文件损坏。用 openpyxl 对 6 个代表性文件逐单元格比对 **20728 个单元格零差异**（员工列表 2345 行、国考职位表 2.2 万行、销售数据 Office/WPS 版、demo.xlsx 等）。
- **真实 WPS 图片样本验证**：`销售数据分析工作簿_Office版 (2).xlsx` 含真实 `xl/cellimages.xml` + 3 个 DISPIMG ID + 6 处单元格引用，PHP 正确识别 B4~B9 六张图片（wps/office 混合来源，jpg/png 扩展名正确落盘），此前仅用自造样本验证过的关键能力得到真实文件确认。另确认国考表的 `<picture r:id>` 是工作表背景图（无单元格坐标），不识别为单元格图片符合需求边界。
- **导入性能优化（约 30%）**：`readSheet()` 原对每个 row 执行一次 XPath `./m:c`，`parseCell()` 每单元格执行 2 次 XPath，2.2 万行文件约 10 万+ 次 XPath 查询，耗时 2.6~2.8s。改为：一次性 XPath `//m:sheetData/m:row/m:c` 取回全部单元格；新增 `firstChildElement()` 按 localName 直接遍历 DOM 子节点取 `<v>/<f>/<is>`，语义与 XPath 等价但零 XPath 开销。优化后耗时 1.85~2.12s，20728 单元格与 openpyxl 比对仍零差异，全量 197 项测试通过。
- **导出性能与内存**：5 万行导出 0.46s / 1.28MB / 峰值内存 55.66MB，读回 0.67s，`unzip -t` 完整。
- 优化后的 `Import.php` 已同步到 `yoc/vendor/zxf/utils` 并逐字节比对一致。

### 第八轮：真实调用链路复现与合法外部链接误拒修复

用户反馈"导出导入都还是没有正常工作"。不再用自造样本闭环验证，改为直接复现真实调用链路，定位并修复两个确凿问题：

- **真实控制器用旧版拷贝**：用户实际访问 `http://yoc.test/test`，对应 `yoc/Modules/Home/Http/Controllers/Web/HomeController::test()`，里面是**旧版示例拷贝**（随机目录 + `finally` 删除），上一轮只改了源码包 `examples.php`，没同步到该控制器。HTTP 实测响应正确但请求结束后 `find /Users/aha/www/temp/excel -type f` 为空。修复：固定输出目录 `temp/excel/excel_demo/`、去掉 `finally` 清理、每个文件 `realpath()+filesize()` 复核并登记、结尾统一列出；控制器内全局函数 `section()` 改为闭包（避免同进程多次调用 `Cannot redeclare`）；`try` 改普通块。修复后 HTTP 复测 5 个文件真实保留，openpyxl 独立验证导出文件可正常打开。
- **合法文件被外部链接策略误拒**：`Security::$rejectExternalLinks` 默认 true，导致含普通跨表引用的合法文件（实测 `/Users/aha/Downloads/demo.xlsx` 含 3 个 externalLink，openpyxl 正常打开）被整体拒绝。实事求是核实：Import 从不读取 `xl/externalLinks/*`（仅读 workbook/sheet/sharedStrings/media 等），既不访问目标 URL 也不落盘，对纯数据解析零威胁；默认拒绝属过度防护。改为默认 `false`（放行但不解析、不访问、不落盘），需要严格拒绝时显式传 `reject_external_links => true`。修复后 demo.xlsx 正常读取（座位表/说明页 2 个 sheet）。
- 同步源码 5 个 Excel 文件到 `yoc/vendor/zxf/utils` 并逐字节比对一致；新增 2 个回归用例（默认放行 / 严格拒绝）；全量 **197 项通过**，`composer lint` 通过。
- 说明：`云聚物流合运单.xlsx` 经 openpyxl 验证本身不是合法 zip（BadZipFile），属文件损坏，拒绝正确，与工具无关。

### 第七轮：修复"导出无文件、无报错"的可验证性缺陷

用户实测反馈"没有生成文件、没有导出文件、也没有报错"。导出核心写入逻辑本身正常（`save()` 独立验证真实落盘 3494 字节），问题出在三个"看似成功、实则无可见文件"的链路，逐一实证后修复：

- **示例脚本自动清理文件**：`examples.php` 的 `finally` 无条件删除整个系统临时目录，控制台报告"已生成：/var/folders/...（4537 字节）"后文件即被删除，用户按路径查看时已不存在。改为输出到项目内固定目录 `src/Files/Excel/test_output/`，**不再自动清理**；每个文件生成后用 `realpath()` + `filesize()` 复核并打印绝对路径，结尾统一列出全部文件与字节数；该目录加入 `.gitignore`。
- **`download()` 在 CLI 下静默无文件**：`download()` 用 `readfile()` 输出到 stdout，CLI 下把 zip 二进制打到终端（乱码），既不落盘也不报错（CLI 下 `headers_sent()` 恒为 true，连头都不发）。CLI 场景改为落盘到当前工作目录并写 `STDERR` 明确提示绝对路径与字节数；Web 行为不变。同时修正文件名清洗为空时会生成 `.xlsx` 隐藏文件的问题，兜底为 `export.xlsx`。
- **`save()` 复制后未复核**：`copy()` 返回 true 不代表目标可读（磁盘写缓存、权限、外部清理均可能导致"假成功"）。保存后 `clearstatcache` + 复核 `is_file()` 与 `filesize() > 0`，为空或不存在抛明确异常。
- **文档与测试**：README 新增"三种导出方式怎么选"对照表（`save`/`output`/`download` 的返回值、是否落盘、适用场景）与"跑示例验证"章节，明确 CLI 验证必须用 `save()`；新增 3 个回归用例（save 真实落盘、output 仅返回字符串、CLI download 落盘）。全量 **195 项通过**，`composer lint` 通过，`unzip -t` 校验落盘文件完整。

### 第六轮：全量复核、导入大整数精度与文档示例

继续全面审查并补充文档与示例，修复三个确凿缺陷：

- **导入大整数精度丢失**：`Import::parseNumericValue()` 先把数字字符串转 `(float)` 再转 `(int)`，丢失 2^53 以上整数精度（实测 `9007199254740993` → `9007199254740992`）。改为整数字符串优先用 `filter_var(FILTER_VALIDATE_INT)` 原生转换，超 int 范围才降级 float；正/负大整数精度均无损。
- **导出保存路径 NUL 字节**：`Export::save()` 未做 NUL 检查，PHP 8.6 起 `dirname/copy` 遇 NUL 抛 `ValueError`（实测抛原生 ValueError）。前置 `str_contains($path, "\0")` 检查抛明确 `InvalidArgumentException`，与 Import/Security 保持一致。
- **图片落盘危险扩展名**：`setImageNamer()` 回调若返回 `.php` 等脚本扩展名，图片字节虽合法但落盘为脚本名，在 Web 目录可能被当脚本执行。新增 `Security::DANGEROUS_EXTENSIONS` 常量（php/phtml/js/exe/svg/html 等），`safeFileName()` 将危险后缀改为 `.bin`；`validateEntryName()` 复用该常量，消除两处规则重复。
- **文档与示例**：新增 `src/Files/Excel/README.md`（三通道图片机制、全部 API/选项/返回结构、安全策略、WPS 与 Excel 差异、已知限制）与 `src/Files/Excel/examples.php`（7 个可运行示例，含导出多 sheet、读取、自定义命名、安全阈值、公式、二进制输出、WPS DISPIMG 图片落盘），示例已实际运行验证。
- 修正 `parseCell()` 文档：移除从未返回的 `hyperlink` 字段声明。
- 新增 3 个回归用例（大整数精度、save NUL、危险扩展名），全量 192 项通过，openpyxl 交叉验证通过。

### 第五轮：导出数值/日期正确性与富文本注音

继续以可复现样本实证，修复三个此前遗漏的确凿正确性缺陷（均由 openpyxl 独立交叉验证）：

- **日期序列号时区错误**：`Export::toExcelSerial()` 用 `getTimestamp()`（UTC 瞬时）计算 Excel 序列号，但 Excel 序列号是「与 timezone 无关的墙上时钟天数」。实测东八区 `2026-01-02 00:00:00` 导出为 `46023.6667`（即 2026-01-01 16:00），少 8 小时；且 1900-03-01 前闰日补偿方向写反（`+=1` 应为 `-=1`）。改用 `gmmktime()` 按年/月/日/时/分/秒原样组装，经 openpyxl 权威验证 1900-01-01→1、1970-01-01→25569、2026-01-02→46024 全部正确，多时区文件导出一致。
- **浮点数精度丢失**：`buildCell()` 用 `(string)$float` 拼接，受 ini `precision=14` 截断（实测 `0.12345678901234566` → `0.12345678901235`）。新增 `formatNumber()` 用 `json_encode`（serialize_precision 最短往返表示）保留完整精度。
- **富文本注音污染正文**：`Import::collectText()` 用 `getElementsByTagNameNS` 无差别抓取所有后代 `<t>`，把 `<rPh>`（拼音/振假名注音）混入单元格值（实测「汉字」→「汉han字」）。改为只遍历直接子 `<t>` 与 `<r>/<t>`，跳过 `<rPh>/<phoneticPr>`；普通富文本与 `xml:space="preserve"` 空格保持无损。
- 新增 3 个回归用例（多时区日期序列号、浮点精度、富文本注音），全量 189 项通过，openpyxl 综合交叉验证（多 sheet/合并/筛选/冻结/特殊字符/日期/浮点）全部通过。

### 第四轮：实证复核与 PHP 8.6 兼容

以可复现样本验证并修复三个此前遗漏的确凿缺陷，并完成 PHP 8.2~8.6 全版本兼容审计：

- **同名工作表死循环**：`addSheet()` 追加 `_2/_3` 后缀时，若名称已达 31 字符上限，截断会把后缀吃掉导致候选名恒定、`while` 无限循环（实证超时）。改为先为后缀预留字符空间再截断，候选名每次递增直至收敛。
- **稀疏远坐标 OOM**：仅含少量单元格但坐标极远（如 `A1` 与 `XFD500001`）的文件，规整密集二维数组时会产生 500001×16384 元素导致内存耗尽（实证 128MB 崩溃）。新增网格元素数上限 `maxGridCells`（默认 500 万，用 `intdiv` 防整数溢出），超限抛明确异常（实测 0.005s / 2MB 优雅拒绝）；可通过 `setLimits()` 第 4 参或 `read()` 的 `max_grid_cells` 选项调整。
- **OOXML 元素顺序违规**：`Export` 把 `mergeCells` 写在 `autoFilter` 之前，违反 CT_Worksheet schema 顺序（权威核实 `autoFilter` 必须在前），严格解析器可能报错。已按规范交换顺序。
- **PHP 8.6 兼容**：官方明确 8.6 起 `filesize()/is_file()/is_readable()` 遇 NUL 字节抛 `ValueError` 且 `@` 无法抑制，`Import::load()` 与 `Security::open()` 前置 NUL 字节检查；经审计未使用 8.6 弃用的 `mb_ereg`/`is_double` 别名、`finally` 内 `return`、构造函数返回值等特性；`file_put_contents/copy` 已检查返回值，`trim` 默认去除 `\f` 对清洗逻辑无害。
- **导出静默失败**：`output()` 读取临时文件失败时原返回空串（会生成损坏文件且不报错），改为抛异常。
- 验证：新增 4 个回归用例，全量 186 项通过、`composer lint` 通过；openpyxl 3.1.5 交叉验证合并单元格与自动筛选共存且顺序合规。

### 实事求是校正（移除猜测、按真实结构实现）

- **纠正微软 Excel 内嵌图片机制**：此前用 `x14:cellImage` + `extLst/imageRef r:id` + 宽泛的 `.//*[@r:embed or @r:id or @r:link]` 属性匹配识别图片——该结构在真实文件中不存在，且会把超链接误判为图片。按权威实现改为真实链路：单元格 `vm` 值元数据索引 → `metadata.xml`(valueMetadata/bk/rc → futureMetadata/rvb) → `rdRichValue` → `rdRichValueStructure`(`_localImage`) → `richValueRel/rel@r:id` → `xl/media`，部件通过 workbook 关系 Type 尾段定位（兼容版本差异）。`source` 标记为 `ms_richvalue`。
- **WPS 与 Microsoft 差异区分**：WPS 内嵌图片为 `=_xlfn.DISPIMG("ID_xxx",1)` 伪公式 + `xl/cellimages.xml` 三段式索引；Microsoft 365 为富值机制；传统浮动图片为 drawing 锚点。三通道严格按各自结构分别识别，来源可追溯。

### 确凿缺陷修复

- **1904 日期系统偏移错误**：此前从 1900 偏移二次换算（serial=0 得到 1895-12-30），改为独立偏移 24107（serial=0 正确得到 1904-01-01）；修正 serial=0 被 `<=0` 误拒的问题。
- **ZIP 炸弹检测误伤合法文件**：压缩比判定缺少绝对体积门槛，导致自身导出的高重复文本文件被误判为炸弹。改为仅当解压体积 ≥1MB 才检查压缩比（ZIP 炸弹危害本质是解压占用巨量内存）。
- **导出非法 XML 字符**：用户输入中的 C0 控制字符会写入非法 XML 导致文件打不开，导出时统一清洗；超长文本按 Excel 32767 字符上限截断。
- **单元格坐标/数量上限**：恶意 `r="ZZZ99999999"` 坐标可使二维结果数组撑爆内存，新增行列上限（1048576×16384）与单元格总数上限（200 万），可通过 `setLimits()`/`max_rows`/`max_columns`/`max_cells` 调整。
- **外部关系误读**：`parseRels` 跳过 `TargetMode="External"` 关系，避免把 URL 当包内媒体路径读取。
- 图片字节按媒体路径缓存，消除同一图片被多单元格引用时的重复解压（内存放大）。

### 能力清单

- `Import`：多工作表、全单元格数据（共享/内联字符串、公式与缓存值、数字、日期、布尔、错误值、ISO 日期）、合并单元格、超链接；三通道图片提取，落盘命名为「工作表_行_列.扩展名」，支持自定义命名、公式值替换与二进制返回。
- `Export`：多工作表、合并单元格、列宽/表头加粗/冻结窗格/自动筛选、日期与数值类型、`output()/save()/download()`；默认防公式注入；下载补齐 `Content-Length`。
- `Security`：ZIP 炸弹、路径穿越、宏/外部链接、危险扩展名、XXE、图片 magic 白名单、安全文件名等，阈值可配置。

### 验证

- 新增/重写用例：真实 Microsoft 365 富值图片样本、超链接不误判、超大坐标拒绝、1904 日期、单元格上限、控制字符与超长文本清洗、ZIP 炸弹量级校准。
- 全量 182 项通过（Excel 相关 23 项），`composer lint` 通过；用 openpyxl 3.1.5 独立交叉验证导出文件：多 sheet、特殊字符、表头加粗、合并单元格、冻结/筛选、日期、公式注入防护均正确识别。

## [未发布] — 遗留疑似缺陷清零（第三轮）

第二轮 CHANGELOG 里「已记录但未改」的 8 项全部核实并修复，另在修复过程中连带发现并修掉 `Curl` 的 4 个连带缺陷。

### 本轮修复清单

| # | 位置 | 类别 | 问题 | 修复 |
|---|------|------|------|------|
| 1 | `QrCode/Common/BitArray::setRange()` | 正确性 | 掩码循环写成 `$j < $lastBit`（丢最后一位），单 bit 区间实际一位都不置位；整字分支用 `0x7fffffff` 漏掉第 31 位 | 改为 `$j <= $lastBit`；整字掩码改 `0xFFFFFFFF`（PHP int 为 64 位，不能用 `-1`，否则污染 32~63 位） |
| 2 | `QrCode/Common/BitArray::isRange()` | 正确性 | 同样用 `0x7fffffff`，第 31 位永不参与比较 | 与 `setRange()` 统一为 `0xFFFFFFFF` |
| 3 | `Data/BigNumberCalculator::power()` | 正确性 | 负指数被当作普通数字串逐位处理，静默返回错误结果 | 显式抛 `InvalidArgumentException`（底数为 ±1 时仍返回 ±1） |
| 4 | `Data/Tree::getParentAndMeNodes()/getParentNodes()` | 一致性 | 未 `array_reverse`，顺序为「自身→根」，与同族 `*Ids` 的「根→自身」方向相反 | 统一反转，两个 `*Nodes` 与对应 `*Ids` 顺序一致（**行为变更**） |
| 5 | `Data/Tree::removeNode()` | 正确性 | 只删自身，子节点 pid 指向不存在的父节点成为孤儿 | 默认级联删除全部子孙（`getChildrenIds()`），新增 `$cascade = false` 可只删自身；同时 `array_values` 重排，避免留下空洞键 |
| 6 | `Date/DateTools::age()` | 正确性 | `diff()->format('%y')` 不带符号，未来日期也返回正数 | 生日晚于当前时间时返回负数 |
| 7 | `Array/DataArray::stddev()` | 正确性 | 均值取自 `avg()`（分母为全部元素数），与参与方差的数值子集不一致 → 混入非数值时结果偏差 | 均值改为 `array_sum($values) / count($values)`，与方差同一集合 |
| 8 | `Array/DataArray::pivot()` | 正确性 | `max`/`min` 与未知聚合方式一律按求和处理（静默错误）；avg 需二次遍历 | 真正实现 `max`/`min`（`null` 初始化区分「无数据」与 0，空组合回落 0）；聚合方式大小写归一 + 白名单校验，未知值抛 `InvalidArgumentException`；单次遍历同时计数 |
| 9 | `BarCode/Renderer/HtmlRenderer` | 布局 | 传给 `analyzeBarcodeStructure()` 的是内容宽度（不含左边距），内部又减一次 `marginLeft`，导致 regions 整体左移，EAN/UPC 分段文字错位 | 改传「`marginLeft` + 内容宽度」的右边缘坐标（与 PNG/SVG 渲染器一致） |
| 10 | `OAuth2/Gateways/Wecom::refreshToken()` | 接口一致性 | 直接返回 array（`getAccessToken()` 结果），与接口声明的 `bool` 冲突 | 写入 `$this->token` 后返回 `true`，令牌通过 `getToken()` 读取 |
| 11 | `OAuth2/Connector/Gateway::refreshToken()` | 接口一致性 | 基类「空实现返回 true」，未实现刷新的 7 个网关（Alipay/Aliyun/Douyin/Gitee/Github/Qq/Sina）会让调用方误判令牌已续期 | 基类改为返回 `false`（能力缺失 ≠ 成功） |

### Curl 连带修复（由 #12 引出）

| # | 位置 | 类别 | 问题 | 修复 |
|---|------|------|------|------|
| 12 | `Http/Curl::parserResponse()` | 崩溃 | 设置 `CURLOPT_FILE` 后 `curl_exec()` 返回 bool，`substr(true, …)` 在 `strict_types=1` 下抛 TypeError —— **`download()` 必定失败** | 非字符串结果统一归一为 `''`；`CURLINFO_CONTENT_TYPE` 为 null 时转 `''`（否则 `stripos(null)` 再次 TypeError） |
| 13 | `Http/Curl::download()/downloadByRange()` | 接口约定 | 返回值只有 `run()` 的结果，不含落盘信息，无法判断下载是否成功 | 抽出 `downloadToFile()`，返回 `{success, file, size, status, error}`：`success` = 无传输错误 && 2xx && 落盘字节 > 0 |
| 14 | `Http/Curl::downloadToFile()` | 正确性 | 默认参数 `CURLOPT_HEADER => true`，与 `CURLOPT_FILE` 组合会把响应头一起写进文件（实测 14 字节文件写出 172 字节） | 下载前显式 `CURLOPT_HEADER => false` |
| 15 | `Http/Curl::putFileFromUrlContent()` | 崩溃 | 复用实例时 `$this->ch` 已被置空，`curl_setopt(null, …)` 抛 TypeError | 入口补 `initCurl()` |
| 16 | `Http/Curl`（4 处） | PHP 8.5 兼容 | `curl_close()` 自 8.5 起弃用，任何请求都会产生弃用告警 | 移除调用，改为断开引用交由 GC（8.0 起 `curl_close()` 本已无作用） |

### 验证

- `php tests/run.php` → **159 项全部通过**
- `php tests/lint.php` → **LINT PASSED**
- `php@8.2.28` 本轮 9 个改动文件 `php -l` → **全部通过**
- 功能实测（34 项断言，PHP 8.5 + `E_ALL` 无告警/弃用）：
  - `BitArray`：单 bit 区间、跨字区间、`setRange(0,64)` 全置位、`isRange()` 对应判定
  - `power`：`2^10`、`(-2)^3/-2^4`、`x^0`、`1^-5`、`(-1)^-3`、负数指数抛异常
  - `stddev`：混入非数值、经典样本（=2.0）、空数组
  - `pivot`：count/sum/max/min/avg + 大写 `MAX` + 非法值抛异常
  - `Tree`：`*Ids` 与 `*Nodes` 顺序一致、级联删除、`$cascade=false`、键重排
  - `age`：过去日期、未来日期（负）、当天（0）
  - `Curl`：`download()` 落盘 14 字节纯净内容、404 判定 `success=false`、连接失败 `error.no=7`、`downloadByRange()`、`putFileFromUrlContent()`、常规 `get()`
  - `HtmlRenderer`：`rightQuietZone.right` 等于「左边距 + 内容宽度」，与最后一根条右边缘对齐（修复前少 10px）

## [未发布] — 注释质量全面提升、示例纠正与逻辑缺陷修复（第二轮）

在「覆盖度已达 100%」之后，进一步做**注释质量**审计（不只看有没有注释，还看是否说清功能、参数/返回值是否准确、示例是否可用）。

**质量指标变化**（脚本 `/tmp/quality_audit.php` 口径：缺 docblock / 缺 `@param` / 缺 `@return` / 描述过短）：

| 指标 | 修复前 | 修复后 |
|------|--------|--------|
| 缺 docblock | 8 | 0（余 5 项为 docblock 内示例伪函数，非真实声明） |
| 缺 `@param` | 480 | **0** |
| 缺 `@return` | 467 | **0** |
| 描述过短 | 512 | 0（余 1 项已人工扩写） |
| 有问题的条目 | **1018** | **6（均为示例伪函数误报）** |

覆盖度维持：类级 **173/173（100%）**、方法级 **2906/2906（100%）**；相邻重复 docblock **0**。

### 重点重写：全局函数文档

- `src/funcs/support.php`：24 个全局函数由「一句话注释」重写为含用途、`@param`/`@return`/`@throws` 与**可运行示例**的完整 docblock；并纠正了原先**错误的示例**：
  - `u_pipeline` 示例原写 `->then()->then()->run()`，实际 `then()` 是终止方法、且不存在 `run()`；改为 `->through(...)->then()`。
  - `u_ok`/`u_err` 示例原调用不存在的 `getValue()`/`getError()`；改为真实的 `unwrap()`/`error()`。
  - `u_blank` 原注释把 `0`、`'0'` 说成「空」，与实现相反；已改正并附实测结果。
  - `u_parse_size` 示例原用 `'2M'`（会抛异常），改为 `'2MB'`。
- 所有示例均以真实代码运行核对输出（如 `u_pipeline(1)->through(+1,*2)->then() === 4`、`u_format_size(1536) === '1.5 KB'`）。

### 其他文档修正

- 合并/清理 **10 处相邻重复 docblock**（Pipeline、Retry、RateLimiter、QrCode×3、MdToH5、Github、SiteMapGenerator、TextToImg 的孤立 `@var`）。
- 为 `Curl`、`CSV`、`Hash`、`Password`、`XssCleaner` 补/移正类级 docblock；`SiteMapGenerator` 的「功能列表 + 使用示例」合并为单个类 docblock。

### 本轮修复的逻辑缺陷（已逐项实测）

| # | 位置 | 类别 | 修复 |
|---|------|------|------|
| 1 | `Security/XssCleaner::isSafeUrl()` | 安全 | 反斜杠会被浏览器等价为斜杠，`\evil.com`/`/\evil.com` 未被拦截；现拒绝以 `\` 或 `/\` 开头 |
| 2 | `Files/CSV::write()` | 安全 | 表头行未做公式注入防护（仅数据行做了）；表头同样过 `sanitizeRow()` |
| 3 | `Net/Ip::isPrivate()/isReserved()` | 正确性 | 非法 IP 经 `!(bool)filter_var()` 反被判为 true；先校验格式，非法一律 false |
| 4 | `QrCode/Common/BitUtils::unsignedRightShift()` | 崩溃 | `$b = 0` 时 `0x40000000 >> -1` 抛 ArithmeticError；`$b<=0` 直接返回（负数取 32 位无符号值） |
| 5 | `Http/Request::segments()` | 崩溃 | 无 URI 时 `trim(array,'/')` 抛 TypeError；先 `implode('/', $default)`，空则返回 `[]` |
| 6 | `Http/Request::isPjax()` | 崩溃 | `$pjax=true` 时从 `:bool` 返回字符串触发 TypeError；返回类型改为 `bool\|string` |
| 7 | `Http/Request::referrer()` | 正确性 | 读取 `HTTP_REFERRER`（拼写错误），恒返回默认值；改为 `HTTP_REFERER` |
| 8 | `funcs/helpers.php::dir_is_empty()` | 正确性/崩溃 | 语义与函数名相反（发现条目返回 true），且对不可打开目录 `closedir(false)` 抛 TypeError；已改正语义并加句柄判空、try/finally |
| 9 | `funcs/helpers.php::relative_path()` | 崩溃 | `realpath()` 失败返回 false 参与字符串函数触发 TypeError；失败时原样返回入参 |
| 10 | `Sundry/Command::getOptVal()` | 崩溃 | 无值选项（`-g`）存为 true，与 `array\|string\|null` 返回类型冲突；放宽为 `array\|string\|bool\|null` |
| 11 | `Date/DateTools::chineseZodiac()` | 崩溃 | 负年份取模得负下标；归一化为 `((y%12)+12)%12` |
| 12 | `Cache/MemoryCache::increment()/decrement()` | 正确性 | 写回时丢失原 TTL 与 tags；改为保留元信息（TTL 按剩余时间续期） |
| 13 | `Convert/Json::fromFile()` | 崩溃 | 根节点为标量时 `decode()` 返回非数组，违反 `array` 返回类型；统一 `(array)` 包裹 |
| 14 | `Image/ImagickTool::createDiagonalCollage()` | 崩溃 | 仅 1 张图时分母为 0 抛 DivisionByZeroError；分母兜底为 1 |
| 15 | `Crypto/Random::dateTime()` | 崩溃 | 起止颠倒时 `random_int(min>max)` 抛 ValueError；自动交换 |
| 16 | `Crypto/AES::decryptXTS()` | 崩溃 | `openssl_cipher_iv_length()` 可能返回 false 直接用于 `substr`；显式判 false 抛异常 |
| 17 | `OAuth2/Gateways/Xiaomi::getRedirectUrl()` | 告警 | 缺 `state` 配置时产生未定义索引；改为 `?? ''` |

### 已记录但本轮未改的疑似问题（已在第三轮全部修复，见上方条目）

`BitArray::setRange()` 少置一位、`Curl::download()/downloadByRange()` 返回值不含下载结果、`BigNumberCalculator::power()` 负指数静默错误、`Data/Tree` 父系接口方向不一致与 `removeNode()` 不级联、`DateTools::age()` 未来日期丢符号、`DataArray::pivot()/stddev()` 聚合偏差、`HtmlRenderer` 的 `totalWidth` 少左边距、OAuth2 `refreshToken()` 语义不一致。

### 验证

- `php tests/run.php` → **159 项全部通过**
- `php tests/lint.php` → **LINT PASSED**（248 文件语法/strict_types/无第三方依赖）
- `php@8.2.28` 对全部 176 个自有文件 `php -l` → **全部通过**
- 注释批次经 token 流比对确认「仅注释变更」；本轮 17 处逻辑修复另做功能实测（18 项断言全部 PASS）

## [未发布] — 中文注释与示例补全（第一批）及附带缺陷修复

先做「注释覆盖度审计」摸清真实缺口（而非盲目开工），再按「缺口大 + 文件小」排序逐批补全。
审计口径：自有类文件 174 个（排除第三方 fork 的 PHPMailer）。

**覆盖度变化**：类级 docblock 153/173 → **158/173（88.4% → 91.3%）**；
方法级 docblock 2667/2906 → **2717/2906（91.8% → 93.5%）**。

### 本批补全的文件

| 文件 | 补全内容 |
|------|---------|
| `src/Support/Sanitizer.php` | 类级 docblock（含 @example）+ 21 个方法注释 |
| `src/Convert/DataSize.php` | 11 个方法注释（含各 toXxx/比较方法） |
| `src/OAuth2/Helper/Str.php` | 类级 docblock + 4 个方法注释 |
| `src/OAuth2/Helper/AES.php` | 类级 docblock + 5 个方法注释（并修正错误注释，见下） |
| `src/OAuth2/Helper/Encryptor.php` | 类级 docblock + 方法注释（含返回结构说明） |
| `src/OAuth2/Helper/ConstCode.php` | 类级 docblock + 方法注释 |
| `src/BarCode/Generator/CodabarGenerator.php` | 6 个方法注释 |
| `src/BarCode/Generator/EAN13Generator.php` | 类级 docblock + 6 个方法注释 |

### 补全过程中发现并修复的缺陷

| # | 位置 | 类别 | 修复 |
|---|------|------|------|
| 1 | `src/OAuth2/Helper/ConstCode.php` `getTypeConst()` | 类型混淆 | 用 `==` 比较 `$type`，而参数声明为 `bool\|string`：传入 `true` 时 `true == 'app'` 为真，会误判为 App 渠道。改为 `===`（已验证：传 `true` 现在返回原渠道 1，修复前误得 21） |
| 2 | `src/OAuth2/Helper/AES.php` `getMode()` | 错误注释 | 原 `@param string\|null $method` 与实际参数 `$key` 完全不符，已修正为正确描述 |
| 3 | `src/OAuth2/Helper/AES.php` `encrypt()/decrypt()` | 防御加固 | `openssl_encrypt/decrypt` 返回 `string\|false`，失败时返回 false 会撞上返回类型 `string` 而抛出难定位的 TypeError。改为显式判 false 并抛 `InvalidArgumentException` |
| 4 | `src/OAuth2/Helper/Encryptor.php` `decryptData()` | 防御加固 | 原仅判断真假，若解密结果是标量（如 `5`）会违反返回类型 `array` 触发 TypeError。改为 `is_array()` 校验后抛 `OAuthException` |
| 5 | `src/Support/Sanitizer.php` `strict()` | 错误注释 | 原注释称「抛出异常」，实际是把错误记录进 `errors()`（静默降级），已修正为准确描述 |

### 验证方法（可复用）

新增 `/tmp/verify_comments_only.php`：对同一文件的 git HEAD 版本与当前版本做 **token 流比对**
（剔除 `T_COMMENT`/`T_DOC_COMMENT`/`T_WHITESPACE` 后逐 token 比较），用以**证明「仅注释变更、逻辑零改动」**，
比人工 diff 更可靠。本批 8 个文件中的 5 个纯注释文件全部通过（✓ 逻辑零改动），
另外 3 个含「有意修复」的文件单独做了功能冒烟验证。

- `php tests/run.php` → 159 项 **ALL PASSED**
- `php tests/lint.php` → **LINT PASSED**
- 全部改动文件 `php -l` 通过

### 剩余缺口（按方法缺口降序）

Http 51、Support 33、BarCode 27、Sundry 25、QrCode 24、Net 18、OAuth2 14（另有 8 个类缺类级注释）、
Convert 12、Files 9 等，合计约 189 个方法与 15 个类待补全。

## [未发布] — PHP 8.2+ 兼容性审计与第三轮深度审查

承接上轮审查，完成「PHP 8.2+ 全面支持」专项审计与第三轮错误 / 异常 / 漏洞 / 逻辑 /
功能 / 架构排查。验证手段：**PHP 8.2.28 全量 248 文件 `php -l` 零语法错误**、
**完整测试套件 159 项在 PHP 8.2 下全 PASSED（E_ALL 无弃用告警）**、lint 全过。

### PHP 8.2+ 兼容性修复

| # | 位置 | 修复 |
|---|------|------|
| 1 | `src/Data/IDCardGenerator.php`、`src/Date/CronExpression.php`（3 处）、`src/Date/TimeZone.php` | `DateTime(Immutable)::createFromInterface()` 是 **PHP 8.3** 才引入的方法，8.2 上运行即 `Error: Call to undefined method`。共 5 处改为跨版本写法（`setTimestamp()` + `setTimezone()`） |
| 2 | `src/Data/Random.php`、`src/Security/Password.php` | 捕获 `Random\RandomException`（**PHP 8.3** Random 扩展类，8.2 不存在）改为捕获 `\Exception`，消除 8.2 下类名不解析的隐患 |

兼容性排查结论（已排除）：类型化常量、属性钩子、`#[Override]`、`json_validate`、
`mb_str_pad`、`array_find*`、8.3/8.4 专有函数均未使用；无 `utf8_encode`/`create_function`
等弃用 API；**继承感知扫描确认自有代码 0 处动态属性赋值**（无 PHP 8.2 Deprecated 风险）。

### 第三轮：安全加固与缺陷修复

| # | 位置 | 类别 | 修复 |
|---|------|------|------|
| 1 | `src/Image/TextToImg.php` | 资源耗尽 / 一致性 | 画布尺寸**此前只有下限、没有上限**，`instance()` 甚至完全未钳制。新增 `MAX_CANVAS_SIZE = 20000` 与 `normalizeDimension()`，在构造器 / `instance()` / `setSize()` 三处统一归一化：下限钳 1、超限抛 `InvalidArgumentException`。避免超大尺寸让 GD 尝试 TB 级分配 |
| 2 | `src/Http/Curl.php` | 资源泄漏 / 逻辑 | 写入文件方法在 `fwrite` 失败时提前 `return` 导致**文件句柄泄漏**；且 `! fwrite(...)` 会把「写入 0 字节（空响应，合法）」误判为失败。改为 `try/finally` 保证关闭，并用 `=== false` 严格判定 |
| 3 | `src/Http/Request.php` | 防御加固 | 解析 `Accept*` 请求头的 3 处正则含冗余嵌套量词 `([\w\-]+)+`，移除语义等价的冗余外层 `+` 消除回溯歧义；`parse()` 增加单片段 512 字符防御性裁剪（请求头由客户端完全控制） |
| 4 | `src/Text/MdToH5.php` | 防御加固 | 水平线正则 `(\1[ \t]*)*` 为量词套量词，改为等价但每轮必消耗字符的 `(?:[ \t]*\1){2,}`，回溯由指数降为线性 |
| 5 | `src/Data/Tree.php`、`src/Xml/Array2XML.php` | 类型安全 | 2 处 `in_array()` 缺失 `true` 严格标志，补齐（全库其余均已严格） |

### 本轮核查为「已安全 / 无需修改」的项

- **Curl 默认安全**：`SSL_VERIFYPEER=true`、`SSL_VERIFYHOST=2`、`TIMEOUT=10`、`CONNECTTIMEOUT=10`
- **时序安全**：JWT / AES / Hash / Token 的签名比较均使用 `hash_equals`
- **Zip Slip**：`Files/Archive::extract()` 有 `realpath` 基准 + `str_starts_with` 校验
- **无硬编码密钥**：Crypto 各算法均要求调用方传入，AES 默认 `aes-256-cbc`
- **`strpos` 用法**：全库均 `!== false`，无位置 0 误判
- **文件锁**：`Cache/FileCache`、`Log/Logger`、`Support/Locker` 均已用 `flock`

### 验证

- `php tests/run.php` → 159 项 **ALL PASSED**
- `php tests/lint.php` → **LINT PASSED**（248 文件）
- PHP 8.2.28 `php -l` 全量 → **0 语法错误**
- 新增行为验证：正则等价性（Accept 头 9 样例 / Markdown hr 16 样例判定与捕获**完全一致**）、
  TextToImg 尺寸归一化 5 场景（超限抛异常、0/负值钳 1、正常尺寸不变、`instance()` 复用路径）

## [未发布] — 全面代码审查：安全 / 正确性 / 性能 / 架构修复轮

对全库 248 个 PHP 源文件做系统性审查，覆盖潜在性能问题、安全隐患及错误、异常、漏洞、
逻辑问题、功能问题、系统设计与架构，并逐项修复。本轮新增回归测试
`tests/Unit/ReviewFixesTest.php`（12 项），全量测试 159 项全 PASSED、lint 248 文件全过。

### 安全修复

| # | 位置 | 修复 |
|---|------|------|
| 1 | `src/funcs/helpers.php` `download_url_file()` | 移除 `$_GET['url']` 自动读取，杜绝任意文件读取 / SSRF；改为强制显式 `$url` 参数、拒绝远程 `scheme://`、可选 `$allowedBaseDir` 目录穿越防护、文件名 CRLF 清洗 |
| 2 | `src/funcs/helpers.php` `base64_to_image()` | 新增图片扩展名白名单（png,jpg,jpeg,gif,webp,bmp,wbmp,xbm,ico），拒绝 `data:image/php` 之类写入 `.php` webshell |
| 3 | `src/funcs/helpers.php` `buildRequestFormAndSend()` | 修复反射型 XSS（action/name/value 经 `htmlspecialchars(..., ENT_QUOTES)` 转义）；内部全局函数 `traverseChildArr` 改为闭包变量，避免二次调用重复声明函数致命错误 |
| 4 | `src/funcs/helpers.php` `str_en_code()` | 移除硬编码默认密钥 `'wei_si_fang'`（杜绝「无密钥等价于明文」），空密钥抛 `InvalidArgumentException`；修复 `expiry=0` 永不过期语义（详见正确性 #7） |
| 5 | `src/OAuth2/Connector/Gateway.php` | `$checkState` 默认改为 `true`（默认开启 OAuth2 CSRF state 校验），新增 `disableCheckState()` 供显式关闭 |
| 6 | `src/Net/Ip.php` `getClientIp()` | 改为可信代理模型：默认不信任任何转发头（防 IP 伪造），仅当 `REMOTE_ADDR` 命中 `$trustedProxies` 才解析 `X-Forwarded-For` 等 |
| 7 | `src/Support/Event.php` / `src/Array/DataArray.php` | `matchWildcard()` / `searchKey()` 修复 `preg_quote` 前 `*?` 被错误转义导致通配符完全失效（潜在逻辑绕过） |
| 8 | `src/Support/DataArray.php` `fromXml()` 等 | `simplexml_load_string` 增加 `LIBXML_NONET`（XXE 防护） |

### 正确性与逻辑修复

| # | 位置 | 修复 |
|---|------|------|
| 1 | `src/funcs/helpers.php` `class_basename()` | 修复 Unix 下分隔符方向错误（原为 `str_replace('/','\\',...)`），现 `basename(str_replace('\\','/',$className),'.php')` |
| 2 | `src/funcs/helpers.php` `truncate()` | 调整 `$start >= $strLen` 检查顺序，修复越界 `start` 的 off-by-one |
| 3 | `src/Data/BigNumberCalculator.php` `divide()` | 除数字符串 `"0"` 也被拦截（`\|\| $b === '0'`），修复字符串 "0" 绕过除零保护 |
| 4 | `src/Data/IDCardGenerator.php` `generateSequenceCode()` | 修复序列码奇偶性与性别不符（seq=999 女性分支错误），现用 `($sequence\|1)`/`($sequence&~1)` 钳制 1..999 |
| 5 | `src/Support/Fluent.php` `assertPropertyType()` | **修复交叉类型（A&B）被当作联合类型（A\|B）处理**：缺失 `use ReflectionIntersectionType` 导致 `instanceof` 始终 false 并回退 union 分支；现交叉类型要求全部满足 |
| 6 | `src/Support/Arr.php` `set()` | null 键写入非数组值时抛 `InvalidArgumentException`（原返回非数组违反 `:array` 返回类型） |
| 7 | `src/Support/Fluent.php` `str_en_code()`（详） | `expiry=0` 现嵌入时间戳 `0` 表示永不过期，并修复 `substr(...)==0` 死代码（宽松比较对真实时间戳恒为 false）；解码端用 `(int)` 严格判定 `===0 \|\| 未来` |
| 8 | `src/Support/Arr.php` `unique()` | O(n²) `in_array` 改为基于 hash 键去重（`spl_object_hash`/`md5(serialize)`/`get_debug_type`） |

### 性能与架构修复

| # | 位置 | 修复 |
|---|------|------|
| 1 | `src/Http/Curl.php` | `debug()` 将流存入属性避免句柄泄漏；`closeDebug()`/`__destruct()` 关闭 debugStream 与 curl 句柄；`download()`/`downloadByRange()` 用 `try/finally` 关闭文件句柄 |
| 2 | `src/Http/Response.php` `sendLargeFile()` | 替换 `fread(fopen(...), filesize(...))`（整文件入内存 + 句柄泄漏）为 `stream_get_contents` + `try/finally` + `fclose` |
| 3 | `src/funcs/helpers.php` `img_base64()` | 替换 `fread(fopen(...), filesize(...))` 为 `file_get_contents` |
| 4 | `src/Data/Tree.php` | 新增懒加载索引（`buildIndex`/`findNode`/`invalidateIndex`），`isDescendant`/`getParentAndMeIds` 等由 O(n²) 线性扫描降为 O(n)，并在 `setData`/`addNode`/`removeNode`/`updateNode`/`reset`/`where` 中失效索引 |
| 5 | `src/funcs/helpers.php` `create_dir_or_filepath()` | 修复传入「目录路径/」时 `dirname()` 误剥离目标目录本身（把 `a/b/c/` 当成父级 `a/b` 计算），导致 `touch` 失败、目标目录永不创建；现正确区分目录/文件目标 |

### 验证

- `php tests/run.php`：12 类 / **159 项**全 PASSED（本轮新增 `ReviewFixesTest` 12 项）。
- `php tests/lint.php`：248 文件语法通过，全部声明 `strict_types=1`，无未声明第三方命名空间，无 PHP 结束标记。
- 重点回归用例：`Event` 通配符匹配、`DataArray::searchKey` 含 `/` 模式、`Arr::set` null 键、`BigNumber` 除 "0"/空串、`IDCardGenerator` 性别奇偶、`Fluent` 交叉类型（A&B 必须全满足 / A|B 任一即可）、`Ip::getClientIp` 可信代理、Tree 祖先查询、`class_basename` Unix、`buildRequestFormAndSend` 转义+二次调用、`str_en_code` 强制密钥+`expiry=0` 永不过期、`base64_to_image` 扩展名白名单。
- 冒烟验证：`create_dir_or_filepath` 文件场景（Curl cookie/debug 文件）与目录场景（base64_to_image）均正确创建；`str_en_code` 在 `expiry=0/60/3600` 可往返、过期 TTL 返回空串。

---

## [未发布] — BarCode / QrCode 扫码一致性复检轮（旧产物清理 + 渲染加粗）

针对「用 `tests.php` 生成图扫码仍报错」的复检，逐项定位后确认并修复：

### 根因

1. **源码树残留修复前的旧产物**：`src/BarCode/test_output_*`（6 批）与
   `src/QrCode/test_output_*`（3 批）是**编码表修复前**由旧版 `tests.php`
   输出到包内的 PNG（旧 ITF-14/Codabar 图存在确定性误读：如 itf14_basic
   旧图被 zbarimg 读成 `18400141255793`、codabar_basic 读不出），用户对旧图
   扫码自然复现旧症状。上一轮 CHANGELOG 虽声明「输出目录已改 + 残留已删」，
   但**实际只改了 `src/BarCode/tests.php`，残留目录未删、`src/QrCode/tests.php`
   仍写包内目录**——承诺与实际不符。
2. **默认渲染模块过细**：PNG/SVG 默认 `moduleSize=2`，EAN-13 整图仅约
   234×125px（95 模块 × 2px），真机/弱扫码器易把细条误读（如 `6901234567892`
   在个别工具下被读成 `6907834567898`——后者为合法 EAN-13 但内容错误）。
3. **Bookland EAN（978/979 前缀）的显示差异是扫码器功能**：ISBN/ISSN 条码
   被手机扫码 App 自动转换成 ISBN-10 显示（如 `9780201379624` 显示为
   `0201379627`、`9783161484100` 显示为 `316148410X`，均为其合法 ISBN-10），
   **不是条码内容错误**——zbar/ZXing 等原始输出工具始终读到完整 13 位原文。

### 修复

| # | 位置 | 修复 |
|---|------|------|
| 1 | 源码树 | 删除 `src/BarCode/test_output_*` 与 `src/QrCode/test_output_*` 全部残留产物目录（已被 `.gitignore` 忽略，属历史脏产物），杜绝误扫旧图 |
| 2 | `src/QrCode/tests.php` | 输出目录启用 `sys_get_temp_dir()`（原注释掉的实现），与 BarCode 侧及 CHANGELOG 声明对齐；`.gitignore` 补 `src/QrCode/test_output_*/` |
| 3 | `src/BarCode/tests.php` | 供扫码验证的 15 组基础用例（EAN-8/13、UPC-A、ITF-14、Codabar、ISBN）统一 `config(['moduleSize' => 3])`，`code128_long` 提 `height(200)`——模块 2px→3px，真机可扫性显著提升；文件尾部提示补充「ISBN-10 自动转换为扫码器功能」说明 |

### 验证

- 当前源码 `tests.php` 全量产物经 **zbarimg 真实解码**：用户点名全部正确——
  `itf14_basic → 15400141288763`、`codabar_basic → A1234567890B`、
  `code128_long → A×50`、`ean13_basic/scan_test_ean13 → 6901234567892`、
  `ean13_978_prefix/isbn13_basic → 9780201379624`、`isbn10_convert → 9780306406157`、
  `isbn13_full → 9783161484100`。
- **ZXing** 双端验证 20/20 PASS（`/tmp/bcimg` moduleSize=3 图集）。
- `php tests/run.php` 全量测试 ALL PASSED。
- 注：UPC-A 在 zbar 下输出带前导 0 的 13 位（`0012345678905`）为其 EAN-13
  化显示约定；ISSN 输出 `977` 前缀 EAN-13（`9771234567003`）为国际标准封装，
  二者内容均正确，非缺陷。

---

## [未发布] — 零第三方运行时依赖化

本包正式成为**完全自包含、零第三方 composer 运行时依赖**的独立工具库。

- **移除 `picqer/php-barcode-generator`**：`BarCode` 模块本就是自研实现
  （`Generator/` 下 9 种码型 + 自有渲染器，无任何 Picqer 代码引用），
  仅文档措辞提及过该库，已改写为对齐 GS1 / AIM / ANSI 标准规范。
- **移除 `psr/cache`**：唯一使用点是 `Minify::cache()` 的 PSR-6 适配签名。
  现改为鸭子类型（参数去类型化，仅要求对象提供 `set()` 方法），
  任何 PSR-6 缓存实现或本包 `Cache` 模块缓存项均可直接传入。
- **`composer.json` 收敛**：`require` 仅保留 `php>=8.2`、`ext-json`、`ext-mbstring`；
  可选集成点（Laravel ServiceProvider / PHPMailer OAuth）保留在 `suggest`，
  由宿主环境按需提供，不属于运行时硬依赖。
- **lint 护栏更新**：`tests/lint.php` 白名单移除 `Picqer`/`Psr` 等已废弃根，
  并新增说明——任何新的第三方 `use`（如曾引入过的 picqer/psr/cache）
  都会被标记为「未声明」，防止依赖回归。
- 验证：语法 248 文件全过、lint PASSED、`tests/run.php` 10 类 / 144 项全 PASSED。

---

## [未发布] — BarCode / QrCode 深入修复轮

对 `BarCode`（条形码）与 `QrCode`（二维码）两个模块做了深入分析与修复，
并补充回归测试。全量测试 **10 类 / 144 项 ALL PASSED**。

### BarCode 渲染器（三端行为对齐）

| # | 位置 | 问题 | 修复 |
|---|------|------|------|
| 1 | `Renderer/PngRenderer::createImage` | 长竖线（保护符）从 `marginTop` 起绘 `height×ratio`，但画布高度只预算普通 `height` —— `longBarRatio>1` 时延长部分被画布**底部裁剪**（默认 ratio1.1 裁 8px，1.5 裁 30px） | 条区高度改为 `ceil(height×ratio)`（仅 `rotateLongBars` 且存在长竖线位置时），文字/边框预算顺序不变 |
| 2 | `Renderer/SvgRenderer::render` | 同上，SVG viewBox 高度不足导致长竖线被视口裁剪 | viewBox 高度追加 `ceil(height×(ratio-1))` |
| 3 | `Renderer/BaseRenderer` | `HtmlRenderer` 曾忽略 `longBarRatio/quietZoneWidth/rotateLongBars` 配置 | 抽取公共 `quietZoneWidthPx()` / `longBarsEnabled()` / `buildBarGeometries()` / `splitDisplaySegments()`，Png/Svg/Html 三端共用，消除各自重复实现 |
| 4 | `Renderer/HtmlRenderer` | ① 长竖线超高挤占文本（overlap）；② CSS 容器高度不含延长量；③ 文本不分段 | 长竖线向下延长 `overhang`，wrapper 高度随之增加，文字定位在长竖线底部之下；EAN/UPC/ISSN 文本改为 `splitDisplaySegments` 分段绝对定位（与 Png/Svg 同语义），其余条码按 `textAlign` 对齐；全部文本走 `htmlspecialchars(ENT_QUOTES)` |

### QrCode（SVG 装饰补齐）

- `QrCode::toSvg()`：Logo 圆形/圆角 **clipPath 裁剪**、阴影、背景垫片、水印此前仅 PNG 实现，SVG 路径被静默丢弃 —— 现全部补齐（阴影 rect/circle、垫片、`clip-path` + 前置 `<clipPath>` 定义、九宫格 `<text>` 水印并 XML 转义）。
- 兼容性修正：`<clipPath>` 原出现在引用它的 `<image>` **之后**（部分渲染器不支持后向引用），现前移到 logo 块开头声明；裁剪/非裁剪分支统一输出 `href` data URI 与 `preserveAspectRatio`。
- SVG 文本统一 `htmlspecialchars(ENT_XML1|ENT_QUOTES)`，用户内容（中文/Emoji/`<>`）不破坏 XML 合法性。

### File / 测试基建

- `File` 绝对路径缺陷（此前 `normalizePath` 丢弃前导 `/`）已修复并补回归测试。
- `src/BarCode/tests.php` / `src/QrCode/tests.php` 输出目录由包内 `test_output_*` 改为 `sys_get_temp_dir()`，删除源码树中全部残留 `test_output_*` 产物目录。
- 新增 `tests/Unit/BarCodeQrCodeTest.php`（8 项）与 `tests/Unit/FileTest.php`（14 项）。
- 【API 约定】`BarcodeBuilder` **无** `ean13()/code128()/make()` 快捷方法且 `create()` 不带参；一律 `BarcodeBuilder::create()->type(...)->data(...)` 链式调用（`data` 缺失会抛「数据不能为空」）。

---

## [未发布] — 一维条码「扫码一致性」修复轮（真机解码双端验证）

针对用户报告的「真扫码器读取结果与生成内容不一致」，引入 **ZXing（Google）与
ZBar 两个第三方真实解码器** 对库生成 PNG 做交叉解码验证（含全部报错样本），
揪出并修复 3 个导致生成像素无法被外部扫码器正确识别的编码缺陷。
全量测试 **11 类 / 147 项 ALL PASSED**；ZXing 真实解码 **20/20 一致**、
zbarimg **19/20**（仅含 `:/.+` 符号字符的 Codabar 属 zbar 解码器能力边界，
ZXing 可正确识别）。

| # | 位置 | 缺陷 | 修复 |
|---|------|------|------|
| 1 | `Generator/Code39Generator` | 字符间隔常量 `INTER_CHAR_GAP=2`(px) 被 `÷窄宽` 后仅 1 单位（渲染 2px），**比字符内窄元素（4px）还窄**——间隔被扫码器并进窄元素分类，窄/宽判定失效 | 间隔改为 1 个窄宽（常量 4px → `÷2` 后 2 单位 = 4px），宽窄比恢复标准 3:1 |
| 2 | `Generator/CodabarGenerator` | 编码表在 `1/2/4/7/+` 五个字符上使用自造模式（与 ZXing / jsBarcode 权威表不符），真扫码器按标准表错读或拒读；且旧表对 `:/+.` 误注为“2 宽”（标准中 `:/`、`.` 为 3 宽、`+` 为 5 宽） | 按 ZXing `CodaBarReader` 权威表逐字符修正，注释同步订正 |
| 3 | `Generator/ITF14Generator` | 编码表在 `5/6/8/9` 上宽位错位，真扫码器（zbar/ZXing）按标准表把内容**确定性翻转**（`5↔8`、`6↔9`；用户样本 `15400141288763` 被读成 `18400141255793`） | 按 jsBarcode / zbar / ZXing 三家共识的 I2of5 表（每数字恰 2 宽，jsBarcode `BINARIES`）逐位修正 |

验证与测试增强：

- 新增 `tests/Unit/BarCodeDecodeRoundTripTest.php`（3 方法，像素级往返 + 表不变量）：
  - 25 条用例像素往返（含用户全部报错样本与 978/ISBN/ISSN/校验位边界），
    Codabar/ITF-14 是 zbar 等第三方难以覆盖的码型，故由库内独立解码器逐像素还原；
  - 不变量断言改为**对照 ZXing / jsBarcode 权威表逐字符硬核验**（不再做
    “数据字符一律 2 宽”这类与标准不符的假设）——上轮“自洽但外部不兼容”的
    错误正是因此漏检；
  - ITF 像素解码器同步适配权威表（宽元素个数非固定假设移除）。
- 清理 PHP 8.5 噪音：`imagedestroy()`（8.0 起空操作、8.5 deprecated）与
  `ReflectionProperty::setAccessible()`（8.1 起默认可访问）均按版本守卫。
- 第三方真机验证方法（开发辅助，不入包）：
  `@zxing/library` + `pngjs` 直接解码 PNG 断言内容（ITF/Codabar 等全格式）；
  `zbarimg --raw` 交叉复验。**注意**：`MultiFormatReader` 解码 Codabar 必须显式传
  `POSSIBLE_FORMATS=[CODABAR]`，否则该 reader 不被触发返回 null；
  ZBar 对 UPC-A 以 EAN-13（前导 `0`）形式输出，与 12 位 UPC-A 语义等价，属解码器
  输出约定而非条码缺陷。

---

## [未发布] — 全面审计与修复

本轮对整个代码库做了系统性审计（语法 / 类型 / 逻辑 / 安全 / 打包 / 文档），
共修复 **13 个会导致运行时崩溃的致命缺陷**、**9 个逻辑与功能缺陷**，
并补齐了测试基建与文档。

---

### 🔴 致命缺陷（会导致崩溃或进程终止）

| # | 位置 | 问题 | 修复 |
|---|------|------|------|
| 1 | `Support/Retry::doSleep()` | `usleep(max(0, $delay) * 1000)` 传入 **float**。内部函数在 `strict_types=1` 下即使收到整数值的 float（如 `100.0`）也会抛 `TypeError`——**任何需要等待的重试都必然崩溃** | 显式取整 `usleep((int) round($delay * 1000))`，并补充注释说明该陷阱 |
| 2 | `Data/CountryNumber` | 部分条目的 `number` 字段是数组，代码直接对其调用 `str_contains()` → `TypeError` | 新增 `normalizeNumbers()` 统一归一化为字符串列表，所有查询方法均走它 |
| 3 | `Data/BigNumberCalculator` | 除法用递归逐位试商，除数为 `1` 或数值极大时递归深度指数放大 → 爆栈 | 改为迭代长除法 |
| 4 | `Net/Ip::rangeToCidr()` | 算法方向错误（从 `/32` 起向大块试探、命中即停），**任何区间都返回 /32**；`0.0.0.0~255.255.255.255` 会生成 42 亿条记录 → **内存耗尽** | 重写为「对齐约束 + 容量约束」取交集的标准算法，产出最精简且精确覆盖的 CIDR 列表 |
| 5 | `Http/Request` | 请求头回退实现误用 `headers_list()`——该函数返回的是**待发送的响应头**，不是请求头，导致 FPM/CLI 下所有请求头丢失 | 改为从 `$_SERVER` 的 `HTTP_*` 重建（含 `CONTENT_TYPE`/`CONTENT_LENGTH` 特判） |
| 6 | `Security/XssCleaner` | 基于正则，存在 4 类可绕过缺陷（详见下方「安全」） | 重写为基于 `DOMDocument` 的 DOM 树过滤 |
| 7 | `Support/Fluent::__call()` | 用 `property_exists()` 判断，可从外部写入 `protected`/`private` 属性（绕过封装）；赋 `null` 给非 nullable 类型化属性 → `TypeError` | 反射校验「public 且非 readonly」，并按属性声明类型做前置校验，错误时抛出语义明确的异常 |
| 8 | `Convert/Json::toArray()` | 根节点为标量（`5`、`"str"`）时返回标量 → 触发返回类型的 `TypeError` | 标量包装为单元素数组；新增 `$wrapScalar` 参数可改为抛 `JsonException`。`toObject()` 同样修复（JSON 数组根节点） |
| 9 | `Support/EnumHelper` | 对纯枚举（`UnitEnum`）访问 `->value` → `TypeError`；对非枚举类调用 `::cases()` → `Error` | 纯枚举的 value 回退为 name；所有入口统一 `assertEnum()` 校验 |
| 10 | `funcs/helpers.php::array_to_tree()` | 递归下钻无环检测，`A→B→A` 或 `id === pid` 时**无限递归直至爆栈** | 增加递归路径 `$path` 集合；同时修复缺失 `pid` 字段时的 `Undefined array key` 警告 |
| 11 | `Convert/Number::roundTo()` | `if ($multiple === 0)` 在 strict_types 下 `0.0 === 0` 恒为 `false`，传入 `0.0` 会绕过校验 → `DivisionByZeroError` | 先转 float 再与 `0.0` 比较 |
| 12 | `Str/StringHelper::similarity()` | 直接用原生 `levenshtein()`：按**字节**比较（中文结果错误），且参数超 255 字节时直接返回 `-1` | 新增 `levenshteinDistance()`，按字符计算（滚动数组 DP），并对超限输入给出明确异常 |
| 13 | `Support/Timer::sleep()` | 负数未校验；被信号中断时 `time_nanosleep()` 返回剩余时间数组却未补足，导致睡眠时间远短于预期 | 增加参数校验 + 中断后循环补足剩余时间；`withTimeout()` 增加溢出夹取 |

---

### 🟠 逻辑与功能缺陷

| # | 位置 | 问题 | 修复 |
|---|------|------|------|
| 14 | `Data/Version::satisfies()` | 不支持 `\|\|`（或）、空格分隔的且条件、`!=`、以及 `>=1.0` 这类省略段的部分版本号 | 重构为「先按 `\|\|` 切或组 → 组内按空白/逗号切且条件 → 单个条件解析」；新增 `normalizePartial()` 补齐版本号；补充 `!=` / `<>` 运算符 |
| 15 | `Data/Random::pickMany()` | `unset()` 后 `array_values()` 重建，可能返回重复元素或数量不足 | 改为先洗牌键再切片，保证不重复 |
| 16 | `Support/Hash::consistent()` | 权重用 `crc32`，实测分布极不均匀（3 节点约 50%/25%/25%） | 改用 md5 前 8 位十六进制；实测 4 节点 40000 次分布为 10012/9886/9962/10140 |
| 17 | `Support/Defer` | `execute()` 之后再 `add()` 会被静默丢弃；`while ($cb = array_pop(...))` 用真值判断 | 已执行后再注册抛 `RuntimeException`；循环改用 `!== null` 判断 |
| 18 | `Support/Pipeline` | `peek()` 永远返回初始数据；`then()` 的终点回调不受 `catch()` 保护 | 缓存最近一次执行结果供 `peek()` 返回，新增 `initial()`；终点回调纳入同一异常处理路径；新增 `tap()` |
| 19 | `Support/Result::map()/mapErr()` | `map()` 可能把 `null` 传给 `err()` → `TypeError`；`mapErr()` 未处理回调返回非 `string\|Throwable` | 抽出 `propagateErr()` 兜底；`mapErr()` 对返回值做类型处理 |
| 20 | `funcs/support.php` | ① `u_str()` 传字符串时原样返回字符串（API 设计缺陷，无法链式）<br>② `u_class_uses_recursive()` 对不存在的类，`class_parents()` 返回 `false` 参与运算 → `TypeError`<br>③ `u_data_set()` 文档称支持对象，实际只支持数组<br>④ `u_data_get()` 用 `isset()` 判断属性，属性值为 `null` 时误判为不存在<br>⑤ `u_trait_uses_recursive()` 指数级重复遍历<br>⑥ `u_throw_if()` 对不存在的异常类给出模糊错误 | ① 改为始终返回 `Str` 实例<br>② 前置 `class_exists` 校验<br>③ 支持对象属性写入<br>④ 改用 `property_exists()`；完整键优先整体匹配<br>⑤ 增加 `visited` 集合<br>⑥ 校验异常类，抛出明确 `InvalidArgumentException` |
| 21 | `Convert/DataSize::parse()` | 正则 `[\d.]+` 接受 `1.2.3`，被 `(float)` 静默截断为 `1.2`；缺少 `toPb()`；`autoFormat()` 对字节级也输出小数（`512.00 B`） | 收紧正则 + 数值校验；补充 `toPb()`；字节级不输出小数；补充负数/空值校验 |
| 22 | `Str/StringHelper::snake()/slug()` | 未处理 `preg_replace()` 返回 `null` 的情况，后续 `mb_strtolower(null)` / `trim(null)` 触发弃用警告 | 全部加 `?? $value` 回退 |
| 23 | `funcs/helpers.php` | `getallheaders()` 在 CLI/CGI 下不存在且无守卫（4 处）；`is_alipay_browser()` 误判 `X-Weibo-From`（复制粘贴遗留） | 新增 `get_http_headers()`（大小写不敏感、兼容 CLI），替换全部调用点并修正支付宝判断 |
| 24 | `Support/Fluent::fill()` | 同 #7，未知键与类型不校验 | 与 `__call()` 共用同一套校验逻辑 |

---

### 🔒 安全

- **`Security\XssCleaner` 重写为 DOM 实现**。原正则实现存在 4 类可绕过手法：

  | 绕过手法 | 示例 |
  |----------|------|
  | 属性无引号 | `<div onclick=alert(1)>` — 正则只匹配带引号的属性值 |
  | 协议中插空白/控制字符 | `href="java\tscript:alert(1)"` — 浏览器解析时会忽略 TAB |
  | 实体编码 | `href="&#106;avascript:alert(1)"` — 解码后即为 `javascript:` |
  | `strip_tags()` 不过滤属性 | `<p onclick=...>` 经 `strict()` 后事件处理器原样保留 |

  现实现要点：DOM 解析（`LIBXML_NONET` 防 XXE）→ 移除危险标签与注释 → 逐个属性校验（删除所有 `on*`、URL 属性走协议白名单）→ 协议判定前先解码实体、剔除空白与控制字符。

- **`Files\Archive` 的 Zip Slip 防护**：经核查已存在且实现正确（手动解析路径、禁止 `..` 逃出根目录），本轮未改动。

- **打包依赖补全**：`Minify::cache()` 的公开签名依赖 `Psr\Cache\CacheItemInterface`，但 `psr/cache` 未写入 `composer.json`，使用者调用该方法必然 `Class not found`。已将 `psr/cache` 加入 `require`，并为 `league/oauth2-client`（PHPMailer OAuth）、`illuminate/support` 及各可选扩展补全 `suggest`。

---

### ✨ 新增

- **`Str\Str`** — 流式字符串包装类，把 `StringHelper` 的静态方法包装成链式接口：
  ```php
  (string) u_str('foo-bar')->camel();   // 'fooBar'
  u_str('abc')->contains('b');          // true（非字符串结果直接返回）
  u_str('13812345678')->maskMobile();   // '138****5678'
  ```
- **`get_http_headers()`** — 大小写不敏感的请求头读取，兼容 CLI/CGI（替代 `getallheaders()`）
- **`StringHelper::levenshteinDistance()`** — 按字符的编辑距离（对外可用）
- **`Pipeline::tap()` / `Pipeline::initial()`**
- **`Result`**：`attempt()` `isOkAnd()` `isErrAnd()` `mapOr()` `andThen()` `orElse()` `unwrapErr()` `toArray()` 与 `JsonSerializable`
- **`EnumHelper::isEnum()`**
- **`DataSize::toPb()`**
- **测试套件**：122 个回归测试，零测试框架依赖（`composer test`）
- **静态检查**：`composer lint`，4 项自动检查

---

### ⚠️ 兼容性说明

以下行为变更是刻意的安全/正确性修复，升级时请注意：

1. `Security\XssCleaner::strict()` 现在**会过滤属性**（此前只过滤标签）。白名单之外的属性全部移除。
2. `Convert\Json::toArray()` 对标量根节点返回 `[标量]`（此前抛 `TypeError`）。如需严格语义，传入第二参数 `false` 使其抛 `JsonException`。
3. `Support\Fluent` 不再允许通过 `__call` 写入 `protected`/`private` 属性。
4. `Support\Defer::add()` 在已执行后调用会抛 `RuntimeException`（此前静默丢弃）。
5. `Net\Ip::rangeToCidr()` 的返回值发生变化——原来是逐地址的 `/32` 列表，现在是聚合后的最小 CIDR 集合（**结果正确且与输入区间等价**）。
6. `u_str()` 的返回类型由 `StringHelper|string` 改为 `Str`。

---

### 📝 文档

- 重写 `README.md`：补全全部空章节，新增完整模块总览（27 个命名空间）、分模块用法示例、全局函数参考、测试与静态检查说明、安全说明、常见问题
- 新增 `CHANGELOG.md`（本文件）

---

### 🔧 开发过程中记录的陷阱

供后续维护参考：

1. **`?>` 会终止 PHP 代码块，即使在 `//` 注释中**。在注释里写 `` `<?xml ... ?>` `` 会让 PHP 提前退出代码模式，文件被截断。字符串中的 `?>` 是安全的，注释中的不是。`composer lint` 会自动检测。
2. **数组键会把纯十进制数字字符串转为 int**。`$map['86'] = true` 实际键是 `int 86`，`array_keys()` 返回 `[86]`，导致后续 `in_array('86', ..., true)` 严格比较永远失败。去重应使用值数组 + `array_unique()`。
3. **`usleep()` 等内部函数不接受 float**，即使值恰好是整数。这与用户态 `int` 参数的行为不同。
4. **PHP 允许通过 `->` 调用静态方法**，因此在类上定义 `__call` 无法拦截同名的静态方法调用。要做流式包装需使用独立的包装类（`Str` 即如此）。
