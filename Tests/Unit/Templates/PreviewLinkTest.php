<?php

namespace EWW\Dpf\Tests\Unit\Templates;

use Nimut\TestingFramework\TestCase\UnitTestCase;

/**
 * Without the key the link has no token, and the landing page answers 404 for an unpublished document.
 */
class PreviewLinkTest extends UnitTestCase
{
    /**
     * @test
     * @dataProvider templates
     */
    public function previewLinksCarryAToken(string $template)
    {
        $html = file_get_contents(__DIR__ . '/../../../Resources/Private/' . $template);

        $links = preg_match_all('/\{dpf:uri\.preview\(.*?\)\}/s', $html, $matches);

        $this->assertGreaterThan(0, $links);
        foreach ($matches[0] as $link) {
            $this->assertStringContainsString("deliverInactive:'{settings.api.deliverInactiveSecretKey}'", $link);
        }
    }

    public function templates(): array
    {
        return [
            'details page' => ['Templates/Document/ShowDetails.html'],
            'search results and workspace' => ['Partials/Workspace/List.html'],
        ];
    }
}
