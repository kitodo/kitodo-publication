<?php
namespace EWW\Dpf\Tests\Unit\Domain\Model;

use EWW\Dpf\Domain\Model\DocumentFormField;
use EWW\Dpf\Domain\Model\MetadataObject;
use PHPUnit\Framework\TestCase;

class DocumentFormFieldTest extends TestCase
{
    private function field(int $inputField): DocumentFormField
    {
        $field = new DocumentFormField();
        $field->setInputField($inputField);
        return $field;
    }

    public function testNewFormStartsWithTheDefault(): void
    {
        $field = $this->field(MetadataObject::checkbox);
        $field->setValue('', 'yes');

        $this->assertSame('yes', $field->getValue());
    }

    /**
     * The checkbox "download" has the default "yes". With the default, a blocked
     * file became public as soon as an editor saved the document.
     */
    public function testEmptyCheckboxOfAnExistingDocumentStaysEmpty(): void
    {
        $field = $this->field(MetadataObject::checkbox);
        $field->setExistingValue('', 'yes');

        $this->assertSame('', $field->getValue());
        $this->assertTrue($field->getHasDefaultValue());
    }

    public function testOtherExistingValuesAreHandledAsBefore(): void
    {
        $checkbox = $this->field(MetadataObject::checkbox);
        $checkbox->setExistingValue('yes', 'yes');
        $this->assertSame('yes', $checkbox->getValue());

        $input = $this->field(MetadataObject::input);
        $input->setExistingValue('', 'ger');
        $this->assertSame('ger', $input->getValue());
    }
}
