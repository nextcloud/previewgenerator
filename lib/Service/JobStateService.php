<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2016 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PreviewGenerator\Service;

use OCP\AppFramework\Services\IAppConfig;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\IMimeTypeLoader;
use OCP\IDBConnection;

/**
 * Persistent run state for the pre-generation queue.
 *
 * Stored as small app-config values (no extra table needed):
 * - job_paused (bool): cooperative pause flag, checked by workers.
 * - job_state (json): counters of the last / current runs and seed progress.
 */
class JobStateService {
	public const STATE_KEY = 'job_state';
	public const PAUSED_KEY = 'job_paused';

	public function __construct(
		private readonly IAppConfig $appConfig,
		private readonly IDBConnection $connection,
		private readonly ITimeFactory $time,
	) {
	}

	public function isPaused(): bool {
		return $this->appConfig->getAppValueBool(self::PAUSED_KEY, false);
	}

	public function setPaused(bool $paused): void {
		$this->appConfig->setAppValueBool(self::PAUSED_KEY, $paused);
	}

	/**
	 * @return array<string, mixed>
	 */
	public function getState(): array {
		$raw = $this->appConfig->getAppValueString(self::STATE_KEY, '');
		if ($raw === '') {
			return $this->defaultState();
		}
		$decoded = json_decode($raw, true);
		if (!is_array($decoded)) {
			return $this->defaultState();
		}
		return array_merge($this->defaultState(), $decoded);
	}

	/**
	 * @param array<string, mixed> $partial
	 */
	public function updateState(array $partial): void {
		$state = array_merge($this->getState(), $partial);
		$this->appConfig->setAppValueString(
			self::STATE_KEY,
			json_encode($state, JSON_THROW_ON_ERROR),
		);
	}

	public function recordRun(int $processed, int $generated, int $failed, int $skipped, int $durationSeconds): void {
		$state = $this->getState();
		// Empty polls (queue briefly empty / limiter already spent) must not
		// overwrite the last meaningful run with "0 processed in 0 seconds".
		if ($processed === 0 && (int)($state['last_processed'] ?? 0) > 0) {
			$state['total_processed'] = (int)($state['total_processed'] ?? 0) + $processed;
			$state['total_generated'] = (int)($state['total_generated'] ?? 0) + $generated;
			$state['total_failed'] = (int)($state['total_failed'] ?? 0) + $failed;
			$this->appConfig->setAppValueString(
				self::STATE_KEY,
				json_encode($state, JSON_THROW_ON_ERROR),
			);
			return;
		}
		$state['last_processed'] = $processed;
		$state['last_generated'] = $generated;
		$state['last_failed'] = $failed;
		$state['last_skipped'] = $skipped;
		$state['last_duration'] = $durationSeconds;
		$state['last_run_at'] = $this->time->getTime();
		$state['total_processed'] = (int)($state['total_processed'] ?? 0) + $processed;
		$state['total_generated'] = (int)($state['total_generated'] ?? 0) + $generated;
		$state['total_failed'] = (int)($state['total_failed'] ?? 0) + $failed;
		$this->appConfig->setAppValueString(
			self::STATE_KEY,
			json_encode($state, JSON_THROW_ON_ERROR),
		);
	}

	/**
	 * Live heartbeat: written by a worker while it processes files.
	 */
	public function recordHeartbeat(int $processedInRun, int $generatedInRun): void {
		$this->updateState([
			'heartbeat_at' => $this->time->getTime(),
			'heartbeat_processed' => $processedInRun,
			'heartbeat_generated' => $generatedInRun,
		]);
	}

	public function beginSeed(string $scope): void {
		$this->updateState([
			'seed_active' => true,
			'seed_scope' => $scope,
			'seed_total' => 0,
			'seed_done' => 0,
			'seed_started_at' => $this->time->getTime(),
			'seed_finished_at' => null,
		]);
	}

	public function seedProgress(int $done, ?int $total = null): void {
		$partial = ['seed_done' => $done, 'seed_active' => true];
		if ($total !== null) {
			$partial['seed_total'] = $total;
		}
		$this->updateState($partial);
	}

	public function finishSeed(): void {
		$this->updateState([
			'seed_active' => false,
			'seed_finished_at' => $this->time->getTime(),
		]);
	}

	public function countQueued(): int {
		$qb = $this->connection->getQueryBuilder();
		$qb->select($qb->func()->count('*'))
			->from('preview_generation');
		$result = $qb->executeQuery();
		$count = (int)$result->fetchOne();
		$result->closeCursor();
		return $count;
	}

	/**
	 * Number of queue entries older than the given age (seconds).
	 */
	public function countQueuedOlderThan(int $ageSeconds): int {
		$qb = $this->connection->getQueryBuilder();
		$qb->select($qb->func()->count('*'))
			->from('preview_generation')
			->where(
				$qb->expr()->andX(
					$qb->expr()->isNotNull('queued_at'),
					$qb->expr()->lt(
						'queued_at',
						$qb->createNamedParameter(
							$this->time->getTime() - $ageSeconds,
							IQueryBuilder::PARAM_INT,
						),
						IQueryBuilder::PARAM_INT,
					),
				),
			);
		$result = $qb->executeQuery();
		$count = (int)$result->fetchOne();
		$result->closeCursor();
		return $count;
	}

	public function oldestQueuedAt(): ?int {
		$qb = $this->connection->getQueryBuilder();
		$qb->select('queued_at')
			->from('preview_generation')
			->orderBy('queued_at', 'ASC')
			->setMaxResults(1);
		$result = $qb->executeQuery();
		$value = $result->fetchOne();
		$result->closeCursor();
		if ($value === false || $value === null || $value === '') {
			return null;
		}
		return (int)$value;
	}

