<?php

namespace TYPO3\CMS\Core\Utility {
    if (!class_exists(GeneralUtility::class)) {
        /** Stub: a plain copy instead of an upload, and a logger that collects messages. */
        class GeneralUtility
        {
            public static function _GET($name)
            {
                return $_GET[$name] ?? null;
            }

            public static function _GP($name)
            {
                return $_POST[$name] ?? $_GET[$name] ?? null;
            }

            public static function removeXSS($value)
            {
                return $value;
            }

            public static function _POST($name)
            {
                return $_POST[$name] ?? null;
            }

            public static $log = [];

            public static function upload_copy_move($source, $destination)
            {
                return $source !== '' && @copy($source, $destination);
            }

            public static function makeInstance($class)
            {
                return new class {
                    public function getLogger($name)
                    {
                        return $this;
                    }

                    public function __call($level, $arguments)
                    {
                        GeneralUtility::$log[] = $arguments;
                    }
                };
            }
        }
    }
}

namespace TYPO3\CMS\Extbase\DomainObject {
    if (!class_exists(AbstractEntity::class)) {
        class AbstractEntity
        {
        }
    }
}

namespace EWW\Dpf\Tests\Unit\Helper {

    use EWW\Dpf\Domain\Model\File;
    use EWW\Dpf\Helper\FormDataReader;
    use PHPUnit\Framework\TestCase;
    use TYPO3\CMS\Core\Utility\GeneralUtility;

    /** PHP accepts real uploads only in a web request, so the test decides what counts as one. */
    class TestableFormDataReader extends FormDataReader
    {
        protected function isUploadedFile($path): bool
        {
            return true;
        }

        /** Reading the file list needs the TYPO3 configuration. */
        protected function getNewAndUpdatedFiles()
        {
            return [];
        }
    }

    class FormDataReaderTest extends TestCase
    {
        private $dir;

        protected function setUp(): void
        {
            GeneralUtility::$log = [];
            $this->dir = sys_get_temp_dir() . '/' . uniqid('dpf', true) . '/';
            mkdir($this->dir);
        }

        protected function tearDown(): void
        {
            array_map('unlink', glob($this->dir . '*'));
            rmdir($this->dir);
        }

        private function call($object, string $method, ...$arguments)
        {
            $reflection = new \ReflectionMethod($object, $method);
            $reflection->setAccessible(true);
            return $reflection->invoke($object, ...$arguments);
        }

        private function set($object, string $name, $value)
        {
            $property = new \ReflectionProperty($object, $name);
            $property->setAccessible(true);
            $property->setValue($object, $value);
        }

        private function reader(array $formData = [], string $class = TestableFormDataReader::class): FormDataReader
        {
            $reader = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
            $this->set($reader, 'uploadPath', $this->dir);
            $this->set($reader, 'documentTypeRepository', new class {
                public function findByUid($uid)
                {
                    return null;
                }
            });
            $reader->setFormData($formData + ['type' => '1', 'primaryFile' => null, 'secondaryFiles' => null, 'documentUid' => 0]);
            return $reader;
        }

        /** @dataProvider metadataValues */
        public function testMetadataHasOnlyCharactersThatXmlAllows($input, $expected)
        {
            $fields = $this->call($this->reader(['metadata' => ['1-2-0-3-0' => $input]]), 'getFields');
            $this->assertSame($expected, $fields[0]->getValue());
        }

        public function metadataValues(): array
        {
            return [
                'vertical tab from Word'  => ["first\x0Bsecond", 'first second'],
                'record separator'        => ["non\x1Ebreaking", 'non breaking'],
                'several in a row'        => ["a\x00\x01\x02b", 'a b'],
                'U+FFFF'                  => ["a\u{FFFF}b", 'a b'],
                'line breaks and tab'     => ["a\r\nb\tc", "a\r\nb\tc"],
                'umlauts and mathematics' => ["Größe 𝑝 ≤ 5 % „x“", "Größe 𝑝 ≤ 5 % „x“"],
                'invalid UTF-8 is not lost' => ["a\xFFb", 'a?b'],
                'empty'                   => ['', ''],
            ];
        }

        public function testFileLabelsAreCleanedToo()
        {
            $reader = $this->reader(['secFiles' => [7 => ['label' => "Full\x0Btext"]]]);
            $property = new \ReflectionProperty($reader, 'formData');
            $property->setAccessible(true);
            $this->assertSame('Full text', $property->getValue($reader)['secFiles'][7]['label']);
        }

