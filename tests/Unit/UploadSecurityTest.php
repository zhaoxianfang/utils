<?php

declare(strict_types=1);

namespace zxf\Utils\Tests\Unit;

use InvalidArgumentException;
use ReflectionMethod;
use RuntimeException;
use ZipArchive;
use zxf\Utils\Array\DataArray;
use zxf\Utils\Convert\Number;
use zxf\Utils\Env\Env;
use zxf\Utils\Files\Archive;
use zxf\Utils\Files\File;
use zxf\Utils\Http\Curl;
use zxf\Utils\Security\UploadGuard;
use zxf\Utils\Tests\Assert;
use zxf\Utils\Tests\TestCase;

/**
 * 上传与文件处理安全 + PHP 8.6 兼容边界测试
 */
class UploadSecurityTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/zxf_security_test_' . bin2hex(random_bytes(4));
        mkdir($this->tmpDir, 0755, true);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tmpDir)) {
            File::safeDeleteDirectory($this->tmpDir);
        }
    }

    public function testSanitizeFilenameRejectsDangerousNames(): void
    {
        Assert::same('avatar.png', UploadGuard::sanitizeFilename('../../avatar.png'));
        Assert::same('a.txt', UploadGuard::sanitizeFilename('C:\\fakepath\\a.txt'));

        foreach (['a.php', 'a.jpg.php', 'a.php.jpg', 'a.pHtml', '.htaccess', 'CON.txt', 'a.svg', 'x.php5'] as $name) {
            Assert::throws(RuntimeException::class, static fn () => UploadGuard::sanitizeFilename($name), $name);
        }
        Assert::throws(RuntimeException::class, static fn () => UploadGuard::sanitizeFilename("a\0b.png"));
        Assert::true(UploadGuard::isDangerousExtension('x.tar.gz.php'));
        Assert::false(UploadGuard::isDangerousExtension('photo.jpeg'));
    }

    public function testAssertSafePathBlocksTraversal(): void
    {
        $base = $this->tmpDir . '/uploads';
        mkdir($base, 0755, true);

        Assert::same(
            realpath($base) . DIRECTORY_SEPARATOR . 'ok.txt',
            UploadGuard::assertSafePath($base . '/../uploads/ok.txt', $base)
        );
        Assert::throws(RuntimeException::class, static fn () => UploadGuard::assertSafePath($base . '/../escape.txt', $base));
        Assert::throws(RuntimeException::class, static fn () => UploadGuard::assertSafePath($base . "/bad\0.txt", $base));
    }

    public function testAssertSafeContentDetectsLatePayload(): void
    {
        $payload = str_repeat('A', 300_000) . '<?php system($_GET[0]);';
        Assert::throws(RuntimeException::class, static fn () => UploadGuard::assertSafeContent($payload, 'text/plain'));
        Assert::throws(RuntimeException::class, static fn () => UploadGuard::assertSafeContent('<script>alert(1)</script>', 'text/plain'));
        Assert::doesNotThrow(static fn () => UploadGuard::assertSafeContent('plain text content', 'text/plain'));

        // 流式扫描（含跨 64KB 分块边界的特征）
        $path = $this->tmpDir . '/late.bin';
        file_put_contents($path, str_repeat('A', 65536 - 5) . '<?php echo 1;');
        Assert::throws(RuntimeException::class, static fn () => UploadGuard::assertSafeFile($path, 'application/octet-stream'));
    }

    public function testValidateRejectsForgedUploadArray(): void
    {
        // CLI 下无法产生 is_uploaded_file() 为真的临时文件，
        // 因此任何手工伪造的 $_FILES 都必须被拒绝（防任意本地文件读取）
        $localFile = $this->tmpDir . '/secret.txt';
        file_put_contents($localFile, 'secret');

        $forged = [
            'name' => 'avatar.png',
            'type' => 'image/png',
            'tmp_name' => $localFile,
            'error' => UPLOAD_ERR_OK,
            'size' => filesize($localFile),
        ];
        $e = Assert::throws(RuntimeException::class, static fn () => UploadGuard::validate($forged));
        Assert::stringContains('HTTP POST', $e->getMessage());
        $outDir = $this->tmpDir . '/out';
        Assert::throws(RuntimeException::class, static fn () => File::uploadFile($forged, $outDir));
    }

    public function testExtractZipBlocksDangerousExtensionAndZipSlip(): void
    {
        $zipPath = $this->tmpDir . '/evil.zip';
        $zip = new ZipArchive();
        Assert::true($zip->open($zipPath, ZipArchive::CREATE) === true);
        $zip->addFromString('shell.php', '<?php echo 1;');
        $zip->close();
        Assert::throws(RuntimeException::class, fn () => File::extractZip($zipPath, $this->tmpDir . '/out1'));
        Assert::throws(RuntimeException::class, fn () => Archive::decompress($zipPath, $this->tmpDir . '/out2'));

        $slipPath = $this->tmpDir . '/slip.zip';
        $zip = new ZipArchive();
        Assert::true($zip->open($slipPath, ZipArchive::CREATE) === true);
        $zip->addFromString('../../escaped.txt', 'x');
        $zip->close();
        Assert::throws(RuntimeException::class, fn () => File::extractZip($slipPath, $this->tmpDir . '/out3'));
        Assert::throws(RuntimeException::class, fn () => Archive::decompress($slipPath, $this->tmpDir . '/out4'));

        // 安全压缩包可正常解压
        $okPath = $this->tmpDir . '/ok.zip';
        $zip = new ZipArchive();
        Assert::true($zip->open($okPath, ZipArchive::CREATE) === true);
        $zip->addFromString('data/info.txt', 'hello');
        $zip->close();
        Assert::true(File::extractZip($okPath, $this->tmpDir . '/out5'));
        Assert::same('hello', File::readFile($this->tmpDir . '/out5/data/info.txt'));
    }

    public function testArchiveRejectsUnsafeLocalName(): void
    {
        $archive = Archive::open($this->tmpDir . '/test.zip');
        Assert::throws(RuntimeException::class, static fn () => $archive->addString('../evil.txt', 'x'));
        Assert::throws(RuntimeException::class, static fn () => $archive->addString('/etc/passwd', 'x'));
        Assert::throws(RuntimeException::class, static fn () => $archive->addString("bad\0name.txt", 'x'));
        $archive->close();
    }

    public function testSafeWriteAndCreateFilePermissionsAndGuards(): void
    {
        $target = $this->tmpDir . '/nested/safe.txt';
        Assert::true(File::safeWrite($target, 'content'));
        Assert::same('content', File::readFile($target));
        Assert::same(0644, fileperms($target) & 0777);
        // 无残留 .tmp
        Assert::same([], glob($this->tmpDir . '/nested/*.tmp') ?: []);

        $badNul = $this->tmpDir . "/bad\0.txt";
        Assert::throws(RuntimeException::class, static fn () => File::createFile($badNul, 'x'));
        Assert::throws(RuntimeException::class, static fn () => File::safeWrite($badNul, 'x'));

        // 禁止通过符号链接写入
        $outside = $this->tmpDir . '/outside.txt';
        file_put_contents($outside, 'original');
        $link = $this->tmpDir . '/link.txt';
        symlink($outside, $link);
        Assert::throws(RuntimeException::class, static fn () => File::createFile($link, 'hacked'));
        Assert::throws(RuntimeException::class, static fn () => File::safeWrite($link, 'hacked'));
        Assert::same('original', file_get_contents($outside));
    }

    public function testDeleteRootGuard(): void
    {
        Assert::throws(RuntimeException::class, static fn () => File::delete('/'));
        Assert::throws(RuntimeException::class, static fn () => File::emptyDirectory('/'));
    }

    public function testCurlSetParamsEncodingModes(): void
    {
        $prop = new ReflectionMethod(Curl::class, 'setParams');
        $curl = new Curl();

        // string 模式：http_build_query
        $curl->setParams(['a' => 1, 'b' => '中文'], 'string');
        $httpParams = $this->readCurlHttpParams($curl);
        Assert::same('a=1&b=%E4%B8%AD%E6%96%87', $httpParams);

        // string 模式遇到对象不得触发 PHP 8.6 弃用
        $obj = new \stdClass();
        $obj->name = 'alice';
        $curl->setParams(['user' => $obj], 'string');
        Assert::same('user%5Bname%5D=alice', $this->readCurlHttpParams($curl));

        // json 模式
        $curl->setParams(['msg' => '中文'], 'json');
        Assert::same('{"msg":"中文"}', $this->readCurlHttpParams($curl));

        // array 模式保留对象/CURLFile
        $curl->setParams(['file' => new \CURLFile(__FILE__)], 'array');
        $params = $this->readCurlHttpParams($curl);
        Assert::true(is_array($params) && $params['file'] instanceof \CURLFile);
        unset($prop);
    }

    private function readCurlHttpParams(Curl $curl): mixed
    {
        $ref = new \ReflectionProperty(Curl::class, 'httpParams');

        return $ref->getValue($curl);
    }

    public function testPhp86ValueErrorGuards(): void
    {
        // parse_str NUL → InvalidArgumentException
        Assert::throws(InvalidArgumentException::class, static fn () => DataArray::fromQueryString("a=1\0b=2"));
        Assert::same('default', u_env("BAD\0KEY", 'default'));
        Assert::same('default', Env::get("BAD\0KEY", 'default'));
        Assert::throws(InvalidArgumentException::class, static fn () => Env::set("BAD\0KEY", 'x'));

        // number_format decimals 越界钳制（不抛 ValueError）
        Assert::stringContains('1.23', Number::currency(1.234, 999999));

        // SORT_LOCALE_STRING 自动降级为二进制安全排序（PHP 8.6 弃用）
        $da = new DataArray(['b' => 2, 'a' => 1]);
        Assert::doesNotThrow(static fn () => $da->sort(SORT_LOCALE_STRING));
        Assert::same(['a' => 1, 'b' => 2], $da->toArray());

        // array_filter 非法 mode 提前拒绝
        Assert::throws(InvalidArgumentException::class, static fn () => $da->filter(null, 999));
    }
}
