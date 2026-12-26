<?php

namespace TYPO3\CMS\Extbase\Mvc\Controller {
    if (!class_exists(ActionController::class)) {
        class ActionController
        {
        }
    }
}

namespace EWW\Dpf\Tests\Unit\Controller {

    use EWW\Dpf\Controller\DocumentFormBEController;
    use EWW\Dpf\Controller\DocumentFormController;
    use PHPUnit\Framework\TestCase;

    class DocumentFormControllerTest extends TestCase
    {
        /** Runs initializeCreateAction() and returns the form data that reaches the FormDataReader. */
        private function submittedFormData(string $class): array
        {
            $request = new class {
                public $arguments = ['documentData' => ['type' => '6', 'qucosaId' => 'qucosa:1', 'metadata' => []]];

                public function getArguments()
                {
                    return $this->arguments;
                }

                public function setArguments($arguments)
                {
                    $this->arguments = $arguments;
                }

                public function hasArgument($name)
                {
                    return isset($this->arguments[$name]);
                }

                public function getArgument($name)
                {
                    return $this->arguments[$name];
                }

                public function setArgument($name, $value)
                {
                    $this->arguments[$name] = $value;
                }
            };
            // Stands in for the object manager, the reader, the repository and the document type.
            $stub = new class {
                public $formData;

                public function setFormData($formData)
                {
                    $this->formData = $formData;
                }

                public function uploadError()
                {
                    return false;
                }

                public function __call($name, $arguments)
                {
                    return $this;
                }
            };

            $controller = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
            $set = function ($name, $value) {
                $this->$name = $value;
            };
            $set->call($controller, 'request', $request);
            $set->call($controller, 'objectManager', $stub);
            $set->call($controller, 'documentTypeRepository', $stub);
            $controller->initializeCreateAction();

            return $stub->formData;
        }

        public function testPublicFormIgnoresTheQucosaId()
        {
            $this->assertSame(['type' => '6', 'metadata' => []], $this->submittedFormData(DocumentFormController::class));
        }

        public function testBackofficeKeepsTheQucosaId()
        {
            $this->assertSame('qucosa:1', $this->submittedFormData(DocumentFormBEController::class)['qucosaId']);
        }
    }
}
