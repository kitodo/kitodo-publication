<?php

namespace TYPO3\CMS\Extbase\Mvc\Controller {
    if (!class_exists(ActionController::class)) {
        class ActionController
        {
        }
    }
}

namespace EWW\Dpf\Tests\Unit\Controller {

    // contains the replacement for GeneralUtility
    require_once __DIR__ . '/../Helper/FormDataReaderTest.php';

    use EWW\Dpf\Controller\GetFileController;
    use EWW\Dpf\Security\PreviewToken;
    use PHPUnit\Framework\TestCase;

    /** Documents addressed by number are not published. Nobody may read them without a signed link. */
    class GetFileNumericAccessTest extends TestCase
    {
        private $get;
        private $confVars;

        protected function setUp(): void
        {
            $this->get = $_GET;
            $this->confVars = $GLOBALS['TYPO3_CONF_VARS'] ?? null;
            $GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey'] = 'test-key';
        }

        protected function tearDown(): void
        {
            $_GET = $this->get;
            $GLOBALS['TYPO3_CONF_VARS'] = $this->confVars;
        }

        /** @return int Status of the answer. 404 means: allowed, but the empty test repository has no such document. */
        private function status(string $action, $token): int
        {
            $_GET = ['tx_dpf' => ['qid' => '79011', 'action' => $action, 'attachment' => 'ATT-0', 'deliverInactive' => $token]];

            $controller = new GetFileController();
            $response = new class {
                public $status = 200;

                public function setStatus($status)
                {
                    $this->status = $status;
                }
            };
            $this->set($controller, 'response', $response);
            $this->set($controller, 'settings', [
                'allowedActions' => ['mets', 'preview', 'dataCite', 'attachment', 'zip'],
                'deliverInactiveSecretKey' => 'site-key',
            ]);
            $this->set($controller, 'clientConfigurationManager', new class {
                public function getFedoraHost()
                {
                    return 'fedora.invalid';
                }
            });
            $this->set($controller, 'documentRepository', new class {
                public function findByUid($uid)
                {
                    return null;
                }
            });
            $controller->dispatchAction();
            return $response->status;
        }

        private function set($controller, string $name, $value)
        {
            // Declared in the real TYPO3 parent class, not in the replacement.
            \Closure::bind(function () use ($name, $value) {
                $this->$name = $value;
            }, $controller, GetFileController::class)();
        }

        /** @dataProvider actions */
        public function testNoAccessWithoutToken(string $action)
        {
            $this->assertSame(403, $this->status($action, null));
        }

        /** @dataProvider actions */
        public function testNoAccessWithTheSiteKey(string $action)
        {
            $this->assertSame(403, $this->status($action, 'site-key'));
        }

        /** @dataProvider actions */
        public function testNoAccessWithTheTokenOfAnotherDocument(string $action)
        {
            $this->assertSame(403, $this->status($action, PreviewToken::generate('79012')));
        }

        /** @dataProvider actions */
        public function testAccessWithToken(string $action)
        {
            $this->assertSame(404, $this->status($action, PreviewToken::generate('79011')));
        }

        public function actions(): array
        {
            return ['preview' => ['preview'], 'attachment' => ['attachment'], 'dataCite' => ['dataCite']];
        }
    }
}
