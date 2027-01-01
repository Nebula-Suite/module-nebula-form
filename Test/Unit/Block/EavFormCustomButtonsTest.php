<?php

declare(strict_types=1);

namespace Nebula\Form\Test\Unit\Block;

use Magento\Framework\App\RequestInterface;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\TestFramework\Unit\Helper\ObjectManager as UnitObjectManagerHelper;
use Magento\Framework\UrlInterface;
use Magento\Framework\View\Element\Template\Context;
use Magento\Framework\App\Config\ScopeConfigInterface;
use PHPUnit\Framework\TestCase;
use Nebula\Component\Api\V1\DefinitionResolverInterface;
use Nebula\Form\Block\EavForm;
use Nebula\Form\Model\Form\CustomButtonResolver;

/**
 * `settings.buttons` is resolved by the shell through `getCustomButtons()`, and
 * form-shell.phtml asks for it with `method_exists`. EavForm did not answer, so
 * every button an EAV definition declared was dropped without a word — the same
 * silence as a button declared on a UI component the theme removes.
 */
class EavFormCustomButtonsTest extends TestCase
{
    /** @var array<string, mixed> */
    private const DEFINITION = [
        'id' => 'customer_edit',
        'type' => 'eav',
        'dataSource' => ['config' => ['identifierParam' => 'id']],
        'settings' => [
            'buttons' => [
                [
                    'label' => 'Create Order',
                    'url' => 'sales/order_create/start',
                    'idParam' => 'customer_id',
                    'acl' => 'Magento_Sales::create',
                ],
            ],
        ],
    ];

    public function testDeclaredButtonReachesTheShellWithTheRecordIdAsItsOwnParam(): void
    {
        $block = $this->buildBlock(entityId: '7', allowed: true);

        $buttons = $block->getCustomButtons();

        $this->assertCount(1, $buttons);
        $this->assertSame('Create Order', $buttons[0]['label']);
        $this->assertSame(
            'sales/order_create/start?customer_id=7',
            $buttons[0]['url'],
            'The id must travel under the button\'s own idParam, not the form\'s.'
        );
    }

    public function testButtonIsDroppedForARoleThatCouldNotUseIt(): void
    {
        $block = $this->buildBlock(entityId: '7', allowed: false);

        $this->assertSame([], $block->getCustomButtons());
    }

    public function testButtonIsDroppedWhileTheRecordDoesNotExistYet(): void
    {
        $block = $this->buildBlock(entityId: null, allowed: true);

        $this->assertSame([], $block->getCustomButtons());
    }

    private function buildBlock(?string $entityId, bool $allowed): EavForm
    {
        $request = $this->createStub(RequestInterface::class);
        $request->method('getParam')->willReturnCallback(
            static fn (string $key, mixed $default = null): mixed => $key === 'id' ? $entityId : $default
        );

        $url = $this->createStub(UrlInterface::class);
        $url->method('getUrl')->willReturnCallback(
            static function (string $route, array $params = []): string {
                return $params === [] ? $route : $route . '?' . http_build_query($params);
            }
        );

        $authorization = $this->createStub(AuthorizationInterface::class);
        $authorization->method('isAllowed')->willReturn($allowed);

        $context = $this->createStub(Context::class);
        $context->method('getRequest')->willReturn($request);
        $context->method('getUrlBuilder')->willReturn($url);

        $definitionResolver = $this->createStub(DefinitionResolverInterface::class);
        $definitionResolver->method('resolve')->willReturn(self::DEFINITION);

        return (new UnitObjectManagerHelper($this))->getObject(EavForm::class, [
            'context' => $context,
            'definitionResolver' => $definitionResolver,
            'customButtonResolver' => new CustomButtonResolver(
                $url,
                $authorization,
                $this->createStub(ScopeConfigInterface::class)
            ),
            'data' => ['form_id' => 'customer_edit'],
        ]);
    }
}
