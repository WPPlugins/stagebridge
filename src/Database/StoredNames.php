<?php
/**
 * Names of everything StageBridge 2.0 stores, for uninstall.
 *
 * @package StageBridge
 */

namespace StageBridge\Database;

use StageBridge\Deploy\SyncScope;
use StageBridge\Recovery\RecoverySettings;
use StageBridge\Staging\ChangeSignal;
use StageBridge\Staging\Configure\SafetyProfile;
use StageBridge\Staging\Configure\SafetyRefresher;
use StageBridge\Storage\ProtectedStorage;
use StageBridge\WordPress\Adapters\OptionAdapter;
use StageBridge\WordPress\Adapters\PluginStateAdapter;
use StageBridge\WordPress\PendingReferences;
use StageBridge\WordPress\PersonChanges;
use StageBridge\WordPress\PluginOwnership;

defined( 'ABSPATH' ) || exit;

/**
 * The options and working tables uninstall removes (Installer::uninstall()).
 *
 * Kept apart from Installer on purpose: these lists name constants of about 50 classes, and PHP loads every one
 * of them the first time any object of the class holding the lists is made. Installer is made on every request
 * to check the schema version, so the lists live here, where only uninstall reads them.
 */
final class StoredNames {

	/**
	 * Every fixed option StageBridge 2.0 writes. Uninstall deletes exactly these and DYNAMIC_OPTIONS.
	 */
	public const OPTIONS = array(
		Installer::VERSION_OPTION,
		ProtectedStorage::SECRET_OPTION,
		ProtectedStorage::CLOSED_OPTION,
		// The background check's switch, last Home visit, last seen staging change and ticket signing key.
		\StageBridge\Deploy\BackgroundCheck::ENABLED_OPTION,
		\StageBridge\Deploy\BackgroundCheck::HOME_OPTION,
		\StageBridge\Deploy\BackgroundCheck::SEEN_OPTION,
		\StageBridge\Deploy\BackgroundCheck::MATCH_OPTION,
		\StageBridge\Deploy\BackgroundCheck::PERMIT_OPTION,
		\StageBridge\Deploy\BackgroundCheck::CHAIN_OPTION,
		\StageBridge\Deploy\BackgroundCheck::HOME_PAIRS_OPTION,
		\StageBridge\Deploy\BackgroundCheck::HOME_SHOWN_OPTION,
		\StageBridge\Deploy\BackgroundCheck::TURN_OPTION,
		\StageBridge\Files\SwitchRecovery::OPTION,
		\StageBridge\Files\SwitchRecovery::ATTENTION,
		\StageBridge\Files\SwitchRecovery::RETIREMENT,
		\StageBridge\Files\SwitchRecovery::ORPHANS,
		\StageBridge\Files\SwitchRecovery::ORPHANS_DISMISSED,
		RecoverySettings::OPTION,
		TableSpace::REBUILT_OPTION,
		// Left by the old format if its reset never ran; the reset deletes it first.
		\StageBridge\Recovery\CheckpointReset::LEGACY_CAPS,
		// The format gate shared by the checkpoint and restore families (CheckpointReset::OPTION).
		\StageBridge\Recovery\StorageReset::OPTION,
		\StageBridge\Recovery\CheckpointReset::NOTICE,
		'stagebridge_restore_point_cleanup',
		// The last full restore of this site, which sets older baselines aside.
		\StageBridge\Recovery\RestoreMarker::OPTION,
		// The full restore that has not finished.
		\StageBridge\Recovery\OpenRestore::OPTION,
		\StageBridge\WordPress\AdapterRuntimeController::SWEEP_CLOCK,
		\StageBridge\Elementor\AfterChanges::PENDING,
		OptionAdapter::OPERATIONS_OPTION,
		PendingReferences::OPTION,
		SafetyProfile::OPTION,
		SyncScope::OPTION,
		\StageBridge\Deploy\IgnoredSelfChanges::OPTION,
		SafetyRefresher::BUILD_OPTION,
		\StageBridge\Staging\StagingService::GUARD_BUILD_OPTION,
		SafetyRefresher::OPTION,
		SafetyRefresher::PLUGIN_OPTION,
		\StageBridge\Staging\Configure\StagingCompanions::OPTION,
		ChangeSignal::OPTION,
		ChangeSignal::LIVE_OPTION,
		PluginOwnership::LEDGER_OPTION,
		PluginStateAdapter::ACTIVATING_OPTION,
		PersonChanges::OPTION,
		PersonChanges::UNCERTAIN_OPTION,
		// On a staging site: the secret shared with live.
		\StageBridge\Staging\PairLinkSecret::OPTION,
		// Where staging was, for the next Create staging: location only, never a secret.
		\StageBridge\Staging\StagingLocation::OPTION,
		// When staging was reconnected after a server move: dates and which details changed, never a secret or a folder.
		\StageBridge\Staging\Reconnect\ReconnectLog::OPTION,
		// Set while any job may run in the background with the tab closed.
		\StageBridge\Contracts\BackgroundJobs::ANY_OPTION,
		// The job whose cached pages are still being cleared.
		\StageBridge\Deploy\LiveCache::CLEARING_OPTION,
		\StageBridge\WordPress\DeferredTermCounts::OWED_OPTION,
	);