        public function testUploadIsStored()
        {
            file_put_contents($this->dir . 'source', "%PDF-1.4\n");
            $reader = $this->reader();
            $file = $this->call($reader, 'getUploadedFile', ['tmp_name' => $this->dir . 'source', 'name' => 'a.pdf', 'label' => '', 'size' => 9, 'error' => 0], true, new File());

            $this->assertSame('application/pdf', $file->getContentType());
            $this->assertFalse($reader->uploadError());
            $this->assertSame([], GeneralUtility::$log);
        }

        public function testFailedUploadIsReportedWithItsReason()
        {
            $reader = $this->reader();
            $warnings = [];
            set_error_handler(function ($level, $message) use (&$warnings) {
                $warnings[] = $message;
                return true;
            }, E_WARNING);
            $file = $this->call($reader, 'getUploadedFile', ['tmp_name' => '', 'name' => 'big.pdf', 'label' => '', 'size' => 0, 'error' => 1], true, new File());
            restore_error_handler();

            $this->assertSame([], $warnings);
            $this->assertSame('big.pdf', $file->getTitle(), 'The name is shown to the user');
            $this->assertCount(1, GeneralUtility::$log);
            $this->assertSame(1, GeneralUtility::$log[0][1]['error']);
        }

        public function testUploadThatCouldNotBeStoredIsAnError()
        {
            // PHP reports no error, but the file is not there. The document must not be saved with a dead link.
            $reader = $this->reader();
            @$this->call($reader, 'getUploadedFile', ['tmp_name' => $this->dir . 'missing', 'name' => 'a.pdf', 'label' => '', 'size' => 9, 'error' => 0], true, new File());
            $this->assertTrue($reader->uploadError());
        }

        /** @dataProvider pathsFromTheRequest */
        public function testPathThatIsNoUploadIsNotCopied($path)
        {
            // TYPO3 also accepts "tmp_name" as a normal form field, so a visitor can send any path or URL.
            $reader = $this->reader([], FormDataReader::class);
            $this->call($reader, 'getUploadedFile', ['tmp_name' => $path, 'name' => 'a.pdf', 'label' => '', 'size' => 9, 'error' => 0], true, new File());

            $this->assertSame([], glob($this->dir . '*'));
            $this->assertTrue($reader->uploadError());
        }

        public function pathsFromTheRequest(): array
        {
            return ['server file' => [__FILE__], 'wrapper' => ['file://' . __FILE__], 'list' => [[__FILE__]], 'missing' => [null]];
        }

        public function testNewDocumentCannotReferToExistingRecords()
        {
            $this->assertSame(
                ['type' => '6', 'metadata' => ['a' => 'b'], 'primaryFile' => ['error' => 4]],
                FormDataReader::withoutExistingRecords([
                    'type' => '6', 'documentUid' => '5', 'metadata' => ['a' => 'b'], 'primaryFile' => ['error' => 4],
                    'primFile' => [7 => ['label' => 'x']], 'secFiles' => [8 => ['label' => 'x']], 'deleteFile' => [9],
                ])
            );
        }

        /** @dataProvider qucosaIds */
        public function testOnlyWellFormedQucosaIdsAreAccepted($input, $expected)
        {
            $reader = $this->reader(['metadata' => [], 'deleteFile' => null, 'validDocument' => '', 'qucosaId' => $input]);
            $this->set($reader, 'documentType', new class {
                public function __call($name, $arguments)
                {
                    return '1';
                }
            });

            $this->assertSame($expected, $reader->getDocumentForm()->getQucosaId());
        }

        public function qucosaIds(): array
        {
            return [
                'reserved id' => ['qucosa:103900', 'qucosa:103900'],
                'not reserved yet' => ['', ''],
                'missing' => [null, ''],
                'extra header' => ["qucosa:1\r\nX-On-Behalf-Of: other", ''],
                'line break at the end' => ["qucosa:1\n", ''],
                'other namespace' => ['fedora-system:1', ''],
                'other text' => ['abc', ''],
                'list' => [['qucosa:1'], ''],
            ];
        }

        public function testFrontendFormOffersOnlyActionsForNewDocuments()
        {
            $config = file_get_contents(__DIR__ . '/../../../ext_localconf.php');
            preg_match_all("/'DocumentForm'\\s*=>\\s*'([^']*)'/", $config, $matches);
            $this->assertSame(['list,new,create,cancel', 'list,new,create,cancel'], $matches[1]);
            // Only the backoffice may reserve an id in Fedora.
            $this->assertStringNotContainsString('fillOut', $config);
        }
    }
}
