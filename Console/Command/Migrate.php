<?php
declare(strict_types=1);

namespace KramKit\ProductLabels\Console\Command;

use KramKit\ProductLabels\Model\Migration;
use KramKit\ProductLabels\Model\Migration\Proxy as MigrationProxy;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class Migrate extends Command
{
    public function __construct(private readonly State $state, private readonly MigrationProxy $migration)
    {
        parent::__construct('kramkit:labels:migrate');
    }

    protected function configure(): void
    {
        $this->setDescription((string)__('Convert merchant SKU assignments into validated Product Labels JSON.'))
            ->addArgument('file', InputArgument::REQUIRED, (string)__('Local CSV file'))
            ->addOption('key-column', null, InputOption::VALUE_REQUIRED, (string)__('Campaign-key heading'), 'external_key')
            ->addOption('sku-column', null, InputOption::VALUE_REQUIRED, (string)__('SKU heading'), 'sku')
            ->addOption('operation-column', null, InputOption::VALUE_REQUIRED, (string)__('Operation heading'))
            ->addOption('assign-all', null, InputOption::VALUE_NONE, (string)__('Assign every SKU in a file without an operation column'));
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $file = (string)$input->getArgument('file');
            if (str_contains($file, '://') || preg_match('/[\x00-\x1f]/', $file)
                || !is_file($file) || !is_readable($file)
            ) {
                throw new LocalizedException(__('Choose a readable local CSV file.'));
            }
            $operation = $input->getOption('operation-column');
            $assignAll = (bool)$input->getOption('assign-all');
            if ($assignAll && $operation !== null) {
                throw new LocalizedException(__('Choose either an operation column or Assign all.'));
            }
            $csv = file_get_contents($file, false, null, 0, Migration::MAX_BYTES + 1);
            if ($csv === false) {
                throw new LocalizedException(__('The CSV file could not be read.'));
            }
            $this->state->setAreaCode(Area::AREA_ADMINHTML);
            $document = $this->migration->convert(
                $csv,
                (string)$input->getOption('key-column'),
                (string)$input->getOption('sku-column'),
                $assignAll ? null : ($operation ?? 'operation')
            );
            $output->writeln($document, OutputInterface::OUTPUT_RAW);
            return self::SUCCESS;
        } catch (LocalizedException $exception) {
            $error = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
            $error->writeln($exception->getMessage(), OutputInterface::OUTPUT_RAW);
            return self::FAILURE;
        }
    }
}
