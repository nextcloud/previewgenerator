<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PreviewGenerator\Service;

use OC\DB\Exceptions\DbalException;
use OCA\PreviewGenerator\Exceptions\EncryptionEnabledException;
use OCA\PreviewGenerator\SizeHelper;
use OCA\PreviewGenerator\Support\PreviewLimiter\PreviewLimiter;
use OCP\AppFramework\Db\TTransactional;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\Exception;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\File;
use OCP\Files\GenericFileException;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IPreview;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;

class PreGenerateService {
	use TTransactional;

	/* @return array{width: int, height: int, crop: bool} */
	private array $specifications;

	private ?LoggerInterface $logger = null;
	private ?PreviewLimiter $limiter = null;

	private int $processed = 0;
	private int $generated = 0;
	private int $failed = 0;
	private int $skipped = 0;

	public function __construct(
		private IRootFolder $rootFolder,
		private IUserManager $userManager,
		private IPreview $previewGenerator,
		private IConfig $config,
		private IDBConnection $connection,
		private EncryptionService $encryptionService,
		private ITimeFactory $time,
		private SizeHelper $sizeHelper,
		private NoMediaService $noMediaService,
		private ConfigService $configService,
		private JobStateService $jobState,
	) {
	}

	public function setLogger(LoggerInterface $logger): void {
		$this->logger = $logger;
	}

	public function setLimiter(PreviewLimiter $limiter): void {
		$this->limiter = $limiter;
	}

	/**
	 * @param ?int $limit Maximum files in this run (null = use limiter/config only)
	 * @param ?int $maxSeconds Maximum runtime in seconds (null = no extra limit)
	 * @throws EncryptionEnabledException If encryption is enabled without the master key.
	 *
	 * @return array{processed:int,generated:int,failed:int,skipped:int}
	 */
	public function preGenerate(?int $limit = null, ?int $maxSeconds = null): array {
		if (!$this->encryptionService->isCompatibleWithCurrentEncryption()) {
			throw new EncryptionEnabledException(EncryptionEnabledException::DEFAULT_MESSAGE);
		}

		$this->processed = 0;
		$this->generated = 0;
		$this->failed = 0;
		$this->skipped = 0;
		$startedAt = $this->time->getTime();

		if ($this->limiter) {
			$this->logger?->debug('Using limiter: ' . get_class($this->limiter));
		}

		$this->specifications = $this->sizeHelper->generateSpecifications();
		$this->logger?->debug('Specifications: ' . json_encode($this->specifications));

		$deadline = $maxSeconds !== null && $maxSeconds > 0
			? $startedAt + $maxSeconds
			: null;

		$this->startProcessing($limit, $deadline);

		$duration = max(0, $this->time->getTime() - $startedAt);
		$this->jobState->recordRun(
			$this->processed,
			$this->generated,
			$this->failed,
			$this->skipped,
			$duration,
		);

		return [
			'processed' => $this->processed,
			'generated' => $this->generated,
			'failed' => $this->failed,
			'skipped' => $this->skipped,
		];
	}

	private function startProcessing(?int $limit, ?int $deadline): void {
		while (true) {
			if ($limit !== null && $this->processed >= $limit) {
				break;
			}
			if ($deadline !== null && $this->time->getTime() >= $deadline) {
				break;
			}
			if ($this->jobState->isPaused()) {
				$this->logger?->info('Preview generation paused, stopping run');
				break;
			}
			// Limiter is checked per file inside the batch (see processUserRows),
			// so a batch can stop mid-way and put the rest back into the queue.

			$batchSize = $this->configService->getBatchSize();
			if ($limit !== null) {
				$batchSize = min($batchSize, max(1, $limit - $this->processed));
			}
			// When a limiter is present, the per-file check below bounds the run;
			// over-claiming is bounded by batch size and the rest is requeued.
			$rows = $this->claimBatch($batchSize);
			if ($rows === []) {
				break;
			}

			// Group by user so setupFS runs once per user per batch, not per file.
			$byUser = [];
			foreach ($rows as $row) {
				$byUser[(string)$row['uid']][] = $row;
			}

			$before = $this->processed;
			foreach ($byUser as $uid => $userRows) {
				if ($this->jobState->isPaused()) {
					$this->requeue($userRows);
					continue;
				}
				$this->processUserRows($uid, $userRows, $limit, $deadline);
				if ($limit !== null && $this->processed >= $limit) {
					break;
				}
				if ($deadline !== null && $this->time->getTime() >= $deadline) {
					break;
				}
			}
			// Avoid an infinite loop when the limiter/paused requeues everything.
			if ($this->processed === $before) {
				break;
			}
		}
	}

