<?php
declare(strict_types=1);

namespace KramKit\CronQueueManager\Model\Incident;

use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\Mail\Template\TransportBuilder;
use Magento\Store\Model\Store;

class Email
{
    /**
     * @param TransportBuilder $builder
     * @param State $state
     */
    public function __construct(
        private readonly TransportBuilder $builder,
        private readonly State $state
    ) {
    }

    /**
     * Send the restricted event fields through the configured Magento transport.
     *
     * @param array $route
     * @param array $payload
     * @return string
     */
    public function send(array $route, array $payload): string
    {
        try {
            $this->state->emulateAreaCode(Area::AREA_ADMINHTML, function () use ($route, $payload): void {
                $this->builder->setTemplateIdentifier('kramkit_cron_queue_incident')
                    ->setTemplateOptions(['area' => Area::AREA_ADMINHTML, 'store' => Store::DEFAULT_STORE_ID])
                    ->setTemplateVars([
                        'incident_id' => $payload['incident_id'],
                        'event' => (string)($payload['event'] === 'opened' ? __('Opened') : __('Recovered')),
                        'kind' => $payload['kind'],
                        'workload' => $payload['workload'] ?? (string)__('See Magento Admin'),
                        'signal' => $payload['signal'],
                        'observed_at' => $payload['observed_at'],
                    ])
                    ->setFromByScope($route['sender'], Store::DEFAULT_STORE_ID)
                    ->addTo($route['recipient'])
                    ->getTransport()
                    ->sendMessage();
            });
            return 'sent';
        } catch (\Exception) {
            return 'mail';
        }
    }
}
