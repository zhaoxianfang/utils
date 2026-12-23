# 安全与性能（Word）

## 一、防注入

| 攻击面 | 防御措施 |
|---|---|
| XML 注入 | 所有文本经 `OfficeUtil::escapeXml()` 转义，剔除 XML 1.0 非法控制字符与孤立代理项 |
| XXE / Billion Laughs | `Security::parseXml()` 显式拒绝 `<!DOCTYPE` / `<!ENTITY`，仅用 `LIBXML_NONET \| LIBXML_NOBLANKS`，绝不使用 `NOENT`/`DTDLOAD` |
| DDE 命令执行 | `Security::scanFieldDirectives()` 拼接拆分 run 后按词边界检测 `DDE`/`DDEAUTO`/`INCLUDETEXT`/`IMPORT`/`FILTERXML`，默认拒绝（可 `reject_dde_fields=false` 放行可信来源） |
| 路径穿越 | ZIP 条目名拒绝绝对路径、`..`、`\\`、重复条目（大小写不敏感）、NUL 字节；导出路径经 `realpath()` 归一 |
| 文件名注入 | `OfficeUtil::sanitizeFileName()` + `Security::safeFileName()` 清洗并禁止脚本扩展名；HTTP 响应头剥离 CR/LF 与引号 |

## 二、防伪装

- `Detector::isCodeFile()` 预筛代码/脚本文件；
- `Detector::detect()` 零解压扫描 ZIP 中央目录，核验 `word/document.xml` 与 `[Content_Types].xml`，
  中央目录被篡改时回退 `ZipArchive` 只读条目名清单；识别 `vbaProject.bin` 宏与加密包；
- `Word::isWord()` / `Word::canRead()` 用于上传前置判定；宏文档需显式传 `allow_macros=true` 才视为可读。

## 三、落盘文件只可读不可执行

`FileGuard` 为所有写盘出口（Export::save、Response::saveCli、Import 图片/附件落盘）统一执行：

1. `assertSafeTarget()`：拒绝 `/etc`、`/usr`、`/bin`、`/System`、`C:\\Windows` 等系统目录（macOS `/private/etc` 变体亦覆盖），仅允许以网站数据目录为**前缀**的豁免，防子串绕过；
2. `assertDiskBudget()`：检查磁盘可用余量（默认保留 1MB）与目录可写性，防磁盘打满；
3. `prepareTarget()`：拒绝软链目标并移除旧的只读文件，保证重复导出安全可用；
4. `hardenFile()`：`chmod 0444` —— 所有角色只读，无任何写位与执行位；
5. `protectUploadDir()`：生成幂等 `.htaccess`（`php_flag engine off`、脚本后缀 `Require all denied`、`SetHandler none`、文档强制 `attachment` + `nosniff`）与 `index.html`，并返回 nginx 等效片段。

## 四、防内存泄漏与文件打满

| 机制 | 说明 |
|---|---|
| ZIP 炸弹防护 | `max_source_size` 100MB、`max_uncompressed_size` 500MB、`max_compression_ratio` 200:1（解压≥1MB 才检查）、`max_entries` 10000 |
| XML 限流 | `max_xml_size` 50MB，`max_chars` 控制全文字符数 |
| 图片限流 | `max_images` 500、`max_image_size` 20MB、magic 白名单仅 PNG/JPEG/GIF/BMP/WebP |
| 导出限额 | `max_blocks` 20000、`max_images` 200、`max_bytes` 100MB、附件 ≤20MB（SHA-256 去重） |
| 自动清理 | `FileCleaner::register()` 在 shutdown 时按 TTL/数量/体积清理最旧文件；不递归、不删软链、不删 `.htaccess`/`index.html`、不碰系统目录 |
| 零临时文件写出 | `Export::binary()` 与图片尺寸探测均纯内存完成，Web 下载不写临时文件、无需 `ext-zip`，从根源消除并发覆盖、残留垃圾与跨请求文件竞争 |
| 资源释放 | `ZipWriter` 归档完成后及时释放大二进制变量；仅 `save()` / `saveCli()` 真正写盘并统一 0444 只读 |

## 五、嵌入附件 opt-in 策略

默认 `reject_embedded=true`：任何含 `word/embeddings/*` 的文档在 `Security` 层直接拒绝。
仅在完全可信来源下显式传 `attachments=true`（并配合 `attachment_binary` / `save_attachments`）
才做**只读**解析；落盘强制 0444，且文件名禁止脚本扩展名。

## 六、边界与健壮性加固

- **危险域混淆绕过防护**：`Word\Security::scanFieldDirectives()` 先解码 XML 数字/命名实体，再折叠空白与控制字符，随后按词边界检测 `DDEAUTO` / `DDE` / `INCLUDETEXT` / `IMPORT` / `FILTERXML`，阻断 `DDE&#x9;AUTO`、`&#68;DEAUTO` 等绕过手法。
- **日期域与文件头健壮性**：`Export::wordDateFormat()` 将 PHP 双引号字面量映射为 Word 域内单引号字面量，避免提前闭合 `\@` 开关；`OfficeUtil::imageSize()` 纯内存解析图片尺寸并做截断输入校验，拒绝零尺寸与非法 magic。
- **空数据与 NULL 容错**：空段落、空表格、NULL 样式与非法颜色/字号均安全降级，不产生非法 XML；页眉页脚 `paragraphs` 多段落自动处理分隔线。
- **性能基线**：2000 段文档导出约 0.013s、导入约 0.016s（峰值内存约 8MB）；纯内存 `ZipWriter` 打包零临时文件。

## 七、第二轮深度风险加固

- **危险域拆分绕过防护**：`Word\Security::scanFieldDirectives()` 对同一域内相邻 `w:instrText` 按 Word 原语义直接拼接（不留空格），阻断 `"DD" + "EAUTO"` 这类拆分为 `DDEAUTO` 的绕过手法。
- **XML 1.0 非字符清洗**：`OfficeUtil::escapeXml()` 归一化非法 UTF-8 后剔除 U+FDD0..U+FDEF、U+FFFE/U+FFFF 与 16 个平面末两位，保证生成的 XML 始终良构、Word 可正常打开。
- **原子只读落盘与资源释放**：`FileGuard::writeReadOnly()` 统一用于文档保存、图片/附件落盘与 CLI 下载，先降权 0444 再原子 rename，消除 TOCTOU 与部分写入；`Import::__destruct()` 兜底关闭 ZipArchive 句柄。
- **日期域与文件头健壮性**：`ZipWriter` 将 DOS 时间戳年份钳制在 1980..2107，避免超出可表示范围导致压缩包损坏。
