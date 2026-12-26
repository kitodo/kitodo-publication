<?php
namespace EWW\Dpf\Tests\Unit\Services;

use EWW\Dpf\Services\MetsExporter;
use PHPUnit\Framework\TestCase;

class MetsExporterTest extends TestCase
{
    public function testSetModsThrowsOnMalformedXml()
    {
        $this->expectException(\Exception::class);
        (new MetsExporter())->setMods('not valid xml <<<');
    }

    public function testSetModsAcceptsEmptyXml()
    {
        $exporter = new MetsExporter();
        $exporter->setMods('');
        $this->assertInstanceOf(MetsExporter::class, $exporter);
    }

    private function exporterWithSlubData(): MetsExporter
    {
        $slubData = new \DOMDocument();
        $slubData->loadXML('<slub:info xmlns:slub="http://slub-dresden.de/"/>');

        $exporter = new MetsExporter();
        $property = new \ReflectionProperty(MetsExporter::class, 'xmlData');
        $property->setAccessible(true);
        $property->setValue($exporter, $slubData);

        return $exporter;
    }

    public function testCustomXPathSlubThrowsOnMalformedFirstPart()
    {
        $this->expectException(\Exception::class);
        $this->exporterWithSlubData()->customXPathSlub('a]%b', true);
    }

    public function testCustomXPathSlubThrowsOnMalformedSecondPart()
    {
        $this->expectException(\Exception::class);
        $this->exporterWithSlubData()->customXPathSlub('a%b]', true);
    }

    public function testSetModsAcceptsValidXml()
    {
        $exporter = new MetsExporter();
        $exporter->setMods('<mods:mods xmlns:mods="http://www.loc.gov/mods/v3"/>');
        $this->assertInstanceOf(MetsExporter::class, $exporter);
    }

    private function addMods(string $xPath, bool $newGroup, string $value): string
    {
        $mods = new \DOMDocument();
        $mods->loadXML('<mods:mods xmlns:mods="http://www.loc.gov/mods/v3"/>');

        $exporter = new MetsExporter();
        $property = new \ReflectionProperty(MetsExporter::class, 'xmlData');
        $property->setAccessible(true);
        $property->setValue($exporter, $mods);
        $level = error_reporting(E_ALL & ~E_NOTICE); // The parser relies on ignored notices, as in production
        $exporter->customXPath($xPath, $newGroup, $value);
        error_reporting($level);

        return $mods->saveXML($mods->documentElement->firstChild);
    }

    /** "%" separates the two parts of the path, but it is also a normal character in a value. */
    public function testCustomXPathKeepsPercentSignInAttribute()
    {
        $this->assertSame(
            '<mods:note type="50% x"><mods:title>text</mods:title></mods:note>',
            $this->addMods('mods:note[@type="50% x"]%/mods:title', true, 'text')
        );
    }

    public function testCustomXPathKeepsPercentSignInValue()
    {
        $this->assertSame(
            '<mods:note type="t"><mods:title>50% x</mods:title></mods:note>',
            $this->addMods('mods:note[@type="t"]%/mods:title', false, '50% x')
        );
    }

    public function testCustomXPathSlubKeepsPercentSignInAttribute()
    {
        $exporter = $this->exporterWithSlubData();
        $xml = $exporter->customXPathSlub('slub:rights[@type="50% x"]%/slub:license', true, 'text');
        $this->assertStringContainsString('<slub:rights type="50% x"><slub:license>text</slub:license></slub:rights>', $xml);
    }
}
