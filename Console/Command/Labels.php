<?php
declare(strict_types=1);

namespace KramKit\ProductLabels\Console\Command;

use KramKit\ProductLabels\Cron\Maintenance\Proxy as Maintenance;
use KramKit\ProductLabels\Model\Campaigns\Proxy as Campaigns;
use KramKit\ProductLabels\Model\Review\Proxy as Review;
use KramKit\ProductLabels\Model\Storage\Rebuild\Proxy as Rebuild;
use KramKit\ProductLabels\Model\Transfer\Proxy as Transfer;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class Labels extends Command
{
    public function __construct(
        private readonly State $state,
        private readonly Campaigns $campaigns,
        private readonly Review $review,
        private readonly Rebuild $rebuild,
        private readonly Transfer $transfer,
        private readonly Maintenance $maintenance
    ) {
        parent::__construct('kramkit:labels');
    }

    protected function configure(): void
    {
        $this->setDescription('Inspect, preview, synchronize and rebuild product label campaigns.')
            ->addArgument('operation', InputArgument::REQUIRED, 'audit, review, coverage, export, import, design-plan, reindex or inventory')
            ->addOption('store', null, InputOption::VALUE_REQUIRED, 'Store view ID', '1')
            ->addOption('group', null, InputOption::VALUE_REQUIRED, 'Customer group ID', '0')
            ->addOption('campaign', null, InputOption::VALUE_REQUIRED, 'Campaign ID', '0')
            ->addOption('target', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Target campaign ID for a design plan')
            ->addOption('surface', null, InputOption::VALUE_REQUIRED, 'Surface code', 'list')
            ->addOption('sku', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'SKU to inspect')
            ->addOption('reason', null, InputOption::VALUE_REQUIRED, 'Coverage reason code', '')
            ->addOption('offset', null, InputOption::VALUE_REQUIRED, 'Review row offset', '0')
            ->addOption('file', null, InputOption::VALUE_REQUIRED, 'JSON or CSV input file')
            ->addOption('apply', null, InputOption::VALUE_NONE, 'Apply the import as drafts');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $this->state->setAreaCode(Area::AREA_ADMINHTML);
            $store = (int)$input->getOption('store');
            $id = (int)$input->getOption('campaign');
            switch ($input->getArgument('operation')) {
                case 'audit':
                    $expected = [];
                    foreach ($this->campaigns->list() as $row) {
                        if ($row['status'] === 'active' && in_array($store, $row['live']['stores'], true)) {
                            $expected[$row['id']] = $row['live_revision'];
                        }
                    }
                    ksort($expected);
                    $actual = array_column($this->campaigns->active($store), 'revision', 'id');
                    $result = ['store' => $store, 'current' => $expected === $actual, 'revisions' => $actual];
                    break;
                case 'review':
                    $campaign = $this->campaigns->get($id);
                    $result = $this->review->compare($campaign['draft'], $id, [
                        'store' => $store, 'group' => (int)$input->getOption('group'),
                        'surface' => $input->getOption('surface')
                    ], $input->getOption('sku'), 100, (int)$input->getOption('offset'));
                    unset($result['token']);
                    break;
                case 'coverage':
                    $campaign = $this->campaigns->get($id);
                    [$draft, $scope] = $this->review->prepare($campaign['draft'], $id, [
                        'store' => $store, 'group' => (int)$input->getOption('group'),
                        'surface' => $input->getOption('surface')
                    ]);
                    $filter = (string)$input->getOption('reason');
                    $stream = fopen('php://temp', 'wb+');
                    $emit = static function (array $fields) use ($stream, $output): void {
                        $fields = array_map(static function ($field): string {
                            $text = (string)$field;
                            return preg_match('/\A[\s\p{Cc}]*[=+@-]|\A[\t\r\n]/u', $text) ? "'" . $text : $text;
                        }, $fields);
                        rewind($stream);
                        ftruncate($stream, 0);
                        fputcsv($stream, $fields, ',', '"', '', "\r\n");
                        rewind($stream);
                        $output->write(stream_get_contents($stream), false, OutputInterface::OUTPUT_RAW);
                    };
                    try {
                        $emit(['id','selected','sku','name','status','reason','change','before','after',
                            'winner','currency','regular','final']);
                        $this->review->scan($draft, $id, $scope, static function (
                            int $count,
                            int $offset,
                            array $rows
                        ) use ($emit, $filter): bool {
                            foreach ($rows as $row) {
                                if ($filter === '' || $row['reason'] === $filter) {
                                    $emit([$row['id'], $row['selected'], $row['sku'], $row['name'], $row['status'],
                                        $row['reason'], $row['change'], $row['before'], $row['after'], $row['winner_name'],
                                        $row['prices']['currency'] ?? '', $row['prices']['regular'] ?? '',
                                        $row['prices']['final'] ?? '']);
                                }
                            }
                            return true;
                        });
                    } finally {
                        fclose($stream);
                    }
                    return self::SUCCESS;
                case 'import':
                    $path = (string)$input->getOption('file');
                    if (!stream_is_local($path) || !is_file($path) || !is_readable($path)
                        || filesize($path) > Transfer::MAX_IMPORT_BYTES) {
                        throw new LocalizedException(__('Choose a readable local file of 2 MB or less.'));
                    }
                    $content = @file_get_contents($path, false, null, 0, Transfer::MAX_IMPORT_BYTES + 1);
                    if ($content === false || strlen($content) > Transfer::MAX_IMPORT_BYTES) {
                        throw new LocalizedException(__('Choose a readable local file of 2 MB or less.'));
                    }
                    $result = $this->transfer->import($content, (bool)$input->getOption('apply'), 'CLI');
                    break;
                case 'export':
                    $output->writeln($this->transfer->export($id ? [$id] : []), OutputInterface::OUTPUT_RAW);
                    return self::SUCCESS;
                case 'design-plan':
                    if ($input->getOption('apply')) {
                        throw new LocalizedException(__('Design plans are read-only. Omit --apply.'));
                    }
                    $plan = $this->transfer->designPlan($input->getOption('campaign'), $input->getOption('target'));
                    $output->writeln($plan, OutputInterface::OUTPUT_RAW);
                    return self::SUCCESS;
                case 'reindex':
                    $result = ['reindexed' => $this->rebuild->execute()];
                    break;
                case 'inventory':
                    $this->maintenance->refreshStock();
                    $result = ['message' => (string)__('Stock observation run ended. Check the application log for unavailable stores.')];
                    break;
                default:
                    throw new LocalizedException(__('Choose audit, review, coverage, export, import, design-plan, reindex or inventory.'));
            }
            $output->writeln(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                OutputInterface::OUTPUT_RAW);
            return ($result['current'] ?? true) ? self::SUCCESS : self::FAILURE;
        } catch (LocalizedException $e) {
            $output->writeln($e->getMessage(), OutputInterface::OUTPUT_RAW);
            return self::FAILURE;
        }
    }
}
