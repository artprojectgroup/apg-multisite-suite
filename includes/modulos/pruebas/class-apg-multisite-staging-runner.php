<?php
/**
 * Jobs of the stagings: create, compare, push, refresh and delete, in batches that can be
 * repeated, from the browser or from WP-Cron.
 *
 * @package APG_Multisite_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * A job lives in the data of its staging (data.job) and advances a few seconds per request,
 * under a lock: the progress window asks for the next batch, and WP-Cron goes on with it when
 * the window is closed. Each task has its own class that knows its steps:
 *
 * - create, delete: APG_Multisite_Staging_Creator;
 * - diff: APG_Multisite_Staging_Diff;
 * - push, refresh: APG_Multisite_Staging_Merge.
 */
class APG_Multisite_Staging_Runner {

	/**
	 * WP-Cron hook that goes on with a job.
	 */
	const CRON_HOOK = 'apg_multisite_staging_run';

	/**
	 * Seconds of work per request.
	 */
	const TIME_BUDGET = 5;

	/**
	 * Status of the staging while each task runs.
	 */
	const TASK_STATUS = array(
		'create'  => 'creating',
		'push'    => 'pushing',
		'refresh' => 'refreshing',
		'orders'  => 'refreshing',
		'delete'  => 'deleting',
		'reset'   => 'creating',
	);

	/**
	 * Hooks the background runs.
	 */
	public static function register() {
		add_action( self::CRON_HOOK, array( __CLASS__, 'run_from_cron' ) );
	}

	/**
	 * Class that runs the steps of a task.
	 *
	 * @param string      $task    Task.
	 * @param object|null $staging Staging (the whole network has its own class).
	 * @return string
	 */
	public static function handler( $task, $staging = null ) {
		// The free version only creates, resets and deletes: compare, push and refresh are Pro.
		return 'APG_Multisite_Staging_Creator';
	}

	/**
	 * Starts a task on a staging. A running task of the same staging is never replaced.
	 *
	 * @param int    $staging_id Staging.
	 * @param string $task       create|diff|push|refresh|delete.
	 * @param array  $job        First values of the job (step, and what the task needs).
	 * @return array|WP_Error The job.
	 */
	public static function start( $staging_id, $task, array $job = array() ) {
		$staging = APG_Multisite_Staging_Store::get( $staging_id );
		if ( ! $staging ) {
			return new WP_Error( 'staging', __( 'The test environment does not exist.', 'apg-multisite-suite' ) );
		}
		if ( self::running( $staging ) ) {
			return new WP_Error( 'busy', __( 'The test environment is busy with another task. Wait until it ends.', 'apg-multisite-suite' ) );
		}
		// Another APG plugin writing in the same production (its own push, a restore).
		$neighbour = APG_Multisite_Staging_Neighbours::can_write( $staging, $task );
		if ( is_wp_error( $neighbour ) ) {
			return $neighbour;
		}

		$job     = array_merge(
			array(
				'task'     => $task,
				'step'     => '',
				'started'  => time(),
				'user'     => get_current_user_id(),
				'total'    => 0,
				'done'     => 0,
				'message'  => '',
				'error'    => '',
				'requests' => 0,
			),
			$job
		);
		$handler = self::handler( $task, $staging );
		$job     = $handler::prepare( $staging, $job );
		if ( is_wp_error( $job ) ) {
			return $job;
		}
		$job['task'] = $task;

		$fields = array( 'data' => array( 'job' => $job ) );
		if ( isset( self::TASK_STATUS[ $task ] ) ) {
			$fields['status'] = self::TASK_STATUS[ $task ];
		}
		APG_Multisite_Staging_Store::update( $staging_id, $fields );
		// The task of a site inside a task of the whole network is driven by that one alone.
		if ( empty( $job['parent'] ) ) {
			self::schedule( $staging_id );
		}

		return $job;
	}

	/**
	 * Whether a staging has a task running.
	 *
	 * @param object $staging Staging.
	 * @return bool
	 */
	public static function running( $staging ) {
		$job = isset( $staging->data['job'] ) ? (array) $staging->data['job'] : array();
		return ! empty( $job['step'] ) && 'done' !== $job['step'] && empty( $job['error'] );
	}

