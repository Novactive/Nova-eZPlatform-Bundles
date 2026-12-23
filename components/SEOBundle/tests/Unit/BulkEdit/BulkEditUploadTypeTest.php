<?php

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Tests\Unit\BulkEdit;

use Novactive\Bundle\eZSEOBundle\Form\Type\BulkEditUploadType;
use Novactive\Bundle\eZSEOBundle\Tests\Support\BulkEditSettingsTrait;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Form\Extension\HttpFoundation\HttpFoundationExtension;
use Symfony\Component\Form\Extension\Validator\ValidatorExtension;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\Forms;
use Symfony\Component\Form\PreloadedExtension;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Validator\Validation;
use Symfony\Contracts\Translation\TranslatorInterface;
use ZipArchive;

class BulkEditUploadTypeTest extends TestCase
{
    use BulkEditSettingsTrait;

    private array $tmp = [];

    protected function tearDown(): void
    {
        foreach ($this->tmp as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }

    private function form(string $maxSize = '10M'): FormInterface
    {
        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnArgument(0);

        $factory = Forms::createFormFactoryBuilder()
            ->addExtension(
                new PreloadedExtension(
                    [new BulkEditUploadType($this->settings(['max_file_size' => $maxSize]), $translator)],
                    []
                )
            )
            ->addExtension(new HttpFoundationExtension())
            ->addExtension(new ValidatorExtension(Validation::createValidator()))
            ->getFormFactory();

        return $factory->create(BulkEditUploadType::class);
    }

    private function upload(string $name, string $content, string $mime): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'bulk');
        file_put_contents($path, $content);
        $this->tmp[] = $path;

        return new UploadedFile($path, $name, $mime, null, true);
    }

    private function xlsxContent(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'zip');
        $this->tmp[] = $path;
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml', '<Types/>');
        $zip->close();

        return (string) file_get_contents($path);
    }

    public function testValidXlsx(): void
    {
        $form = $this->form();
        $form->submit(['file' => $this->upload('a.xlsx', $this->xlsxContent(), 'application/zip')]);
        self::assertTrue($form->isValid(), (string) $form->getErrors(true));
    }

    public function testUppercaseExtensionAccepted(): void
    {
        $form = $this->form();
        $form->submit(['file' => $this->upload('A.XLSX', $this->xlsxContent(), 'application/zip')]);
        self::assertTrue($form->isValid());
    }

    public function testWrongExtensionRejected(): void
    {
        $form = $this->form();
        $form->submit(['file' => $this->upload('a.csv', $this->xlsxContent(), 'application/zip')]);
        self::assertFalse($form->isValid());
        self::assertSame('bulk_edit.error.not_readable_xlsx', $form->get('file')->getErrors()[0]->getMessage());
    }

    public function testWrongMimeRejected(): void
    {
        $form = $this->form();
        $form->submit(['file' => $this->upload('a.xlsx', 'just text', 'text/plain')]);
        self::assertFalse($form->isValid());
    }

    public function testMissingFileRejected(): void
    {
        $form = $this->form();
        $form->submit(['file' => null]);
        self::assertFalse($form->isValid());
    }

    public function testTooLargeRejected(): void
    {
        $form = $this->form('1k');
        $form->submit(['file' => $this->upload('a.xlsx', str_repeat('x', 5000), 'application/zip')]);
        self::assertFalse($form->isValid());
    }
}
