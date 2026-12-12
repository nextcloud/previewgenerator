<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2016 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PreviewGenerator\Command;

use OCA\PreviewGenerator\Exceptions\EncryptionEnabledException;
use OCA\PreviewGenerator\Service\SeedService;
use OCA\PreviewGenerator\Support\LoggerInterfaceToOutputAdapter;
use OCP\BackgroundJob\IJobList;
use OCA\PreviewGenerator\BackgroundJob\SeedJob;
use OCP\IConfig;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class Seed extends Command {
	public function __construct(
		private readonly SeedService $seedService,
		private readonly IJobList $jobList,
		private readonly IConfig $config,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this
			->setName('preview:seed')
			->setDescription('Queue previews for all files (optionally one user) without generating them now')
			->addArgument('user_id', InputArgument::OPTIONAL, 'User id (default: all users)')
			->addOption('schedule', null, InputOption::VALUE_NONE, 'Schedule as background job instead of running now');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$formatter = new TimestampFormatter($this->config, $output->getFormatter());
		$output->setFormatter($formatter);
		$userId = $input->getArgument('user_id');
		$userId = ($userId === null || $userId === '') ? null : (string)$userId;

		if ($input->getOption('schedule')) {
			$this->jobList->add(SeedJob::class, ['user_id' => $userId]);
			$output->writeln('Seed job scheduled' . ($userId !== null ? ' for user ' . $userId : '') . '.');
			return 0;
		}

		$this->seedService->setLogger(new LoggerInterfaceToOutputAdapter($output));
		try {
			$count = $this->seedService->seed($userId);
		} catch (EncryptionEnabledException $e) {
			$output->writeln('<error>' . EncryptionEnabledException::DEFAULT_MESSAGE . '</error>');
			return 1;
		}
		$output->writeln('Queued ' . $count . ' files for preview generation.');
		return 0;
	}
}
