<?php

declare(strict_types=1);

namespace Nebula\Form\Test\Unit\Model\Form;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\UrlInterface;
use PHPUnit\Framework\TestCase;
use Nebula\Form\Model\Form\CustomButtonResolver;

class CustomButtonResolverTest extends TestCase
{
    /**
     * @param list<string> $enabledConfig
     */
    private function resolver(bool $allowed = true, array $enabledConfig = []): CustomButtonResolver
    {
        $url = $this->createStub(UrlInterface::class);
        $url->method('getUrl')->willReturnCallback(
            static fn (string $route, array $params = []): string
                => $params === [] ? "/{$route}" : "/{$route}/" . http_build_query($params)
        );

        $authorization = $this->createStub(AuthorizationInterface::class);
        $authorization->method('isAllowed')->willReturn($allowed);

        $scopeConfig = $this->createStub(ScopeConfigInterface::class);
        $scopeConfig->method('isSetFlag')->willReturnCallback(
            static fn (string $path): bool => in_array($path, $enabledConfig, true)
        );

        return new CustomButtonResolver($url, $authorization, $scopeConfig);
    }

    /**
     * @param array<int, array<string, mixed>> $buttons
     * @return array<string, mixed>
     */
    private function definition(array $buttons, string $identifierParam = 'user_id'): array
    {
        return [
            'settings' => ['buttons' => $buttons],
            'dataSource' => ['config' => ['identifierParam' => $identifierParam]],
        ];
    }

    public function testConfigFlagSwapsBetweenTwoButtons(): void
    {
        $definition = $this->definition([
            ['label' => 'Off', 'url' => 'a/b/c', 'unlessConfig' => 'a/b/flag'],
            ['label' => 'On', 'url' => 'a/b/d', 'ifConfig' => 'a/b/flag'],
        ]);

        $this->assertSame(['Off'], array_column($this->resolver()->resolve($definition, '7'), 'label'));
        $this->assertSame(
            ['On'],
            array_column($this->resolver(enabledConfig: ['a/b/flag'])->resolve($definition, '7'), 'label')
        );
    }

    public function testNoButtonsDeclaredResolvesToNothing(): void
    {
        $this->assertSame([], $this->resolver()->resolve(['settings' => []], '7'));
    }

    public function testLinkButtonCarriesTheRecordIdInTheUrl(): void
    {
        $result = $this->resolver()->resolve(
            $this->definition([['label' => 'Report', 'url' => 'admin/thing/report']]),
            '7'
        );

        $this->assertCount(1, $result);
        $this->assertSame('/admin/thing/report/user_id=7', $result[0]['url']);
        $this->assertSame('get', $result[0]['method']);
        $this->assertFalse($result[0]['submitsForm']);
    }

    /**
     * A form submit posts the id as one of the form's own fields, so repeating it
     * as a route param would be wrong.
     */
    public function testFormSubmitButtonLeavesTheIdOutOfTheUrl(): void
    {
        $result = $this->resolver()->resolve(
            $this->definition([[
                'label' => 'Delete User',
                'submitsForm' => true,
                'action' => 'admin/user/delete',
                'class' => 'danger',
            ]]),
            '7'
        );

        $this->assertSame('/admin/user/delete', $result[0]['url']);
        $this->assertTrue($result[0]['submitsForm']);
        $this->assertTrue($result[0]['danger']);
        $this->assertSame('nebula-btn nebula-btn--danger', $result[0]['class']);
    }

    public function testIdParamOverridesTheDefinitionIdentifier(): void
    {
        $result = $this->resolver()->resolve(
            $this->definition(
                [['label' => 'Delete', 'url' => 'admin/store/deleteStorePost', 'idParam' => 'item_id']],
                'store_id'
            ),
            '3'
        );

        $this->assertSame('/admin/store/deleteStorePost/item_id=3', $result[0]['url']);
        $this->assertSame('item_id', $result[0]['idParam']);
    }

    /**
     * Buttons act on a record by default, so they stay hidden until one exists.
     */
    public function testButtonsAreHiddenOnANewRecordUnlessTheySayOtherwise(): void
    {
        $definition = $this->definition([
            ['label' => 'Delete', 'url' => 'a/b/c'],
            ['label' => 'Import', 'url' => 'a/b/import', 'showWhen' => 'new'],
            ['label' => 'Help', 'url' => 'a/b/help', 'showWhen' => 'always'],
        ]);

        $onNew = array_column($this->resolver()->resolve($definition, null), 'label');
        $onExisting = array_column($this->resolver()->resolve($definition, '7'), 'label');

        $this->assertSame(['Import', 'Help'], $onNew);
        $this->assertSame(['Delete', 'Help'], $onExisting);
    }

    public function testAclDeniesTheButton(): void
    {
        $result = $this->resolver(false)->resolve(
            $this->definition([['label' => 'Delete', 'url' => 'a/b/c', 'acl' => 'Some_Module::acl']]),
            '7'
        );

        $this->assertSame([], $result);
    }