	/**
	 * Option names 2.0 writes with a variable part: prefix => regular expression of the rest.
	 *
	 * Uninstall deletes a row only when its whole name has this shape, so StageBridge 1.x
	 * options (stagebridge_staging_slug and the like) and other plugins' options stay. The one
	 * exception is the old grant prefix: every name the database takes to start with it goes
	 * (Installer::remove_old_grants()). A grant was an option only before schema version 10, so the options
	 * API added any such name since: a spelling the database matches to a grant name, or a name
	 * longer than option_name that the database cut short, maybe ending in spaces.
	 */
	public const DYNAMIC_OPTIONS = array(
		PersonChanges::SAVING_PREFIX                       => '[0-9a-f]{12}',
		\StageBridge\Deploy\BackgroundCheck::REPLACED_PREFIX => '[0-9]+',
		\StageBridge\Deploy\BackgroundCheck::HOME_PREFIX   => '[0-9]+',
		\StageBridge\Deploy\BackgroundCheck::PERMIT_PREFIX => '[0-9]+',
		\StageBridge\WordPress\AdapterRuntimeController::PREFIX => '[0-9a-f]{64}',
		\StageBridge\WooCommerce\ProductAdapter::CREATION_PREFIX => '[0-9a-f]{64}',
		\StageBridge\WooCommerce\AttributeAdapter::INTENT_PREFIX => '[0-9a-f]{64}',
		\StageBridge\WooCommerce\AttributeTermAdapter::INTENT_PREFIX => '[0-9a-f]{64}',
		\StageBridge\Staging\StagingLogin::OPTION_PREFIX   => '[0-9a-f]{32}',
		\StageBridge\Staging\CacheNotes::PREFIX            => '[0-9]{11}_[0-9a-f]{12}',
		'_transient_' . \StageBridge\Staging\StagingLogin::RATE_TRANSIENT => '[0-9]+',
		'_transient_timeout_' . \StageBridge\Staging\StagingLogin::RATE_TRANSIENT => '[0-9]+',
		'_transient_' . \StageBridge\Staging\StagingService::PROBE_PREFIX => '[0-9]+_[0-9a-f]{16}',
		'_transient_timeout_' . \StageBridge\Staging\StagingService::PROBE_PREFIX => '[0-9]+_[0-9a-f]{16}',
		'_transient_' . \StageBridge\Recovery\RecoveryService::KEPT_TRANSIENT => '[0-9]+',
		'_transient_timeout_' . \StageBridge\Recovery\RecoveryService::KEPT_TRANSIENT => '[0-9]+',
		'_transient_' . \StageBridge\Admin\LiveVersionNotice::RATE_TRANSIENT => '[0-9]+',
		'_transient_timeout_' . \StageBridge\Admin\LiveVersionNotice::RATE_TRANSIENT => '[0-9]+',
		// A person's permission for one job to run in the background, by job ID, before schema version 10.
		\StageBridge\Deploy\GrantGuard::PREFIX             => '[0-9]+',
	);

	/**
	 * Working tables 2.0 creates and drops itself, left only by crashed work: name after the
	 * site prefix => regular expression of the rest. They never hold the only copy of site data.
	 */
	public const WORKING_TABLES = array(
		\StageBridge\Deploy\PluginTables::TEMPORARY      => '[0-9a-f]{12}',
		\StageBridge\Recovery\LocalDatabase::REPLACEMENT => '[0-9a-f]{12}',
		\StageBridge\Recovery\LocalDatabase::RETIRED     => '[0-9a-f]{12}',
	);
}
