<?php
namespace EWW\Dpf\Tests\Unit\Services;

/*
 * This file is part of the TYPO3 CMS project.
 *
 * It is free software; you can redistribute it and/or modify it under
 * the terms of the GNU General Public License, either version 2
 * of the License, or any later version.
 *
 * For the full copyright and license information, please read the
 * LICENSE.txt file that was distributed with this source code.
 *
 * The TYPO3 project - inspiring people to share!
 */

use EWW\Dpf\Services\ClientMove;
use PHPUnit\Framework\TestCase;

/** Keeps the object in memory instead of Fedora */
class InMemoryClientMove extends ClientMove
{
    public $owner = 'old';
    public $datastreams = [];
    public $writes = [];
    public $failOn = '';
    public $timeoutOnOwner = false;

    protected function request(string $method, string $path, array $query = [], string $body = ''): string
    {
        $name = 'owner';
        if (preg_match('#/datastreams/([^/]+)#', $path, $match)) {
            $name = $match[1];
        }
        if ($method === 'GET') {
            if ($name === 'owner') {
                return '<objectProfile xmlns="http://www.fedora.info/definitions/1/0/access/"><objOwnerId>'
                    . $this->owner . '</objOwnerId></objectProfile>';
            }
            return $this->datastreams[$name];
        }
        if ($name === $this->failOn) {
            throw new \RuntimeException('Fedora says no');
        }
        $this->writes[] = $name;
        if ($name === 'owner') {
            $this->owner = $query['ownerId'];
            if ($this->timeoutOnOwner) {
                $this->timeoutOnOwner = false;
                throw new \RuntimeException('Timeout');
            }
        } else {
            $this->datastreams[$name] = $body;
        }
        return '';
    }
}

class ClientMoveTest extends TestCase
{
    const FIELDS = [
        ['mapping' => '/mods:role/mods:roleTerm[@type="code"]', 'mods_extension' => 0, 'default_value' => 'prv'],
        ['mapping' => '/mods:namePart', 'mods_extension' => 0, 'default_value' => 'New & Co'],
        ['mapping' => '/mods:nameIdentifier[@type="gnd"]', 'mods_extension' => 0, 'default_value' => '222-2'],
        ['mapping' => '@address', 'mods_extension' => 1, 'default_value' => 'New Street 2'],
        ['mapping' => '@href', 'mods_extension' => 1, 'default_value' => 'https://new.example'],
    ];

    private $move;

    protected function setUp(): void
    {
        $this->move = new InMemoryClientMove('localhost', 'user', 'secret');
        $this->move->datastreams = ['RELS-EXT' => $this->relsExt('demo:old'), 'MODS' => $this->mods()];
    }

    private function relsExt(string $collection): string
    {
        return '<rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#"><rdf:Description rdf:about="info:fedora/demo:1">'
            . '<r:isMemberOfCollection xmlns:r="info:fedora/fedora-system:def/relations-external#" rdf:resource="info:fedora/' . $collection . '"/>'
            . '<r:isMemberOfCollection xmlns:r="info:fedora/fedora-system:def/relations-external#" rdf:resource="info:fedora/demo:special"/>'
            . '</rdf:Description></rdf:RDF>';
    }

    private function mods(): string
    {
        return '<m:mods xmlns:m="http://www.loc.gov/mods/v3" xmlns:slub="http://slub-dresden.de/">'
            . '<m:name type="corporate" ID="Q_1"><m:role><m:roleTerm type="code">dgg</m:roleTerm></m:role><m:namePart>Old</m:namePart></m:name>'
            . '<m:extension><slub:info><slub:corporation ref="Q_1" place="Elsewhere"/></slub:info></m:extension>'
            . '<m:name type="corporate" ID="Q_2"><m:namePart>Old</m:namePart><m:nameIdentifier type="gnd">111-1</m:nameIdentifier>'
            . '<m:role><m:roleTerm type="code">prv</m:roleTerm></m:role></m:name>'
            . '<m:extension><slub:info><slub:corporation ref="Q_2" address="Old Street 1" place="Oldtown"/></slub:info></m:extension>'
            . '</m:mods>';
    }

