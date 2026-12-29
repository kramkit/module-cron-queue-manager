<?php
declare(strict_types=1);

namespace KramKit\CronQueueManager\Test\Unit;

use KramKit\CronQueueManager\Block\Adminhtml\IncidentLink;
use KramKit\CronQueueManager\Controller\Adminhtml\Dashboard\Index;
use KramKit\CronQueueManager\Controller\Adminhtml\Incident\Acknowledge;
use Magento\Framework\AuthorizationInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class IncidentPermissionsTest extends TestCase
{
    #[DataProvider('roles')]
    public function testMenuAccessAndAcknowledgementAreIndependent(array $grants, bool $link, bool $write): void
    {
        $acl = $this->createStub(AuthorizationInterface::class);
        $acl->method('isAllowed')->willReturnCallback(
            static fn (string $name): bool => in_array($name, $grants, true)
        );
        $shortcut = new class ($acl) extends IncidentLink {
            public function __construct(AuthorizationInterface $acl)
            {
                $this->_authorization = $acl;
            }
        };
        $action = new class ($acl) extends Acknowledge {
            public function __construct(AuthorizationInterface $acl)
            {
                $this->_authorization = $acl;
            }

            public function allowed(): bool
            {
                return $this->_isAllowed();
            }
        };

        self::assertSame($link, $shortcut->isVisible());
        self::assertSame($write, $action->allowed());
    }

    public static function roles(): array
    {
        $read = Index::ADMIN_RESOURCE;
        $write = Acknowledge::ADMIN_RESOURCE;
        $system = 'Magento_Backend::system';
        $tools = 'Magento_Backend::tools';
        return [
            'no access' => [[], false, false],
            'acknowledge only' => [[$write], false, false],
            'read without menu' => [[$read], true, false],
            'no tools' => [[$system, $read], true, false],
            'no system' => [[$tools, $read, $write], true, true],
            'menu reader' => [[$system, $tools, $read], false, false],
            'operator' => [[$system, $tools, $read, $write], false, true],
        ];
    }
}
