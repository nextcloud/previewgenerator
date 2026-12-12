<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2016 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PreviewGenerator\BackgroundJob;

use OCA\PreviewGenerator\Exceptions\EncryptionEnabledException;
use OCA\PreviewGenerator\Service\EncryptionService;
use OCA\PreviewGenerator\Service\SeedService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\QueuedJob;
use Psr\Log\LoggerInterface;

/**
 * One-off job: fill the queue with all previewable files (optionally of one user).
 * Argument: ['user_id' => 'alice'|null]
 */
class SeedJob extends QueuedJob {
	public function __construct(
		ITimeFactory $time,
		private readonly SeedService $seedService,
		private readonly EncryptionService $encryptionService,
		private readonly LoggerInterface $logger,
	) {
		parent::__construct($time);
		$this->setAllowParallelRuns(false);
	}

	protected function run($argument): void {
		if (!$this->encryptionService->isCompatibleWithCurrentEncryption()) {
			$this->logger->warning(EncryptionEnabledException::DEFAULT_MESSAGE);
			return;
		}
		$userId = null;
		if (is_array($argument) && isset($argument['user_id'])) {
			$userId = (string)$argument['user_id'];
			if ($userId === '') {
				$userId = null;
			}
		}
		$this->seedService->setLogger($this->logger);
		$count = $this->seedService->seed($userId);
		$this->logger->info('PreviewGenerator seed finished, queued ' . $count . ' files');
	}
}
