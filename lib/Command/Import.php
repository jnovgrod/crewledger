<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Command;

use OCA\CrewLedger\Service\SetupService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Loads companies, people and jobs from a JSON file. Safe to run again: rows are matched and updated.
 */
class Import extends Command {
	public function __construct(
		private SetupService $setup,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('crewledger:import')
			->setDescription('Load companies, people and jobs from a JSON file')
			->addArgument('file', InputArgument::REQUIRED, 'Path to the JSON file');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$path = (string)$input->getArgument('file');
		$data = json_decode((string)@file_get_contents($path), true);
		if (!is_array($data)) {
			$output->writeln('<error>Could not read JSON from ' . $path . '</error>');
			return 1;
		}
		$r = $this->setup->import($data, 'occ');
		$output->writeln("{$r['companies']} companies, {$r['people']} people, {$r['jobs']} jobs");
		foreach ($r['notes'] as $n) {
			$output->writeln('  note: ' . $n);
		}
		foreach ($r['errors'] as $e) {
			$output->writeln('<error>  ' . $e . '</error>');
		}
		return $r['errors'] === [] ? 0 : 1;
	}
}
