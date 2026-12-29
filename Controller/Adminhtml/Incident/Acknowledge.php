<?php
declare(strict_types=1);

namespace KramKit\CronQueueManager\Controller\Adminhtml\Incident;

use KramKit\CronQueueManager\Controller\Adminhtml\Dashboard\Index;
use KramKit\CronQueueManager\Model\Incident\Manager;
use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Exception\LocalizedException;

class Acknowledge extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_CronQueueManager::acknowledge';

    /**
     * @param Action\Context $context
     * @param Manager $manager
     */
    public function __construct(Action\Context $context, private readonly Manager $manager)
    {
        parent::__construct($context);
    }

    /**
     * @inheritdoc
     */
    protected function _isAllowed()
    {
        return parent::_isAllowed() && $this->_authorization->isAllowed(Index::ADMIN_RESOURCE);
    }

    /**
     * @inheritdoc
     */
    public function execute()
    {
        $request = $this->getRequest();
        $id = filter_var($request->getPostValue('incident_id'), FILTER_VALIDATE_INT);
        $reason = $request->getPostValue('reason');
        try {
            $key = $request->getPostValue('form_key');
            if (!$request->isPost() || !is_string($key) || $key !== $request->getParam('form_key')
                || !$this->_formKeyValidator->validate($request)
            ) {
                throw new LocalizedException(__('Refresh the incident list and try again.'));
            }
            $this->manager->acknowledge(
                $id ?: 0,
                (int)$this->_auth->getUser()->getId(),
                is_string($reason) ? $reason : ''
            );
            $this->messageManager->addSuccessMessage(__('Incident #%1 acknowledged.', $id));
        } catch (LocalizedException $exception) {
            $this->messageManager->addErrorMessage($exception->getMessage());
        } catch (\Throwable) {
            $this->messageManager->addErrorMessage(__('Could not confirm acknowledgement. Check the incident.'));
        }

        $query = [];
        $status = $request->getPostValue('incident_status');
        if (in_array($status, ['open', 'unacknowledged', 'acknowledged', 'recovered'], true)) {
            $query['incident_status'] = $status;
        }
        $page = filter_var($request->getPostValue('p'), FILTER_VALIDATE_INT);
        if ($page > 1) {
            $query['p'] = $page;
        }
        $search = $request->getPostValue('q');
        if (is_string($search) && $search !== '' && mb_check_encoding($search, 'UTF-8')) {
            $query['q'] = mb_substr($search, 0, 255, 'UTF-8');
        }
        return $this->resultRedirectFactory->create()
            ->setPath('kkcronqueue/dashboard/index', ['section' => 'incidents', '_query' => $query]);
    }
}
