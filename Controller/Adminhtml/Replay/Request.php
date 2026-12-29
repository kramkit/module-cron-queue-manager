<?php
declare(strict_types=1);

namespace KramKit\CronQueueManager\Controller\Adminhtml\Replay;

use KramKit\CronQueueManager\Controller\Adminhtml\Dashboard\Index as Dashboard;
use KramKit\CronQueueManager\Model\Replay\Manager;
use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Exception\LocalizedException;

class Request extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = Index::ADMIN_RESOURCE;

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
        return parent::_isAllowed() && $this->_authorization->isAllowed(Dashboard::ADMIN_RESOURCE);
    }

    /**
     * @inheritdoc
     */
    public function execute()
    {
        $request = $this->getRequest();
        try {
            $statusId = filter_var($request->getPostValue('status_id'), FILTER_VALIDATE_INT);
            $operationId = $request->getPostValue('operation_id');
            $token = $request->getPostValue('review_token');
            if (!$statusId || !is_string($operationId) || !is_string($token)
                || strlen($token) !== 64 || $request->getPostValue('confirm') !== '1'
            ) {
                throw new LocalizedException(
                    __('Review and confirm the exact failed delivery before requesting replay.')
                );
            }
            $id = $this->manager->request($statusId, $operationId, (int)$this->_auth->getUser()->getId(), $token);
            $this->messageManager->addNoticeMessage(__('Review the outcome of replay request #%1 in the audit.', $id));
        } catch (LocalizedException $exception) {
            $this->messageManager->addErrorMessage($exception->getMessage());
        } catch (\Throwable) {
            $this->messageManager->addErrorMessage(
                __('Could not confirm the replay. Check the audit before proceeding.')
            );
        }

        return $this->resultRedirectFactory->create()->setPath('kkcronqueue/replay/index');
    }
}
