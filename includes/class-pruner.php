<?php
/**
 * Scheduled retention cleanup for expired revisions, orphan snapshots, and old scan logs.
 *
 * @package DiffTrace
 */

declare(strict_types=1);

namespace DiffTrace;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Prunes expired DiffTrace history while preserving each file's latest active baseline.
 */
final class Pruner {

	/**
	 * Minimum number of recent scan log rows kept for admin visibility.
	 */
	private const KEEP_RECENT_SCANS = 20;

	/**
	 * Settings service.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Repository service.
	 *
	 * @var Repository
	 */
	private Repository $repository;

	/**
	 * Constructor.
	 *
	 * @param Settings   $settings   Settings service.
	 * @param Repository $repository Repository service.
	 */
	public function __construct( Settings $settings, Repository $repository ) {
		$this->settings   = $settings;
		$this->repository = $repository;
	}

	/**
	 * Runs retention pruning across revisions, snapshots, and scan logs.
	 *
	 * @return array{
	 *     retention_days: int,
	 *     cutoff_utc: string,
	 *     revisions_deleted: int,
	 *     snapshots_deleted: int,
	 *     scans_deleted: int
	 * }
	 */
	public function run(): array {
		$retention_days = (int) $this->settings->get( 'retention_days', Settings::DEFAULT_RETENTION_DAYS );
		$retention_days = max( Settings::MIN_RETENTION_DAYS, min( Settings::MAX_RETENTION_DAYS, $retention_days ) );
		$cutoff_utc     = gmdate( 'Y-m-d H:i:s', time() - ( $retention_days * DAY_IN_SECONDS ) );

		$revisions_deleted = $this->repository->prune_expired_revisions( $cutoff_utc );
		$snapshots_deleted = $this->repository->prune_orphan_snapshots();
		$scans_deleted     = $this->repository->prune_old_scans( $cutoff_utc, self::KEEP_RECENT_SCANS );

		return array(
			'retention_days'    => $retention_days,
			'cutoff_utc'        => $cutoff_utc,
			'revisions_deleted' => $revisions_deleted,
			'snapshots_deleted' => $snapshots_deleted,
			'scans_deleted'     => $scans_deleted,
		);
	}
}
