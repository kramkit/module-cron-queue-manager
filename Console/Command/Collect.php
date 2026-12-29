<?php
declare(strict_types=1);

namespace KramKit\CronQueueManager\Console\Command;

use KramKit\CronQueueManager\Model\Collector;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class Collect extends Command
{
    /**
     * @param Collector $collector
     */
    public function __construct(private readonly Collector $collector)
    {
        parent::__construct('kramkit:cron-queue:collect');
    }

    /**
     * @inheritdoc
     */
    protected function configure(): void
    {
        $this->setDescription('Poll approved brokers, record trends and process incident notifications once.');
    }

    /**
     * @inheritdoc
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $result = $this->collector->run();
            $output->writeln(json_encode($result, JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
            if (!empty($result['errors'])) {
                return 1;
            }
            $partial = $result['skipped'] || $result['broker']['failed'] || $result['broker']['skipped']
                || $result['notifications']['retried'] || $result['notifications']['failed']
                || $result['notifications']['cancelled'];
            return $partial ? 2 : 0;
        } catch (\Throwable) {
            $output->writeln('Collection failed. Check storage, lock services and deployment configuration.');
            return 1;
        }
    }
}