	/**
	 * Atomically claim up to $batchSize rows: select + delete in one transaction
	 * so parallel workers never process the same file twice.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function claimBatch(int $batchSize): array {
		return $this->atomic(function () use ($batchSize) {
			$qb = $this->connection->getQueryBuilder();
			$qb->select('*')
				->from('preview_generation')
				->orderBy('id')
				->setMaxResults($batchSize);
			$result = $qb->executeQuery();
			$rows = $result->fetchAll();
			$result->closeCursor();

			if ($rows === []) {
				return [];
			}

			$ids = array_map(static fn ($row) => (int)$row['id'], $rows);
			$qb = $this->connection->getQueryBuilder();
			$qb->delete('preview_generation')
				->where($qb->expr()->in(
					'id',
					$qb->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY),
				));
			$qb->executeStatement();

			return $rows;
		}, $this->connection) ?? [];
	}

	/**
	 * Put rows back that were claimed but not processed (pause/limit hit while
	 * waiting for this user). Keeps ordering roughly (new ids at the end).
	 *
	 * @param array<int, array<string, mixed>> $rows
	 */
	private function requeue(array $rows): void {
		if ($rows === []) {
			return;
		}
		try {
			foreach ($rows as $row) {
				$qb = $this->connection->getQueryBuilder();
				$qb->insert('preview_generation')
					->setValue('uid', $qb->createNamedParameter((string)$row['uid']))
					->setValue('file_id', $qb->createNamedParameter((int)$row['file_id'], IQueryBuilder::PARAM_INT))
					->setValue('queued_at', $qb->createNamedParameter((int)($row['queued_at'] ?? $this->time->getTime()), IQueryBuilder::PARAM_INT));
				$qb->executeStatement();
			}
		} catch (\Throwable $e) {
			// Unique index race with a concurrent insert is fine: the file is queued once.
			$this->logger?->debug('Requeue skipped for some rows: ' . $e->getMessage());
		}
	}

	/**
	 * @param array<int, array<string, mixed>> $rows
	 */
	private function processUserRows(string $uid, array $rows, ?int $limit, ?int $deadline): void {
		$user = $this->userManager->get($uid);
		if ($user === null) {
			$this->skipped += count($rows);
			$this->processed += count($rows);
			return;
		}

		\OC_Util::tearDownFS();
		\OC_Util::setupFS($uid);
		try {
			$userFolder = $this->rootFolder->getUserFolder($user->getUID());
			$userRoot = $userFolder->getParent();
		} catch (NotFoundException $e) {
			$this->skipped += count($rows);
			$this->processed += count($rows);
			return;
		}

		$remaining = [];
		$stopped = false;
		foreach ($rows as $idx => $row) {
			if ($stopped) {
				$remaining[] = $row;
				continue;
			}
			if ($limit !== null && $this->processed >= $limit) {
				$stopped = true;
				$remaining[] = $row;
				continue;
			}
			if ($deadline !== null && $this->time->getTime() >= $deadline) {
				$stopped = true;
				$remaining[] = $row;
				continue;
			}
			if ($this->jobState->isPaused()) {
				$stopped = true;
				$remaining[] = $row;
				continue;
			}
			if ($this->limiter !== null && !$this->limiter->next()) {
				$stopped = true;
				$remaining[] = $row;
				continue;
			}
			$this->processRowInUser($row, $userRoot);
			if ($this->processed % 10 === 0) {
				$this->jobState->recordHeartbeat($this->processed, $this->generated);
			}
		}
		if ($remaining !== []) {
			$this->requeue($remaining);
		}
	}

	/**
	 * @param array<string, mixed> $row
	 * @param mixed $userRoot Folder of the user root
	 */
	private function processRowInUser(array $row, $userRoot): void {
		$this->processed++;
		$nodes = $userRoot->getById((int)$row['file_id']);
		if ($nodes === []) {
			$this->skipped++;
			return;
		}
		$node = $nodes[0];
		if (!$node instanceof File) {
			$this->skipped++;
			return;
		}
		$ok = $this->processFile($node);
		if ($ok) {
			$this->generated++;
		} else {
			// processFile already counted skipped/failed internally via return tri-state:
			// true = preview call succeeded, false = skipped or failed (already logged)
		}
	}

	/**
	 * @return bool true when generatePreviews succeeded, false when skipped/failed
	 */
	private function processFile(File $file): bool {
		try {
			$absPath = ltrim($file->getPath(), '/');
		} catch (\Throwable $e) {
			$this->skipped++;
			return false;
		}
		$pathComponents = explode('/', $absPath);
		if (isset($pathComponents[1]) && $pathComponents[1] === 'files_trashbin') {
			$this->skipped++;
			return false;
		}

		if ($this->noMediaService->hasNoMediaFile($file)) {
			$this->skipped++;
			return false;
		}

		if (!$this->previewGenerator->isMimeSupported($file->getMimeType())) {
			$this->skipped++;
			return false;
		}

		$this->logger?->debug('Generating previews for ' . $file->getPath());
		try {
			$this->previewGenerator->generatePreviews($file, $this->specifications);
			return true;
		} catch (NotFoundException $e) {
			$this->skipped++;
			return false;
		} catch (\InvalidArgumentException|GenericFileException $e) {
			$class = $e::class;
			$error = $e->getMessage();
			$this->logger?->error("{$class}: {$error}");
			$this->failed++;
			return false;
		} catch (DbalException $e) {
			if ($e->getReason() !== Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				$this->failed++;
				$this->logger?->error('Preview generation failed for ' . $file->getPath() . ': ' . $e->getMessage());
				return false;
			}
			return true;
		} catch (\Throwable $e) {
			// One broken file (corrupt image, missing provider, ...) must not
			// abort a 100k-file run.
			$this->failed++;
			$this->logger?->error('Preview generation failed for ' . $file->getPath() . ': ' . $e->getMessage());
			return false;
		}
	}
}
