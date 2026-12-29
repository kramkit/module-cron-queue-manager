<?php
declare(strict_types=1);

namespace KramKit\CronQueueManager\Controller\Adminhtml\Dashboard;

use KramKit\CronQueueManager\Model\Recovery;
use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Exception\LocalizedException;

class Recover extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_CronQueueManager::recover';

    /**
     * @param Action\Context $context
     * @param Recovery $recovery
     */
    public function __construct(Action\Context $context, private readonly Recovery $recovery)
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
        $id = filter_var($request->getPostValue('source_id'), FILTER_VALIDATE_INT);
        $code = $request->getPostValue('code');
        $hash = $request->getPostValue('definition');
        try {
            if (!$id || !is_string($code) || !is_string($hash) || $request->getPostValue('confirm') !== '1') {
                throw new LocalizedException(__('Review and confirm the missed run before scheduling a replacement.'));
            }
            $replacement = $this->recovery->request($id, $code, (int)$this->_auth->getUser()->getId(), $hash);
            $this->messageManager->addSuccessMessage(
                __('Replacement #%1 is pending for the next eligible Magento cron cycle.', $replacement)
            );
        } catch (LocalizedException $exception) {
            $this->messageManager->addErrorMessage($exception->getMessage());
        } catch (\Throwable) {
            $this->messageManager->addErrorMessage(
                __('Could not confirm the request. Check the recovery history before retrying.')
            );
        }
        return $this->resultRedirectFactory->create()
            ->setPath('kkcronqueue/dashboard/index', ['section' => 'requests']);
    }
}
