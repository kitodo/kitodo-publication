<?php
namespace EWW\Dpf\Tests\Unit\Security;

use EWW\Dpf\Security\PreviewToken;
use PHPUnit\Framework\TestCase;

class PreviewTokenTest extends TestCase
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

    public function testTokenIsValidForItsDocument()
    {
        $this->assertTrue(PreviewToken::validate(PreviewToken::generate('79011'), '79011'));
    }

    public function testTokenIsNotValidForAnotherDocument()
    {
        $this->assertFalse(PreviewToken::validate(PreviewToken::generate('79011'), '79012'));
    }

    public function testExpiredTokenIsRefused()
    {
        $old = PreviewToken::generate('79011', time() - PreviewToken::TTL - 1);
        $this->assertFalse(PreviewToken::validate($old, '79011'));
    }

    public function testLaterExpiryCannotBeSetByHand()
    {
        $parts = explode('-', PreviewToken::generate('79011'));
        $this->assertFalse(PreviewToken::validate(($parts[0] + 1) . '-' . $parts[1], '79011'));
    }

    /** @dataProvider brokenTokens */
    public function testBrokenTokenIsRefused($token)
    {
        $this->assertFalse(PreviewToken::validate($token, '79011'));
    }

    public function brokenTokens(): array
    {
        return [
            'missing' => [null],
            'empty' => [''],
            'array from the request' => [['x']],
            'no signature' => ['9999999999'],
            'empty signature' => ['9999999999-'],
            'wrong signature' => ['9999999999-' . str_repeat('0', 64)],
        ];
    }

    public function testNothingIsValidWithoutEncryptionKey()
    {
        $GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey'] = '';
        $this->assertFalse(PreviewToken::validate(PreviewToken::generate('79011'), '79011'));
    }

    public function testTokenIsReadFromThePreviewAddress()
    {
        $url = 'https://example.org/index.php?id=24&tx_dpf[qid]=79011&tx_dpf[action]=preview&tx_dpf[deliverInactive]=12-ab';
        $this->assertSame('12-ab', PreviewToken::fromUrl($url));
    }

    /** @dataProvider previewAddresses */
    public function testPreviewIsRecognisedByItsAddress(bool $expected, $url)
    {
        $this->assertSame($expected, PreviewToken::isPreviewUrl($url));
    }

    public function previewAddresses(): array
    {
        $base = 'https://example.org/index.php?id=24&tx_dpf[qid]=';
        return [
            'preview from the backoffice' => [true, $base . '79011&tx_dpf[action]=preview&tx_dpf[deliverInactive]=12-ab'],
            'published document' => [false, 'https://example.org/api/qucosa%3A1/mets/'],
            'repository document from the backoffice' => [false, $base . 'qucosa:1&tx_dpf[action]=mets&tx_dpf[deliverInactive]=key'],
            'no address' => [false, null],
            'action is an array' => [false, $base . '1&tx_dpf[action][]=preview'],
        ];
    }

    /** @dataProvider addressesWithoutToken */
    public function testAddressWithoutTokenGivesEmptyString($url)
    {
        $this->assertSame('', PreviewToken::fromUrl($url));
    }

    public function addressesWithoutToken(): array
    {
        return [
            'published document' => ['https://example.org/api/qucosa%3A1/mets/'],
            'no address' => [null],
            'broken address' => ['https:///'],
            'token is an array' => ['https://example.org/?tx_dpf[deliverInactive][]=1'],
        ];
    }
}
