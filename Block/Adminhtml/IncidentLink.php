<?php
declare(strict_types=1);

namespace KramKit\CronQueueManager\Block\Adminhtml;

use KramKit\CronQueueManager\Controller\Adminhtml\Dashboard\Index;
use Magento\Backend\Block\Template;

class IncidentLink extends Template
{
    /**
     * Keep the incident list reachable for readers whose role hides a parent menu.
     *
     * @return bool
     */
    public function isVisible(): bool
    {
        return $this->_authorization->isAllowed(Index::ADMIN_RESOURCE)
            && (!$this->_authorization->isAllowed('Magento_Backend::system')
                || !$this->_authorization->isAllowed('Magento_Backend::tools'));
    }
}
