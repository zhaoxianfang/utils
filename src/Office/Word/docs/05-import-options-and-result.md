# 导入选项与返回结构（Word）

## 一、导入 `$options` 全枚举

| 参数键 | 类型 | 默认值 | 含义与取值说明 |
|---|---|---|---|
| `images` | `bool` | `false` | 是否提取图片清单 |
| `binary` | `bool` | `false` | 是否在图片清单中携带二进制 data 字段 |
| `save_images` | `string|null` | `null` | 图片落盘目录；设置后按 0444 只读保存 |
| `save_image_name` | `callable|null` | `null` | 自定义落盘文件名回调 function($mediaPath,$index,$info):string |
| `include_hidden` | `bool` | `false` | 是否解析隐藏文本（w:vanish） |
| `comments` | `bool` | `false` | 是否提取批注（段落 comments 键 + 顶层 comments） |
| `attachments` | `bool` | `false` | 是否 opt-in 解析嵌入附件（默认安全策略拒绝 embeddings） |
| `attachment_binary` | `bool` | `false` | 是否在附件清单中返回 binary 字段 |
| `save_attachments` | `string|null` | `null` | 附件落盘目录；设置后按 0444 只读保存 |
| `max_chars` | `int` | `0` | 全文字符上限，0 表示不限；超限抛 LimitExceededException |
| `security` | `Security|array|null` | `null` | 自定义安全校验器实例或 Security 构造选项 |

## 二、安全选项（与导入选项合并传入）

| 参数键 | 类型 | 默认值 | 含义与取值说明 |
|---|---|---|---|
| `max_source_size` | `int` | `104857600 (100MB)` | 源文件最大字节数，超限抛 LimitExceededException |
| `max_uncompressed_size` | `int` | `524288000 (500MB)` | 压缩包解压后总字节上限，防 ZIP 炸弹 |
| `max_compression_ratio` | `int` | `200` | 单条目压缩比上限（解压体积≥1MB 时才检查） |
| `max_entries` | `int` | `10000` | 压缩包最大条目数 |
| `max_xml_size` | `int` | `52428800 (50MB)` | 单个 XML 部件最大字节数 |
| `max_image_size` | `int` | `20971520 (20MB)` | 单张图片最大字节数 |
| `max_images` | `int` | `500` | 最多读取图片数量（按包内路径去重） |
| `reject_macros` | `bool` | `true` | 是否拒绝含 vbaProject.bin 的宏文档 |
| `reject_embedded` | `bool` | `true` | 是否拒绝嵌入对象（word/embeddings 或 xl/embeddings） |
| `reject_dde_fields` | `bool` | `true` | 是否拒绝 DDE/DDEAUTO/INCLUDETEXT/IMPORT/FILTERXML 危险域指令 |

## 三、`Import::parse()` 返回结构全字段

| 顶层键 | 类型 | 含义 |
|---|---|---|
| `title` | string | 核心属性标题 |
| `subject` / `author` / `keywords` / `description` / `category` / `creator` / `last_modified_by` | string | 文档核心属性 |
| `text` | string | 全文纯文本（含表格文本） |
| `paragraphs` | array | 段落列表，每项含 `text`、`style`、`align`、`outline_level`、`comments` 等 |
| `tables` | array | 表格列表，每项含 `rows`、`header`、`widths`、`style` |
| `headers` / `footers` | array | 页眉/页脚列表，含 `text`、`type`、`images`、`hyperlinks` |
| `page` | array | 主节页面设置：`size`、`orientation`、`margins`、`columns`、`number_format`、`start_page` |
| `page_sections` | array | 全部分节设置（按文档顺序） |
| `images` | array | 图片清单（详见下表） |
| `attachments` | array | 附件清单（仅 `attachments=true` 时） |
| `comments` | array | 批注清单（仅 `comments=true` 时） |
| `hyperlinks` | array | 超链接清单：`url`、`text`、`anchor` |
| `bookmarks` | array | 书签清单 |
| `watermark` | array\|null | 识别到的 VML 文字水印信息 |
| `vendor` | string | 厂商识别：`microsoft` / `wps` / `unknown` |
| `stats` | array | 统计：`paragraphs`、`tables`、`images`、`chars`、`size`（真实字节数） |

### 图片清单项 `images[]`

| 字段 | 类型 | 含义 |
|---|---|---|
| `part` | string | 包内路径，如 `word/media/image1.png` |
| `extension` / `mime` | string | 经 magic 校验的真实格式与 MIME |
| `size` | int | 字节数 |
| `width` / `height` | int | 显示尺寸（EMU 或像素，视源部件） |
| `data` | string | 二进制（仅 `binary=true` 时） |
| `path` | string | 落盘路径（仅 `save_images` 时，0444 只读） |
| `filename` | string | 落盘文件名 |

### 附件清单项 `attachments[]`（opt-in）

| 字段 | 类型 | 含义 |
|---|---|---|
| `name` | string | 附件显示名（从 VML o:title 或文件名提取） |
| `prog_id` | string | OLE ProgID（默认 `Package`） |
| `part` | string | 包内路径 `word/embeddings/...` |
| `size` | int | 字节数 |
| `binary` | string | 二进制（仅 `attachment_binary=true` 时） |
| `saved_path` | string | 落盘路径（仅 `save_attachments` 时，0444 只读） |

## 四、代码文件过滤说明

上传入口应先用 `Detector::isCodeFile($path)` 排除 `.php/.js/.py/.sh` 等代码文件，再以 `Detector::detect($path)` 做结构级判定（核验 `word/document.xml` 主部件），双闸门确保代码文件绝不进入 OOXML 解析链。

## 五、进阶排版与文字样式解析字段

`Word\Import::read()` 在 `paragraphs[i].style` 与 `paragraphs[i].runs[j]` 中完整还原新增样式，便于样式审计或往返比对：

- 段落样式：`kinsoku`、`word_wrap`、`overflow_punct`、`top_line_punct`、`auto_space_de`、`auto_space_dn`、`bidi`、`adjust_right_ind`、`snap_to_grid`、`text_direction`、`suppress_line_numbers`。
- 文字样式：`outline`、`imprint`、`no_proof`、`snap_to_grid`、`web_hidden`、`effect`、`character_borders`、`character_shading`、`fit_text`、`cs`、`emphasis`、`lang`、`east_asian_layout`。
- 页眉页脚：`headers[]` / `footers[]` 保留 `part`、`type`、`text`、`runs`、`images`、`links`；多段落页眉的内容按段落顺序拼接在 `text` 中。
