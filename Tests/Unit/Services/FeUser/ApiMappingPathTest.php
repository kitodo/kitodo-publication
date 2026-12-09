<?php
namespace EWW\Dpf\Tests\Unit\Services\FeUser;

use EWW\Dpf\Services\FeUser\ApiMappingPath;
use Nimut\TestingFramework\TestCase\UnitTestCase;

class ApiMappingPathTest extends UnitTestCase
{
    private function ror()
    {
        return json_decode('{
            "id": "https://ror.org/03s7gtk40",
            "types": ["education", "funder"],
            "names": [
                {"lang": "de", "types": ["alias"], "value": "Universitaet Leipzig"},
                {"lang": "en", "types": ["ror_display", "label"], "value": "Leipzig University"},
                {"lang": "de", "types": ["label"], "value": "Universität Leipzig"}
            ],
            "locations": [{"geonames_details": {"name": "Leipzig", "country_code": "DE"}}]
        }');
    }

    /**
     * @test
     */
    public function plainFieldReturnsTheScalar()
    {
        $this->assertSame([['https://ror.org/03s7gtk40'], false], ApiMappingPath::resolve($this->ror(), 'id'));
    }

    /**
     * @test
     */
    public function filterSelectsTheFirstElementWhoseListContainsTheValue()
    {
        $this->assertSame(
            [['Leipzig University'], false],
            ApiMappingPath::resolve($this->ror(), 'names[types=ror_display]->value')
        );
    }

    /**
     * @test
     */
    public function filterMatchesAScalarProperty()
    {
        $this->assertSame(
            [['Universität Leipzig'], false],
            ApiMappingPath::resolve($this->ror(), 'names[lang=de][1]->value')
        );
    }

    /**
     * @test
     */
    public function indexPicksOneElementAndWalksDeeper()
    {
        $this->assertSame(
            [['Leipzig'], false],
            ApiMappingPath::resolve($this->ror(), 'locations[0]->geonames_details->name')
        );
    }

    /**
     * @test
     */
    public function arrayWithoutSelectorFansOutIntoMultipleValues()
    {
        $this->assertSame(
            [['Universitaet Leipzig', 'Leipzig University', 'Universität Leipzig'], true],
            ApiMappingPath::resolve($this->ror(), 'names->value')
        );
    }

    /**
     * @test
     */
    public function lastSegmentArrayIsReturnedAsIs()
    {
        $this->assertSame([[['education', 'funder']], false], ApiMappingPath::resolve($this->ror(), 'types'));
    }

    /**
     * Existing FIS mappings such as foerderinstitutionen->foerderinstitutionen
     * run over a list of strings.
     *
     * @test
     */
    public function scalarElementsAreKeptWhenFanningOut()
    {
        $data = json_decode('{"foerderinstitutionen": ["DFG", "BMBF"]}');
        $this->assertSame(
            [['DFG', 'BMBF'], true],
            ApiMappingPath::resolve($data, 'foerderinstitutionen->foerderinstitutionen')
        );
    }

    /**
     * @test
     */
    public function missingPathGivesNoValues()
    {
        $this->assertSame([[], false], ApiMappingPath::resolve($this->ror(), 'names[types=nope]->value'));
        $this->assertSame([[], false], ApiMappingPath::resolve($this->ror(), 'unknown->x'));
        $this->assertSame([[], false], ApiMappingPath::resolve($this->ror(), 'locations[5]->geonames_details->name'));
    }

    /**
     * @test
     */
    public function objectPropertyChainWithoutArrays()
    {
        $data = json_decode('{"best_oa_location": {"url_for_landing_page": "http://x"}}');
        $this->assertSame(
            [['http://x'], false],
            ApiMappingPath::resolve($data, 'best_oa_location->url_for_landing_page')
        );
    }
}
