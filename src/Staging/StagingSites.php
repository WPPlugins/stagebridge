<?php
/**
 * Staging sites of this live site, for screens that list them.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging;

use StageBridge\Admin\Access;
use StageBridge\Admin\Admin;
use StageBridge\Deploy\DeploymentService;
use StageBridge\Deploy\Refusal;
use StageBridge\Kernel\Jobs\Job;
use StageBridge\Kernel\Jobs\JobStatus;
use StageBridge\Kernel\Recovery\Rollback;
use StageBridge\Kernel\Storage\WpdbJobStore;

defined( 'ABSPATH' ) || exit;

/**
 * Community's answer to Contracts\StagingSites (contract 1.6).
 *
 * It reads live's pairs table and its open jobs, and nothing on any staging site.
 */
final class StagingSites implements \StageBridge\Contracts\StagingSites {

	/**
	 * Staging service of this live site.
	 *
	 * @var StagingService
	 */
	private $staging;

	/**
	 * Job store.
	 *
	 * @var WpdbJobStore
	 */
	private $jobs;

	/**
	 * Builds the deployment service on first use.
	 *
	 * @var callable(): DeploymentService
	 */
	private $deployments;

	/**
	 * Constructor.
	 *
	 * @param StagingService                $staging     Staging service.
	 * @param WpdbJobStore                  $jobs        Job store.
	 * @param callable(): DeploymentService $deployments Deployment service, built on first use.
	 */
	public function __construct( StagingService $staging, WpdbJobStore $jobs, callable $deployments ) {
		$this->staging     = $staging;
		$this->jobs        = $jobs;
		$this->deployments = $deployments;
	}

	/**
	 * Staging sites of this live site, oldest first.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function sites(): array {
		$pairs = $this->pairs();
		if ( array() === $pairs ) {
			return array();
		}
		// Two reads for every staging site together: the open jobs of each, and the removals under way.
		$open = array();
		foreach ( $this->jobs->latest( array_merge( DeploymentService::JOB_TYPES, array( Rollback::JOB_TYPE ) ), DeploymentService::OPEN, 0, 50 ) as $job ) {
			$open[ $job->pair_id ] = $open[ $job->pair_id ] ?? $job;
		}
		// Being removed, or a removal that stopped half way (as StagingService::removal_blocks() says): the newest
		// removal of each staging site, open or failed.
		$removing = array();
		foreach ( $this->jobs->latest( array( StagingService::JOB_REMOVE ), array_merge( DeploymentService::OPEN, array( JobStatus::FAILED, JobStatus::COMPLETED ) ), 0, 50 ) as $job ) {
			if ( ! isset( $removing[ $job->pair_id ] ) ) {
				$removing[ $job->pair_id ] = JobStatus::COMPLETED !== $job->status;
			}
		}
		$sites = array();
		foreach ( $pairs as $pair ) {
			$job     = $open[ $pair->id ] ?? null;
			$sites[] = array(
				'id'         => $pair->id,
				'uuid'       => $pair->pair_uuid,
				'name'       => self::pair_name( $pair ),
				'label'      => $pair->label,
				'url'        => $pair->peer_url,
				'topology'   => $pair->topology,
				'database'   => (string) ( $pair->security_meta['target']['database'] ?? '' ),
				'status'     => $pair->status,
				'created_at' => $pair->created_at,
				'removing'   => ! empty( $removing[ $pair->id ] ),
				'open_job'   => null === $job ? null : self::job_summary( $job ),
			);
		}
		return $sites;
	}

	/**
	 * The name people see, also for a removed staging site.
	 *
	 * @param int $pair_id Pair ID.
	 */
	public function name( int $pair_id ): string {
		foreach ( $this->pairs() as $pair ) {
			if ( $pair->id === $pair_id ) {
				return self::pair_name( $pair );
			}
		}
		// A removed staging site: its removal kept where it was.
		if ( $pair_id > 0 ) {
			foreach ( $this->jobs->latest( array( StagingService::JOB_REMOVE ), array(), $pair_id, 1 ) as $removal ) {
				$target = (array) ( $removal->scope['target'] ?? array() );
				// The name it had on live when it was removed. A removal from before names kept the first name.
				$named = array_key_exists( 'name', $removal->scope ) ? $removal->scope['name'] : ( $target['label'] ?? null );
				$label = is_string( $named ) ? sanitize_text_field( $named ) : '';
				$url   = is_string( $target['url'] ?? null ) ? (string) $target['url'] : '';
				if ( '' !== $label ) {
					return $label;
				}
				if ( '' !== $url ) {
					return self::host( $url );
				}
			}
		}
		return __( 'Removed staging site', 'stagebridge' );
	}

