<?php
namespace EWW\Dpf\Tests\Unit\Updates;

use EWW\Dpf\Services\FeUser\ApiMappingPath;
use EWW\Dpf\Updates\MigrateRorMappingToApiV2Update;
use Nimut\TestingFramework\TestCase\UnitTestCase;

class MigrateRorMappingToApiV2UpdateTest extends UnitTestCase
{
    /**
     * @test
     */
    public function mapsTheV1PathsToV2Paths()
    {
        $this->assertSame('names[types=ror_display]->value', MigrateRorMappingToApiV2Update::newMapping('name'));
        $this->assertSame('names[types=ror_display]->value', MigrateRorMappingToApiV2Update::newMapping('names->value'));
        $this->assertSame(
            'locations[0]->geonames_details->name',
            MigrateRorMappingToApiV2Update::newMapping('addresses->city')
        );
    }

    /**
     * @test
     */
    public function leavesOtherMappingsAlone()
    {
        $this->assertNull(MigrateRorMappingToApiV2Update::newMapping('id'));
        $this->assertNull(MigrateRorMappingToApiV2Update::newMapping('names[types=ror_display]->value'));
    }

    /**
     * The migrated paths must resolve against a real v2 record.
     *
     * @test
     */
    public function migratedPathsResolveAgainstAV2Record()
    {
        $record = json_decode('{"names": [{"types": ["acronym"], "value": "UL"},'
            . '{"types": ["ror_display", "label"], "value": "Leipzig University"}],'
            . '"locations": [{"geonames_details": {"name": "Leipzig"}}]}');

        $this->assertSame(
            [['Leipzig University'], false],
            ApiMappingPath::resolve($record, MigrateRorMappingToApiV2Update::newMapping('names->value'))
        );
        $this->assertSame(
            [['Leipzig'], false],
            ApiMappingPath::resolve($record, MigrateRorMappingToApiV2Update::newMapping('addresses->city'))
        );
    }
}
