<?php
declare(strict_types=1);

namespace KramKit\CronQueueManager\Controller\Adminhtml\Replay;

use KramKit\CronQueueManager\Controller\Adminhtml\Dashboard\Index as Dashboard;
use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\ResultFactory;

class Index extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_CronQueueManager::replay';

    /**
     * @inheritdoc
     */
    protected function _isAllowed()
    {
        return parent::_isAllowed() && $this->_authorization->isAllowed(Dashboard::ADMIN_RESOURCE);
    }

    /**
     * @inheritdoc
     */
    public function execute()
    {
        /** @var \Magento\Backend\Model\View\Result\Page $page */
        $page = $this->resultFactory->create(ResultFactory::TYPE_PAGE);
        $page->setActiveMenu('KramKit_CronQueueManager::dashboard');
        $page->getConfig()->getTitle()->prepend(__('Targeted Queue Replay'));
        return $page;
    }
}