	/**
	 * Rename one staging site on live. The staging site's own mirror row keeps its first name, which nothing shows.
	 *
	 * @param int    $pair_id Pair ID.
	 * @param string $label   New name.
	 * @throws Refusal Without both capabilities, or for a staging site that is not this live site's.
	 */
	public function rename( int $pair_id, string $label ): void {
		if ( ! Access::can_manage() ) {
			throw new Refusal( __( 'You are not allowed to change staging sites.', 'stagebridge' ), Refusal::FORBIDDEN ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		$pair = null;
		foreach ( $this->pairs() as $candidate ) {
			if ( $candidate->id === $pair_id ) {
				$pair = $candidate;
			}
		}
		if ( null === $pair ) {
			throw new Refusal( __( 'That staging site does not exist.', 'stagebridge' ), Refusal::NOT_FOUND ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		$label = trim( sanitize_text_field( $label ) );
		if ( function_exists( 'mb_substr' ) ) {
			$label = mb_substr( $label, 0, self::NAME_LENGTH );
		} else {
			$label = substr( $label, 0, self::NAME_LENGTH );
		}
		// Only the label column: a pull, push or removal ending at this moment keeps what it wrote. Fires stagebridge_pair_stored.
		$this->staging->rename_pair( $pair->id, trim( $label ) );
	}

	/**
	 * The job that makes live busy, or null.
	 *
	 * @return array<string, mixed>|null
	 */
	public function live_busy(): ?array {
		$job = ( $this->deployments )()->live_busy_job();
		if ( null === $job ) {
			return null;
		}
		return self::job_summary( $job ) + array(
			'pair_id' => $job->pair_id,
			'name'    => $job->pair_id > 0 ? $this->name( $job->pair_id ) : '',
		);
	}

	/**
	 * How many more staging sites may be made.
	 */
	public function room(): int {
		return max( 0, self::LIMIT - $this->staging->staging_site_count() );
	}

	/**
	 * Community's Remove button for one staging site.
	 *
	 * @param int    $pair_id    Pair ID.
	 * @param string $return_url Where the person lands after the removal.
	 */
	public function remove_button( int $pair_id, string $return_url ): string {
		$name   = $this->name( $pair_id );
		$return = wp_validate_redirect( $return_url, '' );
		return '<button type="button" class="sb-btn sb-btn-danger-quiet" data-stagebridge-remove="' . esc_attr( (string) $pair_id ) . '" data-name="' . esc_attr( $name ) . '"' . ( '' === $return ? '' : ' data-return="' . esc_url( $return ) . '"' ) . '>' . esc_html__( 'Remove', 'stagebridge' ) . Admin::context( $name ) . '</button>' . Admin::delete_files_button( $this->staging, $this->staging->stopped_removal( $pair_id ), $name, $return );
	}

	/**
	 * StageBridge Home showing one staging site.
	 *
	 * @param int $pair_id Pair ID.
	 */
	public function home_url( int $pair_id ): string {
		return Admin::url( Admin::PAGE_HOME, array( 'pair' => $pair_id ) );
	}

	/**
	 * One staging site's Reconnect on the Settings screen.
	 *
	 * @param int $pair_id Pair ID.
	 */
	public function reconnect_url( int $pair_id ): string {
		return Admin::url( Admin::PAGE_SETTINGS ) . '#stagebridge-reconnect-' . $pair_id;
	}

	/**
	 * Same host staging sites of this live site, oldest first.
	 *
	 * @return list<Pair>
	 */
	private function pairs(): array {
		$pairs = array();
		foreach ( $this->staging->pairs() as $pair ) {
			if ( Pair::ROLE_LIVE === $pair->role && $pair->same_host ) {
				$pairs[] = $pair;
			}
		}
		return $pairs;
	}

	/**
	 * What a screen needs to know of a job.
	 *
	 * @param Job $job Job.
	 * @return array{id: int, type: string, direction: string, status: string}
	 */
	private static function job_summary( Job $job ): array {
		return array(
			'id'        => $job->id,
			'type'      => $job->job_type,
			'direction' => $job->direction,
			'status'    => $job->status,
		);
	}

	/**
	 * The label, else the address without its scheme.
	 *
	 * @param Pair $pair Pair.
	 */
	private static function pair_name( Pair $pair ): string {
		return '' !== $pair->label ? $pair->label : self::host( $pair->peer_url );
	}

	/**
	 * Address without the scheme.
	 *
	 * @param string $url Address.
	 */
	private static function host( string $url ): string {
		return untrailingslashit( (string) preg_replace( '#^https?://#i', '', $url ) );
	}
}
