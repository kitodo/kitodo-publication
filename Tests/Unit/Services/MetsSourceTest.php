<?php

namespace EWW\Dpf\Tests\Unit\Services;

use EWW\Dpf\Security\PreviewToken;
use EWW\Dpf\Services\MetsSource;
use PHPUnit\Framework\TestCase;

/** Records what is read from Fedora instead of reading it. */
class TestableMetsSource extends MetsSource
{
    public $state = 'A';
    public $read = [];

    public function redis()
    {
        return null;
    }

    protected function read(string $url)
    {
        $this->read[] = $url;
        if (strpos($url, 'getMETSDissemination') !== false) {
            return '<mets/>';
        }
        return '<objectProfile><objState>' . $this->state . '</objState></objectProfile>';
    }

    public function preview(string $uid)
    {
        return '<preview' . $uid . '/>';
    }
}

class MetsSourceTest extends TestCase
{
    private $confVars;

    protected function setUp(): void
    {
        $this->confVars = $GLOBALS['TYPO3_CONF_VARS'] ?? null;
        $GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey'] = 'test-key';
    }

    protected function tearDown(): void
    {
        $GLOBALS['TYPO3_CONF_VARS'] = $this->confVars;
    }

    private function source(): TestableMetsSource
    {
        return new TestableMetsSource('fedora.invalid', [], null);
    }

    /** @dataProvider documentAddresses The forms come from the access logs. */
    public function testReadsTheDocumentFromFedora(string $address)
    {
        $source = $this->source();
        $this->assertSame('<mets/>', $source->forAddress($address));
        $this->assertSame([
            'http://fedora.invalid/fedora/objects/qucosa:123?format=XML',
            'http://fedora.invalid/fedora/objects/qucosa:123/methods/qucosa:SDef/getMETSDissemination?supplement=yes',
        ], $source->read);
    }

    public function documentAddresses(): array
    {
        return [
            ['https://slub.qucosa.de/api/qucosa:123/mets'],
            ['https://slub.qucosa.de/api/qucosa:123/mets/'],
            ['https://slub.qucosa.de/api/qucosa:123/mets//'],
            ['http://slub.qucosa.de/api/qucosa%3A123/mets/'],
            ['http://slub.qucosa.de/api/qucosa%3a123/mets/'],
            ['https:/ul.qucosa.de/api/qucosa:123/mets'],
            ['https://slub.qucosa.de/en/api/qucosa:123/mets//?L=1'],
            ['https://musiconn.qucosa.de/api/qucosa:123/mets/?L=1/?L=1&cHash=ab'],
            ['https://slub.qucosa.de/api/qucosa:123/mets?L=0'],
            ['https://slub.qucosa.de/index.php?id=24&tx_dpf[qid]=qucosa:123&tx_dpf[action]=mets'],
        ];
    }

    /** @dataProvider otherAddresses */
    public function testReadsNothingForOtherAddresses($address)
    {
        $source = $this->source();
        try {
            $source->forAddress($address);
            $this->fail('No exception');
        } catch (\Exception $e) {
            $this->assertSame(400, $e->getCode());
        }
        $this->assertSame([], $source->read);
    }

    public function otherAddresses(): array
    {
        return [
            'other server' => ['https://example.org/mets.xml'],
            'file' => ['file:///etc/passwd'],
            'internal service' => ['http://127.0.0.1:9200/_cat/indices'],
            'other action' => ['https://slub.qucosa.de/api/qucosa:123/zip/'],
            'path in the identifier' => ['https://slub.qucosa.de/api/qucosa:1%2F..%2F..%2Fadmin/mets/'],
            'parameter in the identifier' => ['https://slub.qucosa.de/api/qucosa:1%3Fx/mets/'],
            'line break at the end' => ['https://slub.qucosa.de/api/qucosa:1%0A/mets/'],
            'number with mets' => ['https://slub.qucosa.de/api/79011/mets/'],
            'list as identifier' => ['https://slub.qucosa.de/index.php?tx_dpf[qid][]=1&tx_dpf[action]=mets'],
            'number' => ['6839'],
            'list' => [['https://slub.qucosa.de/api/qucosa:123/mets']],
            'nothing' => [null],
        ];
    }

    /** @dataProvider closedStates */
    public function testInactiveAndDeletedDocumentsStayClosed(string $state, int $code)
    {
        $source = $this->source();
        $source->state = $state;
        try {
            $source->forAddress('https://slub.qucosa.de/api/qucosa:123/mets/');
            $this->fail('No exception');
        } catch (\Exception $e) {
            $this->assertSame($code, $e->getCode());
        }
        $this->assertCount(1, $source->read, 'The METS must not be read');
    }

    public function closedStates(): array
    {
        return ['inactive' => ['I', 403], 'deleted' => ['D', 404]];
    }

    public function testTokenOpensInactiveDocument()
    {
        $source = $this->source();
        $source->state = 'I';
        $address = 'https://slub.qucosa.de/index.php?id=24&tx_dpf[qid]=qucosa:123&tx_dpf[action]=mets&tx_dpf[deliverInactive]=';
        $this->assertSame('<mets/>', $source->forAddress($address . PreviewToken::generate('qucosa:123')));
    }

    /** @dataProvider previewAddresses */
    public function testPreviewNeedsTheTokenOfTheDocument(string $address)
    {
        $this->assertSame('<preview79011/>', $this->source()->forAddress($address . PreviewToken::generate('79011')));

        $this->expectExceptionCode(403);
        $this->source()->forAddress($address . PreviewToken::generate('79012'));
    }

    public function previewAddresses(): array
    {
        return [
            ['https://slub.qucosa.de/index.php?id=24&tx_dpf[qid]=79011&tx_dpf[action]=preview&tx_dpf[deliverInactive]='],
            ['https://slub.qucosa.de/api/79011/preview/?tx_dpf[deliverInactive]='],
        ];
    }
}
