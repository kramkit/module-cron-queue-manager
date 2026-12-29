<?php
declare(strict_types=1);

namespace KramKit\CronQueueManager\Model\Schedule;

use Magento\Backend\Model\Auth\Session;
use Magento\Framework\Math\Random;

class Review
{
    private const SESSION_KEY = 'kramkit_cron_schedule_reviews';
    private const MAX_REVIEWS = 10;

    /**
     * @param Session $session
     * @param Random $random
     */
    public function __construct(private readonly Session $session, private readonly Random $random)
    {
    }

    /**
     * Bind an exact preview to this Admin session for one submission.
     *
     * @param array $preview
     * @return string
     */
    public function remember(array $preview): string
    {
        $reviews = (array) $this->session->getData(self::SESSION_KEY);
        $token = $this->random->getRandomString(32);
        $reviews[$token] = [
            'code' => $preview['code'],
            'action' => $preview['action'],
            'group' => $preview['group'],
            'requested_at' => $preview['requested_at'],
            'new_policy' => ['expression' => $preview['new_policy']['expression']],
            'signature' => $preview['signature'],
        ];
        $this->session->setData(self::SESSION_KEY, array_slice($reviews, -self::MAX_REVIEWS, null, true));
        return $token;
    }

    /**
     * Consume a preview only at its approved action and job.
     *
     * @param string $token
     * @param string $code
     * @param string $action
     * @return array|null
     */
    public function consume(string $token, string $code, string $action): ?array
    {
        $reviews = (array) $this->session->getData(self::SESSION_KEY);
        $review = $reviews[$token] ?? null;
        if ($review === null || $review['code'] !== $code || $review['action'] !== $action) {
            return null;
        }
        unset($reviews[$token]);
        $this->session->setData(self::SESSION_KEY, $reviews);
        return $review;
    }
}
