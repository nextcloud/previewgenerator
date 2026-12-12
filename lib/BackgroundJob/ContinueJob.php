<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2016 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PreviewGenerator\BackgroundJob;

use OCA\PreviewGenerator\Exceptions\EncryptionEnabledException;
use OCA\PreviewGenerator\Service\ConfigService;
use OCA\PreviewGenerator\Service\JobStateService;
use OCA\PreviewGenerator\Service\PreGenerateService;
use OCA\PreviewGenerator\Support\PreviewLimiter\CountLimiter;
use OCA\PreviewGenerator\Support\PreviewLimiter\ExecutionTimeLimiter;
use OCA\PreviewGenerator\Support\PreviewLimiter\MultiLimiter;
use OCA\PreviewGenerator\Support\PreviewLimiter\PausedLimiter;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\BackgroundJob\QueuedJob;
use OCP\Server;
use Psr\Log\LoggerInterface;

/**
 * Burst worker started from the admin UI / occ.
 *
 * Runs one limited slice of the queue, then reschedules itself after a short
 * delay as long as work remains, the job is not paused and the background
 * job is not disabled. This keeps a 100k-file pre-warm moving even without a
 * dedicated system cron entry for `occ preview:pre-generate` — as long as
 * Nextcloud's own cron (cron.php) is invoked regularly (webcron/AJAX/cron).
 */
class ContinueJob extends QueuedJob {
	public const RESCHEDULE_DELAY = 30;

	public function __construct(
		ITimeFactory $time,
		private readonly PreGenerateService $preGenerateService,
		private readonly ConfigService $configService,
		private readonly JobStateService $jobState,
		private readonly LoggerInterface $logger,
	) {
		parent::__construct($time);
		$this->setAllowParallelRuns(false);
	}

	protected function run($argument): void {
		if ($this->configService->isBackgroundJobDisabled()) {
			return;
		}
		if ($this->jobState->isPaused()) {
			return;
		}
		if (!$this->encryptionServiceOk()) {
			return;
		}

		$limiters = [];
		$limiters[] = new PausedLimiter($this->jobState, 10);
		$maxPreviews = $this->configService->getMaxBackgroundJobPreviews();
		if ($maxPreviews > 0) {
			$limiters[] = new CountLimiter($maxPreviews);
		}
		$maxTime = $this->configService->getMaxBackgroundJobExecutionTime();
		if ($maxTime > 0) {
			// One burst should be shorter than the regular job slice.
			$burst = min($maxTime, 240);
			$limiters[] = new ExecutionTimeLimiter($this->time, $burst);
		}

		$this->preGenerateService->setLogger($this->logger);
		$this->preGenerateService->setLimiter(new MultiLimiter($limiters));
		try {
			$this->preGenerateService->preGenerate();
		} catch (EncryptionEnabledException $e) {
			return;
		}

		if ($this->jobState->isPaused()) {
			return;
		}
		if ($this->jobState->countQueued() > 0) {
			try {
				$jobList = Server::get(IJobList::class);
				$jobList->scheduleAfter(self::class, $this->time->getTime() + self::RESCHEDULE_DELAY);
			} catch (\Throwable $e) {
				$this->logger->debug('Could not reschedule ContinueJob: ' . $e->getMessage());
			}
		}
	}

	private function encryptionServiceOk(): bool {
		try {
			$encryption = Server::get(\OCA\PreviewGenerator\Service\EncryptionService::class);
			return $encryption->isCompatibleWithCurrentEncryption();
		} catch (\Throwable $e) {
			return true;
		}
	}
}
