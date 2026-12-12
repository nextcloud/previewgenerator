<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2016 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PreviewGenerator\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use OCP\Server;

class Version051700Date20261212090000 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();
		if (!$schema->hasTable('preview_generation')) {
			return $schema;
		}
		$table = $schema->getTable('preview_generation');
		if (!$table->hasIndex('pg_uid_file_idx')) {
			$table->addIndex(['uid', 'file_id'], 'pg_uid_file_idx');
		}
		if (!$table->hasIndex('pg_queued_at_idx')) {
			$table->addIndex(['queued_at'], 'pg_queued_at_idx');
		}
		return $schema;
	}

	#[Override]
	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		// Remove duplicate (uid, file_id) rows (keep the oldest) so future
		// inserts are cheap to guard against in PostWriteListener/SeedService.
		try {
			$connection = Server::get(IDBConnection::class);
			$qb = $connection->getQueryBuilder();
			$qb->select('uid', 'file_id', $qb->func()->count('*', 'cnt'))
				->from('preview_generation')
				->groupBy('uid', 'file_id')
				->having($qb->expr()->gt($qb->func()->count('*'), $qb->createNamedParameter(1)));
			$result = $qb->executeQuery();
			$dupes = $result->fetchAll();
			$result->closeCursor();
			foreach ($dupes as $dupe) {
				$del = $connection->getQueryBuilder();
				$del->select('id')
					->from('preview_generation')
					->where($del->expr()->andX(
						$del->expr()->eq('uid', $del->createNamedParameter($dupe['uid'])),
						$del->expr()->eq('file_id', $del->createNamedParameter((int)$dupe['file_id'])),
					))
					->orderBy('id', 'ASC');
				$keep = $del->executeQuery();
				$first = true;
				$toDelete = [];
				while (($row = $keep->fetch()) !== false) {
					if ($first) {
						$first = false;
						continue;
					}
					$toDelete[] = (int)$row['id'];
				}
				$keep->closeCursor();
				if ($toDelete !== []) {
					$delete = $connection->getQueryBuilder();
					$delete->delete('preview_generation')
						->where($delete->expr()->in('id', $delete->createNamedParameter($toDelete, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT_ARRAY)));
					$delete->executeStatement();
				}
			}
		} catch (\Throwable $e) {
			$output->warning('PreviewGenerator: duplicate cleanup skipped: ' . $e->getMessage());
		}
	}
}
