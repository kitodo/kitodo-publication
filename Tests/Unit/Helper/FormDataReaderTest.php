<?php
namespace EWW\Dpf\Tests\Unit\Helper;

use EWW\Dpf\Domain\Model\File;
use EWW\Dpf\Helper\FormDataReader;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;

class FormDataReaderTest extends TestCase
{
    /** @var string */
    private $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/' . uniqid('dpf', true) . '/';
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir . '*'));
        rmdir($this->dir);
        parent::tearDown();
    }

    private function reader(array $formData = []): FormDataReader
    {
        $reader = (new ReflectionClass(FormDataReader::class))->newInstanceWithoutConstructor();
        $documentTypes = new class {
            public function findByUid($uid)
            {
                return null;
            }
        };
        foreach (['uploadPath' => $this->dir, 'documentTypeRepository' => $documentTypes] as $name => $value) {
            $property = new ReflectionProperty(FormDataReader::class, $name);
            $property->setAccessible(true);
            $property->setValue($reader, $value);
        }
        $reader->setFormData($formData + ['type' => '1']);
        return $reader;
    }

    private function call(FormDataReader $reader, string $name, ...$arguments)
    {
        $method = new ReflectionMethod(FormDataReader::class, $name);
        $method->setAccessible(true);
        return $method->invoke($reader, ...$arguments);
    }

    /** @dataProvider metadataValues */
    public function testMetadataHasOnlyCharactersThatXmlAllows(string $input, string $expected): void
    {
        $fields = $this->call($this->reader(['metadata' => ['1-2-0-3-0' => $input]]), 'getFields');

        $this->assertSame($expected, $fields[0]->getValue());
    }

    public function metadataValues(): array
    {
        return [
            'vertical tab from Word' => ["first\x0Bsecond", 'first second'],
            'several in a row' => ["a\x00\x01\x02b", 'a b'],
            'line breaks and tab' => ["a\r\nb\tc", "a\r\nb\tc"],
            'umlauts and mathematics' => ["Größe 𝑝 ≤ 5 % „x“", "Größe 𝑝 ≤ 5 % „x“"],
            'invalid UTF-8 is not lost' => ["a\xFFb", 'a?b'],
            'empty' => ['', ''],
        ];
    }

    /** @dataProvider pathsFromTheRequest */
    public function testPathThatIsNoUploadIsNotCopied($path): void
    {
        // TYPO3 also accepts "tmp_name" as a normal form field, so the path can be anything.
        $reader = $this->reader();
        $this->call($reader, 'getUploadedFile', ['tmp_name' => $path, 'name' => 'a.pdf', 'error' => 0], true, new File());

        $this->assertSame([], glob($this->dir . '*'));
        $this->assertSame(['a.pdf'], $reader->uploadErrors());
    }

    public function pathsFromTheRequest(): array
    {
        return ['server file' => [__FILE__], 'wrapper' => ['file://' . __FILE__], 'list' => [[__FILE__]], 'missing' => [null]];
    }

    public function testInternalAddressIsReportedAsAnError(): void
    {
        $reader = $this->reader();
        $this->call($reader, 'getUrlFile', 'http://127.0.0.1/secret.pdf', true, new File());

        $this->assertSame(['http://127.0.0.1/secret.pdf'], $reader->uploadErrors());
    }
}
