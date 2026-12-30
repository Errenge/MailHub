<?php

declare(strict_types=1);

namespace App\Tests\Service\Mail\Attachment;

use App\Service\Attachment\AttachmentFilenameSanitizer;
use App\Service\Mail\Attachment\MailAttachmentValidator;
use App\Service\Mail\Exception\MailSendException;
use PHPUnit\Framework\TestCase;

final class MailAttachmentValidatorTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/mailhub-attachment-test-'.bin2hex(random_bytes(8));
        mkdir($this->directory, 0700, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->directory);
    }

    public function testAcceptsAllowlistedTextAndPngFilesAndSanitizesFilename(): void
    {
        $validator = $this->createValidator(1000, 2000);
        $textPath = $this->writeFile('note.txt', 'Hello attachment');
        $pngContents = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Y9Z0ZkAAAAASUVORK5CYII=', true);
        $pngPath = $this->writeFile('pixel.png', $pngContents);

        $text = $validator->validateFile($textPath, '../../notiz.txt');
        self::assertSame('notiz.txt', $text->fileName);
        self::assertSame('text/plain', $text->mimeType);
        self::assertSame(16, $text->size);
        self::assertSame($textPath, $text->sourcePath);

        $png = $validator->validateFile($pngPath, 'pixel.png');
        self::assertSame('image/png', $png->mimeType);
    }

    public function testRejectsDisallowedExtensionsAndMismatchedMimeTypes(): void
    {
        $validator = $this->createValidator(1000, 2000);
        $names = ['page.html', 'image.svg', 'script.js', 'shell.php', 'program.exe', 'archive.bat'];

        foreach ($names as $name) {
            $path = $this->writeFile($name, '<html><body><script>alert(1)</script></body></html>');
            self::assertMailSendError('MAIL_ATTACHMENT_TYPE_NOT_ALLOWED', static fn () => $validator->validateFile($path, $name));
        }

        $fakePdf = $this->writeFile('fake.pdf', '<html><body><script>alert(1)</script></body></html>');
        self::assertMailSendError('MAIL_ATTACHMENT_TYPE_NOT_ALLOWED', static fn () => $validator->validateFile($fakePdf, 'fake.pdf'));
    }

    public function testRejectsNonReadableInvalidFilenameAndOversizedFiles(): void
    {
        $validator = $this->createValidator(10, 20);

        self::assertMailSendError('MAIL_ATTACHMENT_NOT_READABLE', fn () => $validator->validateFile($this->directory.'/missing.txt', 'missing.txt'));

        $path = $this->writeFile('valid.txt', '12345678901');
        self::assertMailSendError('MAIL_ATTACHMENT_INVALID_NAME', static fn () => $validator->validateFile($path, '..'));
        self::assertMailSendError('MAIL_ATTACHMENT_TOO_LARGE', static fn () => $validator->validateFile($path, 'valid.txt'));
    }

    public function testAcceptsPdfZipAndOfficeFixtures(): void
    {
        $validator = $this->createValidator(100000, 200000);
        $pdfPath = $this->writeFile('doc.pdf', "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<<>>\n%%EOF\n");
        self::assertSame('application/pdf', $validator->validateFile($pdfPath, 'doc.pdf')->mimeType);

        $zipPath = $this->directory.'/archiv.zip';
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE));
        $zip->addFromString('hello.txt', 'hello');
        $zip->close();
        self::assertSame('application/zip', $validator->validateFile($zipPath, 'archiv.zip')->mimeType);

        $docxPath = $this->directory.'/brief.docx';
        $docx = new \ZipArchive();
        self::assertTrue($docx->open($docxPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE));
        $docx->addFromString('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>');
        $docx->addFromString('word/document.xml', '<?xml version="1.0"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body/></w:document>');
        $docx->close();
        $validated = $validator->validateFile($docxPath, 'brief.docx');
        self::assertSame('application/vnd.openxmlformats-officedocument.wordprocessingml.document', $validated->mimeType);

        $fakeDocxPath = $this->directory.'/fake.docx';
        $fakeDocx = new \ZipArchive();
        self::assertTrue($fakeDocx->open($fakeDocxPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE));
        $fakeDocx->addFromString('hello.txt', 'not a document');
        $fakeDocx->close();
        self::assertMailSendError('MAIL_ATTACHMENT_TYPE_NOT_ALLOWED', static fn () => $validator->validateFile($fakeDocxPath, 'fake.docx'));
    }

    public function testRejectsEmptyFiles(): void
    {
        $validator = $this->createValidator(1000, 2000);
        $emptyPath = $this->writeFile('leer.txt', '');

        self::assertMailSendError('MAIL_ATTACHMENT_EMPTY', static fn () => $validator->validateFile($emptyPath, 'leer.txt'));
    }

    public function testEnforcesTotalAttachmentSize(): void
    {
        $validator = $this->createValidator(10, 15);

        $validator->assertTotalBytes(15);
        self::assertMailSendError('MAIL_ATTACHMENT_TOTAL_TOO_LARGE', static fn () => $validator->assertTotalBytes(16));
    }

    public function testRejectsInvalidLimits(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new MailAttachmentValidator(new AttachmentFilenameSanitizer(), 0, 10);
    }

    private function createValidator(int $maxAttachmentBytes, int $maxTotalBytes): MailAttachmentValidator
    {
        return new MailAttachmentValidator(new AttachmentFilenameSanitizer(), $maxAttachmentBytes, $maxTotalBytes);
    }

    private function writeFile(string $name, string $contents): string
    {
        $path = $this->directory.'/'.bin2hex(random_bytes(4)).'-'.$name;
        file_put_contents($path, $contents);

        return $path;
    }

    private function assertMailSendError(string $expectedCode, callable $action): void
    {
        try {
            $action();
            self::fail('Expected MailSendException.');
        } catch (MailSendException $exception) {
            self::assertSame($expectedCode, $exception->getErrorCode());
        }
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
        }

        rmdir($directory);
    }
}