    public function testIncompleteButtonsAreSkippedRatherThanRenderedBroken(): void
    {
        $result = $this->resolver()->resolve(
            $this->definition([
                ['url' => 'a/b/c'],
                ['label' => 'No route'],
                ['label' => 'Submit without action', 'submitsForm' => true],
                'not an array',
            ]),
            '7'
        );

        $this->assertSame([], $result);
    }

    public function testUnknownClassFallsBackToGhostRatherThanEmittingIt(): void
    {
        $result = $this->resolver()->resolve(
            $this->definition([['label' => 'Go', 'url' => 'a/b/c', 'class' => 'sparkly']]),
            '7'
        );

        $this->assertSame('nebula-btn nebula-btn--ghost', $result[0]['class']);
    }

    public function testPostMethodIsNormalisedAndAnythingElseIsAGetLink(): void
    {
        $result = $this->resolver()->resolve(
            $this->definition([
                ['label' => 'A', 'url' => 'a/b/c', 'method' => 'POST'],
                ['label' => 'B', 'url' => 'a/b/c', 'method' => 'put'],
            ]),
            '7'
        );

        $this->assertSame('post', $result[0]['method']);
        $this->assertSame('get', $result[1]['method']);
    }

    /**
     * The fourth shape. A preview has to stay on the page: core's newsletter
     * preview opens a new one, so looking at the rendered email and coming back
     * loses whatever was being edited.
     */
    public function testASubmitCanBeTargetedAtAModal(): void
    {
        $buttons = $this->resolver()->resolve(
            $this->definition([[
                'label' => 'Preview',
                'submitsForm' => true,
                'action' => 'newsletter/template/preview',
                'target' => 'modal',
            ]]),
            '7'
        );

        $this->assertSame('modal', $buttons[0]['target']);
        $this->assertTrue($buttons[0]['submitsForm']);
    }

    public function testASubmitDefaultsToTheWindow(): void
    {
        $buttons = $this->resolver()->resolve(
            $this->definition([['label' => 'Delete', 'submitsForm' => true, 'action' => 'admin/user/delete']]),
            '7'
        );

        $this->assertSame('window', $buttons[0]['target']);
    }

    /**
     * A link has nothing to post, so asking for a modal is meaningless rather
     * than merely unusual — it resolves to the window like any other link.
     */
    public function testALinkCannotBeTargetedAtAModal(): void
    {
        $buttons = $this->resolver()->resolve(
            $this->definition([['label' => 'Docs', 'url' => 'adminhtml/system_config/edit', 'target' => 'modal']]),
            '7'
        );

        $this->assertSame('window', $buttons[0]['target']);
    }

    public function testAClientSideButtonNeedsNoRoute(): void
    {
        $buttons = $this->resolver()->resolve(
            $this->definition([['label' => 'How to', 'emits' => 'nebula-howto']]),
            '7'
        );

        $this->assertCount(1, $buttons);
        $this->assertSame('nebula-howto', $buttons[0]['emits']);
        $this->assertSame('', $buttons[0]['url'], 'A client-side button goes nowhere.');
    }

    /**
     * The name is written into an event handler attribute, so anything outside the
     * permitted alphabet is dropped rather than escaped through. A declaration that
     * carries no route either then has nothing to do, and the button disappears
     * instead of rendering as a control that silently does nothing.
     */
    public function testAnEventNameThatIsNotOneIsRefused(): void
    {
        foreach (["alert('x')", 'Nebula-Howto', '', 'howto;drop', '9howto'] as $declared) {
            $buttons = $this->resolver()->resolve(
                $this->definition([['label' => 'How to', 'emits' => $declared]]),
                '7'
            );

            $this->assertSame([], $buttons, sprintf('Accepted "%s" as an event name.', $declared));
        }
    }

    public function testAClientSideButtonCannotAlsoSubmitTheForm(): void
    {
        $buttons = $this->resolver()->resolve(
            $this->definition([[
                'label' => 'How to',
                'emits' => 'nebula-howto',
                'submitsForm' => true,
                'action' => 'admin/user/delete',
            ]]),
            '7'
        );

        $this->assertFalse($buttons[0]['submitsForm']);
        $this->assertSame('', $buttons[0]['url']);
    }

    public function testEveryOtherShapeStillCarriesAnEmptyEventName(): void
    {
        $buttons = $this->resolver()->resolve(
            $this->definition([['label' => 'Docs', 'url' => 'adminhtml/system_config/edit']]),
            '7'
        );

        $this->assertSame('', $buttons[0]['emits']);
    }

    public function testSaveBackButtonNeedsNoRouteAndKeepsItsValue(): void
    {
        $buttons = $this->resolver()->resolve(
            $this->definition([['label' => 'Save & New', 'saveBack' => 'new', 'showWhen' => 'always']]),
            null
        );

        $this->assertCount(1, $buttons);
        $this->assertSame('new', $buttons[0]['saveBack']);
        $this->assertSame('', $buttons[0]['url']);
        $this->assertFalse($buttons[0]['submitsForm']);
    }

    public function testSaveBackValueOutsideLettersIsDropped(): void
    {
        $buttons = $this->resolver()->resolve(
            $this->definition([['label' => 'Bad', 'saveBack' => "x'); alert(1);//"]]),
            '7'
        );

        $this->assertSame([], $buttons);
    }
}
