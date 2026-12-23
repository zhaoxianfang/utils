<?php

/**
 * 结构化二维数组解析、自定义列名、Word/Excel 高级样式与 VBA 宏静态分析回归测试。
 */

declare(strict_types=1);

namespace zxf\Utils\Tests\Unit;

use ZipArchive;
use zxf\Utils\Files\File;
use zxf\Utils\Office\Excel\Excel;
use zxf\Utils\Office\Excel\Export as ExcelExport;
use zxf\Utils\Office\Excel\Import as ExcelImport;
use zxf\Utils\Office\Excel\Macro;
use zxf\Utils\Office\Excel\Security as ExcelSecurity;
use zxf\Utils\Office\Excel\Structured;
use zxf\Utils\Office\Word\Word;
use zxf\Utils\Tests\Assert;
use zxf\Utils\Tests\TestCase;

final class ExcelStructuredAndMacroTest extends TestCase
{
    /** @var string 测试临时目录 */
    private string $tmpDir;

    /** @var string 1x1 PNG 测试图片 */
    private const PNG_BASE64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir().'/zxf_structured_test_'.bin2hex(random_bytes(4));
        mkdir($this->tmpDir, 0755, true);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tmpDir)) {
            File::safeDeleteDirectory($this->tmpDir);
        }
    }

    /**
     * 结构化解析：sheet_序号 / title / row_序号 / A1 坐标键，且图片路径回填到单元格。
     */
    public function testStructuredCoordinatesAndImagePath(): void
    {
        $file = $this->tmpDir.'/体测报告.xlsx';
        $imageDir = $this->tmpDir.'/images';
        $export = ExcelExport::make()
            ->addSheet('表1', [
                ['...的体测报告单'],
                ['序号', '姓名', '头像', '性别', '年龄', '身高', '体重', '肺活量', '综合测评结果'],
                ['1001', '张三', null, '男', '12', '156', '52', '70/ml', '合格'],
            ], ['formulas' => ['I3' => 'IF(E3>=12,"合格","不合格")']]);
        $export->addImageData('C3', base64_decode(self::PNG_BASE64, true));
        $export->addSheet('表2', [['汇总'], ['人次', 100]]);
        $export->save($file);

        $data = Excel::structured($file, [
            'image_path' => $imageDir,
            'image_namer' => static fn (string $sheet, int $row, int $col, string $letter, string $ext): string => $col.'.'.$ext,
        ]);
        Assert::same(['sheet1', 'sheet2'], array_keys($data), '工作表默认按 sheet 序号键控');
        Assert::same('表1', $data['sheet1']['title'], 'title 保留工作表名称');
        Assert::same('...的体测报告单', $data['sheet1']['rows']['row_1']['A1'], 'row_1/A1 坐标键正确');
        Assert::same('姓名', $data['sheet1']['rows']['row_2']['B2'], 'row_2/B2 坐标键正确');
        Assert::same('张三', $data['sheet1']['rows']['row_3']['B3'], 'row_3/B3 坐标键正确');
        Assert::true(str_ends_with((string) $data['sheet1']['rows']['row_3']['C3'], '/3.png'), '单元格图片保存路径回填（列号 1 起始）');
        Assert::true(is_file($imageDir.'/3.png'), '图片落盘成功');
        Assert::same('合格', $data['sheet1']['rows']['row_3']['I3'], '公式单元格输出计算值而非表达式');
        Assert::same('表2', $data['sheet2']['title'], '第二张表 title 正确');
        Assert::same(100, $data['sheet2']['rows']['row_2']['B2'], '第二张表数据正确');
    }

    /**
     * 自定义列名：按工作表顺序配置 1 起始列序号或列字母映射，配合图片 URL 前缀。
     */
    public function testStructuredCustomColumnNames(): void
    {
        $file = $this->tmpDir.'/custom.xlsx';
        $imageDir = $this->tmpDir.'/pics';
        $export = ExcelExport::make()
            ->addSheet('表1', [
                ['...的体测报告单'],
                ['序号', '姓名', '头像', '性别', '年龄', '身高', '体重', '肺活量', '综合测评结果'],
                ['1001', '张三', null, '男', '12', '156', '52', '70/ml', '合格'],
            ]);
        $export->addImageData('C3', base64_decode(self::PNG_BASE64, true));
        $export->addSheet('表2', [['项目', '数值'], ['身高', 156]]);
        $export->save($file);

        $data = Structured::fromFile($file, [
            'image_path' => $imageDir,
            'image_url_prefix' => '/uploads/office/',
            'columns' => [
                [1 => 'index', 2 => 'name', 3 => 'avatar', 4 => 'gender', 5 => 'age',
                    6 => 'height', 7 => 'body_weight', 8 => 'vital_capacity', 9 => 'result'],
                ['A' => 'item', 'B' => 'value'],
            ],
            'skip_empty_rows' => true,
        ]);
        $row3 = $data['sheet1']['rows']['row_3'];
        Assert::same('1001', $row3['index'], '自定义列名 index 生效');
        Assert::same('张三', $row3['name'], '自定义列名 name 生效');
        Assert::true(str_starts_with((string) $row3['avatar'], '/uploads/office/'), '图片路径转换为对外 URL');
        Assert::stringContains('表1_3_3.png', (string) $row3['avatar'], '图片文件名按默认规则生成');
        Assert::same('男', $row3['gender'], '自定义列名 gender 生效');
        Assert::same('52', $row3['body_weight'], '自定义列名 body_weight 生效');
        Assert::same('合格', $row3['result'], '自定义列名 result 生效');
        Assert::false(isset($row3['A3']), '使用自定义列名时不再输出坐标键');
        Assert::same('项目', $data['sheet2']['rows']['row_1']['item'], '第二张表列字母映射生效');
        Assert::same(156, $data['sheet2']['rows']['row_2']['value'], '第二张表数值正确');
    }

    /**
     * 完整复现「sheet1 / title / row_N / A1 坐标键」及「按工作表顺序的自定义列名列表」两种输出格式，
     * 并验证单元格图片落盘后路径回填到 avatar 列。
     */
    public function testStructuredSheet1FormatWithColumnListAndCellImage(): void
    {
        $file = $this->tmpDir.'/体测报告单.xlsx';
        $imageDir = $this->tmpDir.'/file_path';
        $export = ExcelExport::make()
            ->addSheet('表1', [
                ['...的体测报告单'],
                ['序号', '姓名', '头像', '性别', '年龄', '身高', '体重', '肺活量', '综合测评结果'],
                ['1001', '张三', null, '男', '12', '156', '52', '70/ml', '合格'],
            ]);
        // addImageData 作用于当前最后添加的工作表，须在新增表2之前调用
        $export->addImageData('C3', base64_decode(self::PNG_BASE64, true));
        $export->addSheet('表2', [['项目', '数值'], ['人次', 100]]);
        $export->save($file);

        // 坐标键格式：sheet1 => ['title' => '表1', 'rows' => ['row_1' => ['A1' => ...]]]
        $coordinate = Structured::fromFile($file, [
            'image_path' => $imageDir,
            'image_namer' => static fn (string $sheet, int $row, int $col, string $letter, string $ext): string => '1.'.$ext,
        ]);
        Assert::same(['sheet1', 'sheet2'], array_keys($coordinate), '默认工作表键为 sheet1 / sheet2');
        Assert::same('表1', $coordinate['sheet1']['title'], 'sheet1.title 为工作表名称');
        Assert::same('...的体测报告单', $coordinate['sheet1']['rows']['row_1']['A1'], 'row_1/A1 坐标键');
        Assert::same('序号', $coordinate['sheet1']['rows']['row_2']['A2'], 'row_2/A2 坐标键');
        Assert::same('姓名', $coordinate['sheet1']['rows']['row_2']['B2'], 'row_2/B2 坐标键');
        Assert::same('1001', $coordinate['sheet1']['rows']['row_3']['A3'], 'row_3/A3 坐标键');
        Assert::same('张三', $coordinate['sheet1']['rows']['row_3']['B3'], 'row_3/B3 坐标键');
        Assert::same($imageDir.'/1.png', $coordinate['sheet1']['rows']['row_3']['C3'], 'C3 回填单元格图片落盘路径');
        Assert::true(is_file($imageDir.'/1.png'), '单元格图片已落盘');
        Assert::same('合格', $coordinate['sheet1']['rows']['row_3']['I3'], 'I3 坐标键');

        // 自定义列名列表：外层无索引，按第 1、2… 张表顺序依次对应
        $columns = [
            [1 => 'index', 2 => 'name', 3 => 'avatar', 4 => 'gender', 5 => 'age',
                6 => 'height', 7 => 'body_weight', 8 => 'vital_capacity', 9 => 'result'],
            [1 => 'item', 2 => 'value'],
        ];
        $named = Structured::fromFile($file, [
            'image_path' => $imageDir,
            'image_namer' => static fn (string $sheet, int $row, int $col, string $letter, string $ext): string => '1.'.$ext,
            'image_url_prefix' => 'file_path',
            'columns' => $columns,
        ]);
        Assert::same(['index' => '...的体测报告单'], $named['sheet1']['rows']['row_1'], 'row_1 使用自定义列名 index');
        Assert::same([
            'index' => '序号', 'name' => '姓名', 'avatar' => '头像', 'gender' => '性别',
            'age' => '年龄', 'height' => '身高', 'body_weight' => '体重',
            'vital_capacity' => '肺活量', 'result' => '综合测评结果',
        ], $named['sheet1']['rows']['row_2'], 'row_2 列名全部替换');
        Assert::same([
            'index' => '1001', 'name' => '张三', 'avatar' => 'file_path/1.png', 'gender' => '男',
            'age' => '12', 'height' => '156', 'body_weight' => '52',
            'vital_capacity' => '70/ml', 'result' => '合格',
        ], $named['sheet1']['rows']['row_3'], 'row_3 列名替换且图片路径回填为存储地址');
        Assert::same('表2', $named['sheet2']['title'], '第二张表 title 正确');
        Assert::same(['item' => '人次', 'value' => 100], $named['sheet2']['rows']['row_2'], '第二张表列名列表生效');

        // 兼容：显式 sheet_prefix 与 sheet1 键的列名配置
        $compat = Structured::fromFile($file, [
            'sheet_prefix' => 'sheet_',
            'columns' => ['sheet1' => [1 => 'first']],
        ]);
        Assert::same(['sheet_1', 'sheet_2'], array_keys($compat), 'sheet_prefix 可恢复 sheet_ 前缀');
        Assert::same('...的体测报告单', $compat['sheet_1']['rows']['row_1']['first'], 'sheet1 键可按序号匹配列名');
    }

    /**
     * 结构化解析支持按工作表标题或 sheet_N 指定列名，以及 keep_null_cells / cell_key_mode。
     */
    public function testStructuredColumnConfigByTitleAndOptions(): void
    {
        $file = $this->tmpDir.'/opts.xlsx';
        ExcelExport::saveAs($file, ['销售' => [['甲', null, 30]]]);
        $data = Excel::structured($file, [
            'columns' => ['销售' => ['A' => 'name', 'B' => 'age', 'C' => 'score']],
            'keep_null_cells' => true,
        ]);
        Assert::same('甲', $data['sheet1']['rows']['row_1']['name'], '按工作表标题匹配列名');
        Assert::null($data['sheet1']['rows']['row_1']['age'], 'keep_null_cells 保留空单元格');
        Assert::same(30, $data['sheet1']['rows']['row_1']['score'], '第三列按列名映射');

        $coord = Excel::structured($file, [
            'columns' => ['sheet_1' => ['A' => 'name']],
            'cell_key_mode' => 'coord',
        ]);
        Assert::same('甲', $coord['sheet1']['rows']['row_1']['A1'], 'coord 模式强制坐标键');
    }

    /**
     * Word 新增中文排版控制、文字效果与多段页眉页脚（日期 / 文件名 / 本节页数）往返解析。
     */
    public function testWordLayoutStylesAndHeaderFooter(): void
    {
        $binary = Word::binary([
            ['type' => 'paragraph', 'text' => '中文排版测试', 'kinsoku' => true, 'word_wrap' => false,
                'overflow_punct' => false, 'snap_to_grid' => false, 'text_direction' => 'lrTb', 'align' => 'both'],
            ['type' => 'paragraph', 'runs' => [
                ['text' => '重点', 'emphasis' => 'dot', 'character_shading' => ['fill' => 'FFF2CC'],
                    'lang' => ['val' => 'zh-CN', 'east_asia' => 'zh-CN'], 'fit_text' => 20],
            ]],
        ], [
            'header' => [
                'align' => 'left',
                'paragraphs' => [
                    ['text' => '第一行页眉', 'align' => 'left'],
                    ['text' => '第二行页眉', 'align' => 'right', 'date' => 'Y年m月d日', 'file_name' => true],
                ],
            ],
            'footer' => ['text' => '页脚', 'page_number' => 'SECTIONPAGES'],
        ]);
        $file = $this->tmpDir.'/layout.docx';
        file_put_contents($file, $binary);
        $parsed = Word::read($file);

        Assert::same(2, count($parsed['paragraphs']), '段落数量正确');
        Assert::true($parsed['paragraphs'][0]['style']['kinsoku'], 'kinsoku 往返解析');
        Assert::false($parsed['paragraphs'][0]['style']['word_wrap'], 'word_wrap 往返解析');
        Assert::same('lrTb', $parsed['paragraphs'][0]['style']['text_direction'], 'text_direction 往返解析');
        Assert::same('FFF2CC', $parsed['paragraphs'][1]['runs'][0]['character_shading']['fill'], '字符底纹往返解析');
        Assert::same('dot', $parsed['paragraphs'][1]['runs'][0]['emphasis'], '着重号往返解析');
        Assert::same(20, $parsed['paragraphs'][1]['runs'][0]['fit_text'], 'fit_text 往返解析');
        Assert::same(1, count($parsed['headers']), '多段页眉合并为一个页眉部件');
        Assert::stringContains('第一行页眉', $parsed['headers'][0]['text'], '页眉第一段文本');
        Assert::stringContains('第二行页眉', $parsed['headers'][0]['text'], '页眉第二段文本');
        Assert::stringContains('页脚', $parsed['footers'][0]['text'], '页脚文本存在');
        Assert::stringContains('共', $parsed['footers'][0]['text'], 'SECTIONPAGES 页码域渲染');
    }

    /**
     * Excel 新增单元格 / 行 / 列样式与保护属性往返解析。
     */
    public function testExcelCellRowColumnStyles(): void
    {
        $file = $this->tmpDir.'/styles.xlsx';
        ExcelExport::make()->addSheet('样式', [
            ['标题', '说明'],
            ['上标', '保护'],
        ], [
            'styles' => ['A2' => ['vert_align' => 'superscript', 'font_outline' => true, 'font_shadow' => true,
                'quote_prefix' => true, 'fill' => 'FFF2CC', 'fill_pattern' => 'solid',
                'protection' => ['locked' => false, 'hidden' => true]]],
            'rowStyles' => ['1:1' => ['bold' => true, 'fill' => 'D9E1F2']],
            'columnStyles' => ['B:B' => ['format' => '@', 'align' => 'center']],
            'widths' => ['A' => 18, 'B' => 24],
        ])->save($file);

        $data = ExcelImport::read($file, ['include_styles' => true]);
        $styles = $data['样式']['cell_styles'];
        Assert::same('superscript', $styles['A2']['vert_align'], '上标往返解析');
        Assert::true($styles['A2']['font_outline'], '字体轮廓往返解析');
        Assert::true($styles['A2']['font_shadow'], '字体阴影往返解析');
        Assert::true($styles['A2']['quote_prefix'], 'quotePrefix 往返解析');
        Assert::false($styles['A2']['protection']['locked'], '单元格保护 locked 往返解析');
        Assert::true($styles['A2']['protection']['hidden'], '单元格保护 hidden 往返解析');
        Assert::true($styles['A1']['bold'], '行级默认样式 apply 到单元格');
        Assert::same('@', $styles['B2']['format'], '列级样式数字格式 apply 到单元格');
        Assert::same('center', $styles['B2']['align'], '列级样式对齐 apply 到单元格');
    }

    /**
     * VBA 宏静态分析：CFB 目录、MS-OVBA 解压、风险分级与 strip() 安全剥离。
     */
    public function testMacroInspectAndStrip(): void
    {
        $source = $this->tmpDir.'/macro.xlsm';
        $target = $this->tmpDir.'/clean.xlsx';
        $this->createMacroSample($source);

        // 默认安全策略仍然拒绝含宏文档
        Assert::throws(
            \zxf\Utils\Office\Excel\Exception\SecurityViolationException::class,
            static fn () => Excel::read($source),
            '默认拒绝含宏 xlsm'
        );
        Assert::same('high', ExcelSecurity::formulaRisk('=DDE("cmd","/c calc","A1")')['level'], '高危公式分级不变');

        $report = Excel::macroInfo($source, ['include_source' => true]);
        Assert::true($report['has_macro'], '识别到 VBA 宏项目');
        Assert::same('high', $report['risk_level'], 'Shell 特征判为 high');
        Assert::count(1, $report['modules'], '解析到 1 个 VBA 模块');
        Assert::stringContains('Sub Auto_Open()', $report['modules'][0]['source'], 'MS-OVBA 源码解压成功');
        Assert::stringContains('Shell', $report['indicators'][0]['keyword'], '识别出危险关键字');

        $clean = Macro::strip($source, $target);
        Assert::same($target, $clean, '剥离后写入目标路径');
        Assert::same('none', Excel::macroInfo($clean)['risk_level'], '剥离后无宏');
        $rows = Excel::read($clean);
        Assert::same(42, $rows['Sheet1']['rows'][0][0], '剥离后表格数据完整可读');
        Assert::same(0444, fileperms($clean) & 0777, '剥离输出文件为 0444 只读');
    }

    /**
     * 构造带真实 OLE2 CFB + MS-OVBA 压缩模块的最小 .xlsm 样本（仅用于只读静态分析）。
     */
    private function createMacroSample(string $path): void
    {
        $source = "Attribute VB_Name = \"Module1\"\r\nSub Auto_Open()\r\n    Shell \"cmd.exe /c calc\"\r\nEnd Sub\r\n";
        $dir = pack('vV', 0x0001, 4)."\x01\0\0\0"
            .pack('vV', 0x0019, 7).'Module1'
            .pack('vV', 0x001A, 7).'Module1'
            .pack('vV', 0x0031, 4).pack('V', 0);
        $compressed = "\x01".pack('v', 0x3000 | (strlen($source) - 3)).$source;
        $mini = str_pad($dir, 192, "\0").str_pad($compressed, 128, "\0");

        $fat = array_fill(0, 128, 0xFFFFFFFF);
        $fat[0] = $fat[1] = $fat[2] = $fat[3] = 0xFFFFFFFE;
        $miniFat = array_fill(0, 128, 0xFFFFFFFF);
        $miniFat[0] = 1;
        $miniFat[1] = 2;
        $miniFat[2] = 0xFFFFFFFE;
        $miniFat[3] = 4;
        $miniFat[4] = 0xFFFFFFFE;

        $entry = static function (string $name, int $type, int $left, int $right, int $child, int $start, int $size): string {
            $utf16 = mb_convert_encoding($name, 'UTF-16LE', 'UTF-8');
            $raw = str_repeat("\0", 128);
            $raw = substr_replace($raw, $utf16, 0, strlen($utf16));
            $raw = substr_replace($raw, pack('v', strlen($utf16) + 2), 64, 2);
            $raw[66] = chr($type);
            $raw = substr_replace($raw, pack('v', $left), 68, 2);
            $raw = substr_replace($raw, pack('v', $right), 70, 2);
            $raw = substr_replace($raw, pack('v', $child), 72, 2);
            $raw = substr_replace($raw, pack('V', $start), 116, 4);
            $raw = substr_replace($raw, pack('V', $size), 120, 4);

            return $raw;
        };
        $dirEntries = $entry('Root Entry', 5, 0xFFFF, 0xFFFF, 1, 1, 320)
            .$entry('VBA', 1, 0xFFFF, 0xFFFF, 2, 0, 0)
            .$entry('dir', 2, 0xFFFF, 3, 0xFFFF, 0, strlen($dir))
            .$entry('Module1', 2, 0xFFFF, 0xFFFF, 0xFFFF, 3, strlen($compressed));

        $header = str_repeat("\0", 512);
        $header = substr_replace($header, "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1", 0, 8);
        $header = substr_replace($header, pack('v', 0x003E), 24, 2);
        $header = substr_replace($header, pack('v', 0x0003), 26, 2);
        $header = substr_replace($header, pack('v', 0xFFFE), 28, 2);
        $header = substr_replace($header, pack('v', 9), 30, 2);
        $header = substr_replace($header, pack('v', 6), 32, 2);
        $header = substr_replace($header, pack('V', 1), 44, 4);
        $header = substr_replace($header, pack('V', 2), 48, 4);
        $header = substr_replace($header, pack('V', 4096), 56, 4);
        $header = substr_replace($header, pack('V', 3), 60, 4);
        $header = substr_replace($header, pack('V', 1), 64, 4);
        $header = substr_replace($header, pack('V', 0xFFFFFFFE), 68, 4);
        $header = substr_replace($header, pack('V', 0), 72, 4);
        $header = substr_replace($header, pack('V', 0), 76, 4);
        $header = substr_replace($header, pack('V', 1), 80, 4);
        $header = substr_replace($header, pack('V', 2), 84, 4);
        $header = substr_replace($header, pack('V', 3), 88, 4);
        $cfb = $header.pack('V*', ...$fat).str_pad($mini, 512, "\0").$dirEntries.pack('V*', ...$miniFat);

        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.ms-excel.sheet.macroEnabled.main+xml"/>'
            .'<Override PartName="/xl/vbaProject.bin" ContentType="application/vnd.ms-office.vbaProject"/></Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .'<sheets><sheet name="Sheet1" sheetId="1" r:id="rId1"/></sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            .'<Relationship Id="rId2" Type="http://schemas.microsoft.com/office/2006/relationships/vbaProject" Target="vbaProject.bin"/></Relationships>');
        $zip->addFromString('xl/worksheets/sheet1.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<sheetData><row r="1"><c r="A1"><v>42</v></c></row></sheetData></worksheet>');
        $zip->addFromString('xl/vbaProject.bin', $cfb);
        $zip->close();
    }
}
