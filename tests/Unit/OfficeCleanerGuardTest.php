<?php

declare(strict_types=1);

namespace zxf\Utils\Tests\Unit;

use zxf\Utils\Office\DownloadResponse;
use zxf\Utils\Office\Excel\Csv;
use zxf\Utils\Office\Excel\Excel;
use zxf\Utils\Office\Excel\Response as ExcelResponse;
use zxf\Utils\Office\Excel\Security as ExcelSecurity;
use zxf\Utils\Office\FileCleaner;
use zxf\Utils\Office\FileGuard;
use zxf\Utils\Office\OfficeUtil;
use zxf\Utils\Office\Word\Response as WordResponse;
use zxf\Utils\Office\Word\Security as WordSecurity;
use zxf\Utils\Office\Word\Word;
use zxf\Utils\Office\ZipSecurity;
use zxf\Utils\Tests\Assert;
use zxf\Utils\Tests\TestCase;

/**
 * 落盘守卫升级、自动清理与共享基础设施回归测试
 */
class OfficeCleanerGuardTest extends TestCase
{
    /** @var string 临时目录 */
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir().'/office_cleaner_'.bin2hex(random_bytes(6));
        mkdir($this->tmpDir, 0755, true);
    }

    protected function tearDown(): void
    {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->tmpDir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($this->tmpDir);
    }

    /** 所有写盘出口统一 0444 只读不可执行，且可重复覆盖 */
    public function testAllWritePathsAreReadOnlyAndRepeatable(): void
    {
        $word = Word::write($this->tmpDir.'/read_only.docx', [['type' => 'paragraph', 'text' => '第一次']]);
        Assert::same(0444, fileperms($word) & 0777, 'Word 落盘 0444');
        Word::write($word, [['type' => 'paragraph', 'text' => '第二次']]);
        Assert::same(0444, fileperms($word) & 0777, 'Word 重复导出仍 0444');
        Assert::stringContains('第二次', Word::text($word), '旧只读文件被正确替换');

        $xlsx = Excel::write($this->tmpDir.'/read_only.xlsx', ['S' => [['A']]]);
        Assert::same(0444, fileperms($xlsx) & 0777, 'Excel 落盘 0444');
        Excel::write($xlsx, ['S' => [['B']]]);
        Assert::same(0444, fileperms($xlsx) & 0777, 'Excel 重复导出仍 0444');

        $csv = $this->tmpDir.'/read_only.csv';
        Csv::write($csv, [['a']]);
        Assert::same(0444, fileperms($csv) & 0777, 'CSV 落盘 0444');
        Csv::write($csv, [['b']]);
        Assert::same(0444, fileperms($csv) & 0777, 'CSV 重复导出仍 0444');

        $cliWord = WordResponse::saveCli('binary', 'cli.docx', $this->tmpDir);
        Assert::same(0444, fileperms($cliWord) & 0777, 'Word saveCli 0444');
        $cliExcel = ExcelResponse::saveCli('binary', 'cli.xlsx', $this->tmpDir);
        Assert::same(0444, fileperms($cliExcel) & 0777, 'Excel saveCli 0444');
    }

    /** 系统目录豁免仅允许前缀匹配，禁止子串绕过；protectUploadDir 也受保护 */
    public function testSystemAllowBypassBlocked(): void
    {
        Assert::throws(\RuntimeException::class,
            fn () => FileGuard::assertSafeTarget('/etc/evil/var/www/escape.docx'),
            '系统路径内嵌 /var/www 子串不再豁免');
        Assert::throws(\RuntimeException::class,
            fn () => FileGuard::protectUploadDir('/etc/zxf_guard_dir'),
            'protectUploadDir 拒绝系统目录');
    }

    /** 软链拒绝与磁盘预算不足拒绝 */
    public function testSymlinkAndDiskBudget(): void
    {
        $target = $this->tmpDir.'/real.txt';
        $link = $this->tmpDir.'/link.txt';
        file_put_contents($target, 'x');
        symlink($target, $link);
        Assert::false(FileGuard::hardenFile($link), 'hardenFile 拒绝软链');
        Assert::throws(\RuntimeException::class,
            fn () => FileGuard::prepareTarget($link),
            'prepareTarget 拒绝写入软链');

        Assert::throws(\RuntimeException::class,
            fn () => FileGuard::assertDiskBudget($this->tmpDir, PHP_INT_MAX),
            '磁盘保留预算超出可用空间时拒绝写盘');
        FileGuard::assertDiskBudget($this->tmpDir);
        Assert::true(true, '默认预算检查不抛异常');
    }

    /** FileCleaner：TTL 清理、保留受保护文件、扩展名过滤与 dry_run */
    public function testCleanerTtlAndProtectedFiles(): void
    {
        $dir = $this->tmpDir.'/cleaner_ttl';
        mkdir($dir, 0755, true);
        $old = $dir.'/old.xlsx';
        $fresh = $dir.'/fresh.xlsx';
        $txt = $dir.'/old.txt';
        file_put_contents($old, str_repeat('A', 100));
        file_put_contents($fresh, 'F');
        file_put_contents($txt, 'T');
        touch($old, time() - 7200);
        touch($txt, time() - 7200);
        FileGuard::protectUploadDir($dir);

        $preview = FileCleaner::clean($dir, ['max_age' => 3600, 'extensions' => ['xlsx'], 'dry_run' => true]);
        Assert::same(1, $preview['deleted'], 'dry_run 统计应删除 1 个过期 xlsx');
        Assert::same(100, $preview['freed_bytes'], 'dry_run 统计释放字节数');
        Assert::true(is_file($old), 'dry_run 不实际删除');

        $result = FileCleaner::clean($dir, ['max_age' => 3600, 'extensions' => ['xlsx']]);
        Assert::same(1, $result['deleted'], '实际删除过期 xlsx');
        Assert::true(! is_file($old), '过期文件已删除');
        Assert::true(is_file($fresh), '未过期文件保留');
        Assert::true(is_file($txt), '不在扩展名白名单的文件保留');
        Assert::true(FileGuard::isProtected($dir), '.htaccess 受保护未被删除');
        Assert::true(is_file($dir.'/index.html'), 'index.html 受保护未被删除');
    }

    /** FileCleaner：文件数与体积配额清理最旧文件 */
    public function testCleanerQuota(): void
    {
        $dir = $this->tmpDir.'/cleaner_quota';
        mkdir($dir, 0755, true);
        for ($i = 0; $i < 5; $i++) {
            $file = $dir.'/f'.$i.'.docx';
            file_put_contents($file, str_repeat('X', 100));
            touch($file, time() - (5 - $i) * 60);
        }
        $result = FileCleaner::clean($dir, ['max_age' => 0, 'max_files' => 2, 'max_bytes' => 250]);
        Assert::same(3, $result['deleted'], '按数量与体积配额删除 3 个最旧文件');
        Assert::true(is_file($dir.'/f3.docx'), '较新文件保留');
        Assert::true(is_file($dir.'/f4.docx'), '最新文件保留');
        Assert::true(! is_file($dir.'/f0.docx'), '最旧文件优先淘汰');
    }

    /** FileCleaner：禁止系统目录、软链，支持 register/unregister 幂等 */
    public function testCleanerSafetyAndRegister(): void
    {
        Assert::throws(\RuntimeException::class,
            fn () => FileCleaner::clean('/etc', ['dry_run' => true]),
            '拒绝清理系统目录');
        Assert::throws(\RuntimeException::class,
            fn () => FileCleaner::register('/etc'),
            '拒绝注册系统目录自动清理');
        Assert::throws(\RuntimeException::class,
            fn () => FileCleaner::clean($this->tmpDir."/bad\0dir"),
            '拒绝含 NUL 的目录');

        $dir = $this->tmpDir.'/cleaner_register';
        mkdir($dir, 0755, true);
        $link = $this->tmpDir.'/cleaner_link';
        symlink($dir, $link);
        Assert::throws(\RuntimeException::class,
            fn () => FileCleaner::clean($link),
            '拒绝清理软链目录');

        FileCleaner::register($dir, ['max_age' => 3600]);
        FileCleaner::register($dir, ['max_age' => 3600]);
        FileCleaner::unregister();
        Assert::true(true, 'register 幂等且 unregister 正常');
        Assert::true(is_int(FileCleaner::freeSpace($dir)) || FileCleaner::freeSpace($dir) === false, 'freeSpace 返回预期类型');
    }

    /** Word/Excel 严格独立：零交叉引用且共享基类各司其职 */
    public function testIndependenceAndSharedInfrastructure(): void
    {
        $officeDir = dirname(__DIR__, 2).'/src/Office';
        foreach (['Word', 'Excel'] as $module) {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($officeDir.'/'.$module));
            foreach ($iterator as $file) {
                if (! $file->isFile() || $file->getExtension() !== 'php' || str_contains($file->getPathname(), 'test_output')) {
                    continue;
                }
                $content = (string) file_get_contents($file->getPathname());
                $opposite = $module === 'Word' ? 'Office\\\\Excel' : 'Office\\\\Word';
                Assert::same(0, preg_match_all('/'.$opposite.'/', $content),
                    $module.' 源码不引用对侧命名空间：'.$file->getFilename());
            }
        }

        Assert::true(is_subclass_of(WordResponse::class, DownloadResponse::class), 'Word 响应复用共享基类');
        Assert::true(is_subclass_of(ExcelResponse::class, DownloadResponse::class), 'Excel 响应复用共享基类');
        Assert::true(is_subclass_of(WordSecurity::class, ZipSecurity::class), 'Word 安全复用共享基类');
        Assert::true(is_subclass_of(ExcelSecurity::class, ZipSecurity::class), 'Excel 安全复用共享基类');
        Assert::same('a&amp;b', OfficeUtil::escapeXml('a&b'), '共享 XML 转义可用');
    }
}
