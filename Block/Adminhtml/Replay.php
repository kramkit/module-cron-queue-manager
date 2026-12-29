<?php
declare(strict_types=1);

namespace KramKit\CronQueueManager\Block\Adminhtml;

use KramKit\CronQueueManager\Model\Replay\Manager;
use Magento\Backend\Block\Template;
use Magento\Framework\Exception\LocalizedException;

class Replay extends Template
{
    /**
     * @param Template\Context $context
     * @param Manager $manager
     * @param array $data
     */
    public function __construct(
        Template\Context $context,
        private readonly Manager $manager,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * Build the read-only review and audit view.
     *
     * @return array
     */
    public function screen(): array
    {
        $input = $this->getRequest()->getParam('status_id');
        $statusId = filter_var($input, FILTER_VALIDATE_INT);
        $result = [
            'enabled' => false, 'input' => $statusId ?: '', 'review' => null, 'error' => null,
            'recent' => [], 'candidates' => [],
        ];
        try {
            $result['enabled'] = $this->manager->enabled();
            $result['recent'] = $this->manager->recent();
            $result['candidates'] = $result['enabled'] ? $this->manager->candidates() : [];
            if ($result['enabled'] && $input !== null) {
                $result['review'] = $this->manager->preview($statusId ?: 0);
            }
        } catch (LocalizedException $exception) {
            $result['error'] = $exception->getMessage();
        } catch (\Throwable) {
            $result['error'] = __('Could not load verified replay evidence.');
        }
        return $result;
    }
}
