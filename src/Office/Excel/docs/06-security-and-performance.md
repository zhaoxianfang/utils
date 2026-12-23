# 安全与性能（Excel）

## 一、防注入

| 攻击面 | 防御措施 |
|---|---|
| CSV 公式注入 | `Csv::binary()` 默认 `escape_formula=true`，为 `= + - @ Tab CR` 开头字段加前导单引号 |
| Excel 公式注入 | 写侧 `formulaRisk()` 分级拦截高危公式；读侧 `Security::checkFormula()` 对单元格公式过闸 |
| XML 注入 | `Cell::escapeXml()` 委托 `OfficeUtil::escapeXml()` 转义并剔除非法控制字符 |
| XXE / Billion Laughs | `Security::parseXml()` 拒绝 DOCTYPE/ENTITY，禁用外部实体与网络（`LIBXML_NONET`） |
| 路径穿越/重复条目 | ZIP 条目名拒绝绝对路径、`..`、`\\`、重复名、NUL 字节 |
| HTTP 头注入 | `DownloadResponse::headers()` 清洗文件名中的 CR/LF/引号/分号 |

## 二、防伪装

- `Detector::isCodeFile()` + `Detector::detect()` 双闸门（零解压中央目录扫描 + `xl/workbook.xml` 主部件核验）；
- `Excel::isExcel()` 支持无扩展名合法表格与扩展名伪造（如 `.docx` 内容实为 xlsx）识别；
- `Security::open()` 白名单仅允许 `.xlsx`/`.xlsm`（或无扩展名，由主部件兜底）。

## 三、落盘只可读不可执行

与 Word 共用 `FileGuard` 四道防线：系统目录写保护 → 磁盘余量校验 → 拒绝软链并安全覆盖写 → `chmod 0444`；
`Csv::write()` 额外限制扩展名白名单 `csv/txt/tsv/tab/dat`；`Response::saveCli()` 仅允许 `xlsx/xlsm/csv`；
`protectUploadDir()` 生成 Apache `.htaccess` 与 nginx 片段。

## 四、防内存泄漏与文件打满

| 机制 | 说明 |
|---|---|
| 流式读取 | `Csv::iterate()` / `Excel::iterate()` 使用 Generator 逐行产出，避免全量载入 |
| ZIP 炸弹防护 | 源文件 100MB、解压总量 500MB、压缩比 200:1（≥1MB 才检查）、条目 10000 |
| 网格限流 | `max_read_rows`、`max_grid_cells`（5000000）、`max_cells`、`max_bytes` |
| 图片限流 | `MAX_IMAGE_BYTES` 10MB / `MAX_IMAGE_COUNT` 100（导出）；`max_image_size` 20MB / `max_images` 500（导入） |
| 稀疏坐标防护 | 导入解析先按行列边界限流，避免稀疏大坐标 OOM |
| 自动清理 | `FileCleaner::register()` shutdown 自动清理过期/超额文件；不递归、不删软链与 `.htaccess` |
| 零临时文件写出 | `Export::output()` / `download()` 及图片探测均在内存中完成，Web 下载不写临时文件、无需 `ext-zip`，从根源消除并发覆盖与残留文件风险 |
| 资源释放 | `ZipWriter` 归档完成后及时释放大二进制变量；仅 `save()` / `saveCli()` 真正写盘并统一 0444 只读 |

## 五、附件 opt-in 策略

默认 `reject_embedded=true` 拒绝 `xl/embeddings/*`；可信来源显式传 `attachments=true` 才只读解析，
支持 `attachment_binary` 与 `attachment_path` 落盘（0444 只读、禁止脚本扩展名）。

## 六、边界与健壮性加固