	/**
	 * Files that already have at least one preview.
	 * COUNT(DISTINCT file_id) counts files, not preview rows.
	 * No quoted "*PREFIX*" table name: MariaDB/MySQL reject it in raw SQL.
	 * Nextcloud replaces *PREFIX* in executeQuery() on its own.
	 */
	public function countPreviewsReady(): int {
		try {
			$result = $this->connection->executeQuery(
				'SELECT COUNT(DISTINCT file_id) FROM *PREFIX*previews',
			);
			$count = (int)$result->fetchOne();
			$result->closeCursor();
			return $count;
		} catch (\Throwable $e) {
			return 0;
		}
	}

	/**
	 * Count image files in filecache without a preview.
	 * filecache.mimetype is an integer id in this server version (see
	 * oc_mimetypes), not text like 'image/jpeg'.
	 *
	 * @param list<int> $mimeIds Image mime type ids, empty = no mime filter
	 */
	private function countNeededFallback(array $mimeIds): int {
		try {
			$qb = $this->connection->getQueryBuilder();
			$qb->select($qb->func()->count('f.fileid'))
				->from('filecache', 'f')
				->leftJoin('f', 'previews', 'p', 'p.file_id = f.fileid');
			$conditions = [
				$qb->expr()->isNull('p.file_id'),
			];
			if ($mimeIds !== []) {
				$conditions[] = $qb->expr()->in('f.mimetype', $qb->createNamedParameter($mimeIds, IQueryBuilder::PARAM_INT_ARRAY));
			}
			$qb->where($qb->expr()->andX(...$conditions));
			$result = $qb->executeQuery();
			$count = (int)$result->fetchOne();
			$result->closeCursor();
			return max(0, $count - $this->countQueued());
		} catch (\Throwable $e) {
			return 0;
		}
	}

	/**
	 * Previewable image files that have no preview and are not queued.
	 * filecache.mimetype stores an integer id (this server version), so we
	 * resolve image/* ids from oc_mimetypes first.
	 */
	public function countPreviewsNeeded(): int {
		$ids = $this->imageMimeTypeIds();
		if ($ids === []) {
			return $this->countNeededFallback([]);
		}
		return $this->countNeededFallback($ids);
	}

	/**
	 * Ids of all mimetypes starting with "image/" from the oc_mimetypes table.
	 * filecache.mimetype is an integer id in this server version, not text.
	 *
	 * @return list<int>
	 */
	private function imageMimeTypeIds(): array {
		try {
			$loader = \OC::$server->get(IMimeTypeLoader::class);
			$qb = $this->connection->getQueryBuilder();
			$qb->select('id', 'mimetype')
				->from('mimetypes');
			$result = $qb->executeQuery();
			$ids = [];
			while ($row = $result->fetch()) {
				$mime = $row['mimetype'] ?? '';
				if (str_starts_with((string)$mime, 'image/')) {
					$ids[] = (int)$row['id'];
				}
			}
			$result->closeCursor();
			return $ids;
		} catch (\Throwable $e) {
			return [];
		}
	}

	/**
	 * Approximation for "currently generating": a run finished recently
	 * and the queue is not empty. The app has no per-file heartbeat.
	 *
	 * @return array{active: bool, last_run_at: ?int, seconds_since_last_run: ?int, rate_per_second: float}
	 */
	public function generatingNow(): array {
		$state = $this->getState();
		$lastRunAt = $state['last_run_at'] ?? null;
		$heartbeatAt = $state['heartbeat_at'] ?? null;
		$duration = (int)($state['last_duration'] ?? 0);
		$processed = (int)($state['last_processed'] ?? 0);
		$rate = ($duration > 0 && $processed > 0) ? $processed / $duration : 0.0;
		$now = $this->time->getTime();
		$sinceRun = $lastRunAt !== null ? $now - (int)$lastRunAt : null;
		$sinceHeartbeat = $heartbeatAt !== null ? $now - (int)$heartbeatAt : null;
		// A recent heartbeat is the live signal. The finished-run signal is
		// kept only as a fallback for older workers without heartbeat.
		$active = $this->countQueued() > 0
			&& !$this->isPaused()
			&& (($sinceHeartbeat !== null && $sinceHeartbeat < 120)
				|| ($sinceRun !== null && $sinceRun < 120 && $processed > 0));
		return [
			'active' => $active,
			'last_run_at' => $lastRunAt !== null ? (int)$lastRunAt : null,
			'seconds_since_last_run' => $sinceRun,
			'rate_per_second' => round($rate, 3),
			'heartbeat_at' => $heartbeatAt !== null ? (int)$heartbeatAt : null,
			'seconds_since_heartbeat' => $sinceHeartbeat,
			'heartbeat_generated' => (int)($state['heartbeat_generated'] ?? 0),
		];
	}
	/**
	 * @return array<string, mixed>
	 */
	private function defaultState(): array {
		return [
			'last_processed' => 0,
			'last_generated' => 0,
			'last_failed' => 0,
			'last_skipped' => 0,
			'last_duration' => 0,
			'last_run_at' => null,
			'total_processed' => 0,
			'total_generated' => 0,
			'total_failed' => 0,
			'seed_active' => false,
			'seed_scope' => null,
			'seed_total' => 0,
			'seed_done' => 0,
			'seed_started_at' => null,
			'seed_finished_at' => null,
			'heartbeat_at' => null,
			'heartbeat_processed' => 0,
			'heartbeat_generated' => 0,
		];
	}
}