    private function runMove(bool $dryRun = false): array
    {
        return $this->move->move('demo:1', ['owner' => 'old', 'collection' => 'demo:old'],
            ['owner' => 'new', 'collection' => 'demo:new'], self::FIELDS, $dryRun);
    }

    private function value(string $query): string
    {
        $dom = new \DOMDocument();
        $dom->loadXML($this->move->datastreams['MODS']);
        $xpath = new \DOMXPath($dom);
        $xpath->registerNamespace('mods', 'http://www.loc.gov/mods/v3');
        $xpath->registerNamespace('slub', 'http://slub-dresden.de/');
        return $xpath->evaluate('string(' . $query . ')');
    }

    public function testMovesCollectionProviderAndOwnerWithTheOwnerLast(): void
    {
        $this->runMove();

        self::assertSame(['MODS', 'RELS-EXT', 'owner'], $this->move->writes);
        self::assertSame('new', $this->move->owner);
        self::assertStringContainsString('info:fedora/demo:new"', $this->move->datastreams['RELS-EXT']);
        self::assertStringNotContainsString('demo:old', $this->move->datastreams['RELS-EXT']);
        self::assertStringContainsString('demo:special', $this->move->datastreams['RELS-EXT']);
        self::assertSame('New & Co', $this->value('//mods:name[@ID="Q_2"]/mods:namePart'));
        self::assertSame('222-2', $this->value('//mods:name[@ID="Q_2"]/mods:nameIdentifier'));
        self::assertSame('New Street 2', $this->value('//slub:corporation[@ref="Q_2"]/@address'));
        self::assertSame('https://new.example', $this->value('//slub:corporation[@ref="Q_2"]/@href'));
    }

    public function testRemovesOldProviderDataThatTheNewClientDoesNotHave(): void
    {
        $this->runMove();

        self::assertSame('', $this->value('//slub:corporation[@ref="Q_2"]/@place'));
        self::assertSame('Q_2', $this->value('//slub:corporation[@address="New Street 2"]/@ref'));
    }

    public function testLeavesOtherInstitutionsAlone(): void
    {
        $this->runMove();

        self::assertSame('Old', $this->value('//mods:name[@ID="Q_1"]/mods:namePart'));
        self::assertSame('Elsewhere', $this->value('//slub:corporation[@ref="Q_1"]/@place'));
    }

    public function testDryRunWritesNothingAndListsTheChanges(): void
    {
        $changes = $this->runMove(true);

        self::assertSame([], $this->move->writes);
        self::assertContains(['owner', 'old', 'new'], $changes);
        self::assertContains(['collection', 'demo:old', 'demo:new'], $changes);
        self::assertContains(['/mods:nameIdentifier[@type="gnd"]', '111-1', '222-2'], $changes);
    }

    public function testRestoresTheDocumentIfAWriteFails(): void
    {
        $before = $this->move->datastreams;
        $this->move->failOn = 'owner';

        try {
            $this->runMove();
            self::fail('The error was swallowed');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('Fedora says no', $e->getMessage());
        }
        self::assertSame($before, $this->move->datastreams);
        self::assertSame('old', $this->move->owner);
    }

    public function testRestoresTheOwnerIfATimeoutHidesTheWrite(): void
    {
        $before = $this->move->datastreams;
        $this->move->timeoutOnOwner = true;

        try {
            $this->runMove();
            self::fail('The error was swallowed');
        } catch (\RuntimeException $e) {
            self::assertSame('Timeout', $e->getMessage());
        }
        self::assertSame($before, $this->move->datastreams);
        self::assertSame('old', $this->move->owner);
    }

    public function testStopsIfTheCollectionDoesNotBelongToTheOwner(): void
    {
        $this->move->datastreams['RELS-EXT'] = $this->relsExt('demo:other');

        $this->expectException(\RuntimeException::class);
        try {
            $this->runMove();
        } finally {
            self::assertSame([], $this->move->writes);
        }
    }

    public function testStopsWithoutProviderName(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->move->move('demo:1', ['owner' => 'old', 'collection' => 'demo:old'],
            ['owner' => 'new', 'collection' => 'demo:new'], [], false);
    }
}