	/**
	 * Advances the job of a staging for a few seconds, if no other request is advancing it.
	 *
	 * @param int $staging_id Staging.
	 * @return array The job, with busy = true when another request holds it.
	 */
	public static function advance( $staging_id ) {
		$staging_id = (int) $staging_id;
		$lock       = 'apg_multisite_staging_' . $staging_id;
		if ( ! APG_Multisite_Clone_Jobs::get_lock( $lock, 0 ) ) {
			$staging = APG_Multisite_Staging_Store::get( $staging_id );
			$job     = $staging && isset( $staging->data['job'] ) ? (array) $staging->data['job'] : array();
			return array_merge( $job, array( 'busy' => true ) );
		}

		$staging = APG_Multisite_Staging_Store::get( $staging_id );
		$job     = $staging && isset( $staging->data['job'] ) ? (array) $staging->data['job'] : array();
		if ( $staging && ! empty( $job['parent'] ) && self::running( $staging ) ) {
			// Driven by the task of the whole network: never advanced twice at once.
			APG_Multisite_Clone_Jobs::release_lock( $lock );
			return array_merge( $job, array( 'busy' => true ) );
		}
		if ( ! $staging || ! self::running( $staging ) ) {
			APG_Multisite_Clone_Jobs::release_lock( $lock );
			return $job ? $job : array(
				'step'  => 'done',
				'error' => __( 'The test environment does not exist.', 'apg-multisite-suite' ),
			);
		}

		// The next run is scheduled before working: if this one dies, the job is not left alone.
		self::schedule( $staging_id );
		@set_time_limit( 120 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged,WordPress.PHP.NoSilencedErrors.Discouraged -- Long step; some hosts forbid raising the limit, and then the step goes on with theirs.
		$handler = self::handler( $job['task'], $staging );
		$started = microtime( true );
		// The journal of production does not note what the job itself writes.
		do {
			$job = $handler::step( $staging, $job );
			APG_Multisite_Staging_Store::update( $staging_id, array( 'data' => array( 'job' => $job ) ) );
			$staging = APG_Multisite_Staging_Store::get( $staging_id );
		} while ( $staging && 'done' !== $job['step'] && '' === (string) $job['error'] && microtime( true ) - $started < self::TIME_BUDGET );

		++$job['requests'];
		if ( $staging && ( 'done' === $job['step'] || '' !== (string) $job['error'] ) ) {
			$job = $handler::finish( $staging, $job );
		}
		if ( APG_Multisite_Staging_Store::get( $staging_id ) ) {
			APG_Multisite_Staging_Store::update( $staging_id, array( 'data' => array( 'job' => $job ) ) );
		}
		APG_Multisite_Clone_Jobs::release_lock( $lock );

		if ( 'done' === $job['step'] || '' !== (string) $job['error'] ) {
			wp_clear_scheduled_hook( self::CRON_HOOK, array( $staging_id ) );
			// A task that asked for another one after it (compare, then refresh).
			if ( 'done' === $job['step'] && '' === (string) $job['error'] && ! empty( $job['then'] ) ) {
				$next = self::start( $staging_id, (string) $job['then'] );
				if ( is_wp_error( $next ) ) {
					$job['error'] = $next->get_error_message();
				} else {
					$job = $next;
				}
			}
		}

		return $job;
	}

	/**
	 * Runs a whole job in this request, for WP-CLI and the tests.
	 *
	 * @param int      $staging_id Staging.
	 * @param callable $tick       Called after each batch with the job.
	 * @return array The job.
	 */
	public static function run_all( $staging_id, $tick = null ) {
		do {
			$job = self::advance( $staging_id );
			if ( is_callable( $tick ) ) {
				call_user_func( $tick, $job );
			}
			if ( ! empty( $job['busy'] ) ) {
				sleep( 1 );
			}
		} while ( ( ! empty( $job['busy'] ) || ( 'done' !== $job['step'] && '' === (string) $job['error'] ) ) && APG_Multisite_Staging_Store::get( $staging_id ) );

		return $job;
	}

	/**
	 * Schedules the next background run of a job.
	 *
	 * @param int $staging_id Staging.
	 */
	public static function schedule( $staging_id ) {
		$args = array( (int) $staging_id );
		if ( ! wp_next_scheduled( self::CRON_HOOK, $args ) ) {
			wp_schedule_single_event( time() + 30, self::CRON_HOOK, $args );
		}
	}

	/**
	 * Background run of a job. WP-Cron callback.
	 *
	 * @param int $staging_id Staging.
	 */
	public static function run_from_cron( $staging_id ) {
		self::advance( (int) $staging_id );
	}

	/**
	 * Progress of a job for the progress window.
	 *
	 * @param array $job Job.
	 * @return array total, remaining, message, failed.
	 */
	public static function progress( array $job ) {
		// A staging that is gone answers with a job of only step and error.
		$job   = array_merge(
			array(
				'step'    => 'done',
				'total'   => 0,
				'done'    => 0,
				'message' => '',
				'error'   => '',
			),
			$job
		);
		$total = max( 1, (int) $job['total'] );
		$done  = min( $total, (int) $job['done'] );
		$over  = 'done' === $job['step'] || '' !== (string) $job['error'];

		return array(
			'total'     => $total,
			'remaining' => $over ? 0 : max( 1, $total - $done ),
			'message'   => '' !== (string) $job['error'] ? (string) $job['error'] : (string) $job['message'],
			'failed'    => '' !== (string) $job['error'],
		);
	}
}
