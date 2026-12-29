<?php
declare(strict_types=1);

namespace KramKit\CronQueueManager\Controller\Adminhtml\Schedule;

use KramKit\CronQueueManager\Model\Schedule\Definitions;
use KramKit\CronQueueManager\Model\Schedule\Review;
use KramKit\CronQueueManager\Model\Schedule\ScheduleManager;
use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Data\Form\FormKey\Validator;
use Magento\Framework\Exception\LocalizedException;
use Throwable;

abstract class Change extends Action implements HttpPostActionInterface
{
    protected const OPERATION = '';

    /**
     * @param Action\Context $context
     * @param ScheduleManager $schedule
     * @param Review $review
     * @param Validator $formKey
     * @param Definitions $definitions
     */
    public function __construct(
        Action\Context $context,
        private readonly ScheduleManager $schedule,
        private readonly Review $review,
        private readonly Validator $formKey,
        private readonly Definitions $definitions
    ) {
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
        $input = $request->getPostValue('job');
        $code = is_string($input) && $this->definitions->validCode($input) ? $input : '';
        $token = $request->getPostValue('review');
        try {
            if ($code === '' || !is_string($token) || strlen($token) !== 32
                || !$this->formKey->validate($request) || $request->getPostValue('confirm') !== '1'
            ) {
                throw new LocalizedException(__('Review and confirm the proposed schedule change.'));
            }

            $review = $this->review->consume($token, $code, static::OPERATION);
            if ($review === null) {
                throw new LocalizedException(__('This review is unavailable. Preview the change again.'));
            }

            $this->schedule->apply($review, (int) $this->_auth->getUser()->getId(), time());
            $this->messageManager->addSuccessMessage(__('The scheduling change was saved and recorded.'));
        } catch (LocalizedException $exception) {
            $this->messageManager->addErrorMessage($exception->getMessage());
        } catch (Throwable) {
            $this->messageManager->addErrorMessage(
                __('Could not confirm the scheduling change. Check the action history before retrying.')
            );
        }

        return $this->resultRedirectFactory->create()->setPath('kkcronqueue/schedule/index', [
            '_query' => ['job' => $code],
        ]);
    }
}
