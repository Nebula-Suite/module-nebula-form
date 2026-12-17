<?php

declare(strict_types=1);

namespace Nebula\Form\Test\Unit\Model\Form;

use Magento\Framework\Escaper;
use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\View\LayoutInterface;
use PHPUnit\Framework\TestCase;
use Nebula\Component\Api\V1\SnippetResolverInterface;
use Nebula\Component\Model\PhtmlRenderer;
use Nebula\Component\Model\SnippetViewModelRegistry;
use Nebula\Form\Model\Form\SectionRenderer;

class SectionRendererTest extends TestCase
{
    public function testReturnsEmptyStringWhenNoRenderers(): void
    {
        $renderer = $this->makeRenderer();

        $this->assertSame(
            '',
            $renderer->render($this->createStub(LayoutInterface::class), [])
        );
    }

    public function testSingleRendererKeyPromotedToRenderersList(): void
    {
        $renderer = $this->makeRenderer();

        $result = $renderer->render(
            $this->createStub(LayoutInterface::class),
            ['renderer' => 'not-a-real-renderer']
        );

        $this->assertSame('', $result);
    }

    public function testSnippetRendererEmitsPlaceholderWhenSnippetHasNoTemplate(): void
    {
        $snippetResolver = $this->createStub(SnippetResolverInterface::class);
        $snippetResolver->method('resolve')->willReturn([]);

        $escaper = $this->createStub(Escaper::class);
        $escaper->method('escapeHtml')->willReturnArgument(0);

        $renderer = new SectionRenderer(
            $snippetResolver,
            new PhtmlRenderer(),
            $escaper,
            new SnippetViewModelRegistry($this->createStub(ObjectManagerInterface::class))
        );

        $result = $renderer->render(
            $this->createStub(LayoutInterface::class),
            ['renderers' => ['snippet.unknown']]
        );

        $this->assertStringContainsString('Snippet: unknown', $result);
    }

    public function testSnippetRendererInjectsViewModelFromRegistry(): void
    {
        $snippetResolver = $this->createStub(SnippetResolverInterface::class);
        $snippetResolver->method('resolve')->willReturn([
            'template' => 'Vendor_Module::snippet/example.phtml',
        ]);

        $viewModel = new class () implements \Magento\Framework\View\Element\Block\ArgumentInterface {
            public function label(): string
            {
                return 'vm-label';
            }
        };

        $objectManager = $this->createStub(ObjectManagerInterface::class);
        $objectManager->method('get')->willReturn($viewModel);

        $registry = new SnippetViewModelRegistry($objectManager, ['example' => $viewModel::class]);

        $phtml = $this->createMock(PhtmlRenderer::class);
        $phtml->expects($this->once())
            ->method('render')
            ->with(
                $this->anything(),
                'Vendor_Module::snippet/example.phtml',
                $this->callback(static function (array $data) use ($viewModel): bool {
                    return ($data['view_model'] ?? null) === $viewModel;
                })
            )
            ->willReturn('rendered');

        $renderer = new SectionRenderer(
            $snippetResolver,
            $phtml,
            $this->createStub(Escaper::class),
            $registry
        );

        $result = $renderer->render(
            $this->createStub(LayoutInterface::class),
            ['renderers' => ['snippet.example']]
        );

        $this->assertSame('rendered', $result);
    }

    private function makeRenderer(): SectionRenderer
    {
        return new SectionRenderer(
            $this->createStub(SnippetResolverInterface::class),
            new PhtmlRenderer(),
            $this->createStub(Escaper::class),
            new SnippetViewModelRegistry($this->createStub(ObjectManagerInterface::class))
        );
    }
    /**
     * The half of the context this renderer shares with the grid's column
     * renderer. `record` is the entity data here and the row there, and
     * `nebula_context` names the caller — so a snippet used by both reads one
     * shape instead of sniffing for `item` versus `form_block`. D12.
     */
    public function testTheSharedRecordContextIsPassed(): void
    {
        $snippetResolver = $this->createStub(SnippetResolverInterface::class);
        $snippetResolver->method('resolve')->willReturn([
            'template' => 'Vendor_Module::snippet/example.phtml',
        ]);

        $captured = [];
        $phtml = $this->createStub(PhtmlRenderer::class);
        $phtml->method('render')->willReturnCallback(
            static function ($layout, $template, array $data) use (&$captured): string {
                $captured = $data;
                return 'rendered';
            }
        );

        $renderer = new SectionRenderer(
            $snippetResolver,
            $phtml,
            $this->createStub(Escaper::class),
            new SnippetViewModelRegistry($this->createStub(ObjectManagerInterface::class))
        );

        $renderer->render(
            $this->createStub(LayoutInterface::class),
            ['renderers' => ['snippet.example']],
            ['entity_data' => ['theme_id' => 3, 'theme_title' => 'Luma']]
        );

        $this->assertSame(['theme_id' => 3, 'theme_title' => 'Luma'], $captured['record']);
        $this->assertSame('form', $captured['nebula_context']);
        // The caller's own vocabulary survives — templates already using it must
        // keep working, which is the whole reason this is additive.
        $this->assertSame(['theme_id' => 3, 'theme_title' => 'Luma'], $captured['entity_data']);
    }
}