- **公式求值安全边界**：`Formula::tokenize()` 使用 ASCII 字节判定与 token 数上限保护，未加引号的中文/全角字符不会造成游标停滞与内存耗尽；极端日期序列号统一返回 `#NUM!` 并消除 `float→int` 溢出 Warning，`TEXT` 区分小时后的分钟占位符，`DATE` 支持月份/日期回退。
- **时间数据无时区漂移**：`Import::parseIsoDate()` 剥离 ISO 时区后缀后固定以 UTC 解析，避免 `Z` / `±HH:MM` 在东八区等环境跨日；`Export::toExcelSerial()` 与 `Import::serialToDateTime()` 统一按 1900 闰日规则与墙上时钟互转。
- **图片处理健壮性**：`OfficeUtil::imageSize()` 覆盖 PNG/JPEG/GIF/BMP（含 OS/2 DIB12）/WebP 并对截断输入做最小长度校验；`Export` 与 `Word` 共用同一实现；落盘图片校验实际写入字节数。
- **宏与 CFB 静态分析防护**：`Macro` 目录树遍历设 visited 集合、DIFAT 链设去重与上限，拒绝畸形/循环 CFB；改写 XML 部件前拒绝 DOCTYPE/ENTITY 并禁用网络；`Macro::strip()` 校验写入字节数与磁盘余量。
- **空数据/NULL 与配置校验**：`Csv::binary()` 拒绝分隔符与包围符相同的配置；空工作簿显式拒绝以免生成歧义文件；空行/全 NULL 行按行号保留，尾部空行规范化省略；`ZipSecurity::readOrNull()` 额外校验实际解压长度。
- **性能基线**：5000×20 单元格导出约 0.30s、导入约 0.42s（峰值内存约 39MB）；200 次复合公式求值约 0.07s；区域样式解析通过 `rangeBoundsCache` 避免重复正则匹配。

## 七、第二轮深度风险加固

- **公式通配符正则安全**：`Formula::wildcardMatch()` 与 `SEARCH` 逐字符转义正则元字符，仅 `*`/`?` 转为惰性量词并支持 `~*` / `~?` / `~~` 字面转义；`"a/b*"`、`"[a-z]*"`、`"(a+)+*"` 不再产生 `preg_match()` Warning、误匹配或回溯耗尽；`CHAR()` 限定 1..255，杜绝 `chr()` 越界弃用警告。
- **XML 1.0 非字符清洗**：`OfficeUtil::escapeXml()` 归一化非法 UTF-8 后剔除 U+FDD0..U+FDEF、U+FFFE/U+FFFF 与 16 个平面末两位，避免含非字符的输入生成 Word/Excel 报损坏的 OOXML。
- **CSV 编码与清洗**：AUTO 编码探测采样首行之后的非 ASCII 内容（最多 8KB / 16 行），修复纯 ASCII 表头 + GB18030 正文乱码；字段清洗 NUL 与控制字符（保留 `\t\r\n`）。
- **原子只读落盘**：`FileGuard::writeReadOnly()` 统一覆盖 Word/Excel/CSV/图片/附件/宏剥离/CLI 下载的 8 处落盘，采用独占创建、分块写入校验字节数、先降权 0444 再原子 rename，消除 TOCTOU 与部分写入；`ZipSecurity::buildSavePath()` 拒绝系统关键目录。Web 下载响应仍保持零临时文件。
- **资源与畸形输入边界**：`Macro` FAT 扇区总量 ≤1024；`Structured::format()` 仅按真实行数组长度遍历并限制列 < XFD；`Import::resolveSharedString()` 对越界/空/负索引返回 `null`；`ZipWriter` DOS 年份钳制 1980..2107；yoc 结构化上传限制列名 JSON 64KB / 深度 8、URL 前缀 512 字节。

## 八、公式链路一致性与定义名称

- **三条公式入口统一缓存值**：`formulas` 映射、`cellTypes => formula`、`formulas => true` 值转公式均由 `Export::initFormulaEngine()` 登记并由 `Formula` 计算写入 `<v>`；工作簿级 `setFormulas(true)` 可一次开启全表公式识别，单表布尔选项可覆盖。
- **公式表达式不泄漏**：生成后可用 `Import::read($file, ['include_formulas' => true])` 的 `formula_cells` 校验缓存值非空、非 `#` 错误码且不是 `=...` 原文；`verifyRoundTrip()` 对财务场景做了链式引用精确数值断言（E2=3886.3、C5=16391.5、E5=7886.3、F5≈0.4811）。
- **定义名称与日期**：`Formula::setDefinedNames()` 与 `Export::setDefinedNames()` / `<definedNames>` 导入解析打通，支持中文定义名称与跨表区域；循环定义与未知名称返回 `#NAME?`；UTF-8 标识符逐码点校验，游标单调递增；日期单元格与 ISO 日期文本按 1900 系统序列号参与算术和日期函数。
