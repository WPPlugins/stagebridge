<?php
/**
 * The database a staging site will use, and why.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging\Database;

use StageBridge\Staging\Topology;

defined( 'ABSPATH' ) || exit;

/**
 * What the preflight decided about the staging database, for the Staging
 * screen. Holds no credentials, so it can be returned to the browser.
 */
final class DatabaseChoice {

	/**
	 * A separate database named after the live one already exists, is empty or StageBridge's own, and the live credentials reach it.
	 */
	public const EXISTING = 'existing';

	/**
	 * The live database user may create that separate database. It is created when staging is created.
	 */
	public const CREATE = 'create';

	/**
	 * No separate database can be used, so the live database with a table prefix.
	 */
	public const NO_ACCESS = 'no_access';

	/**
	 * The separate database holds tables StageBridge does not own, so the live database with a table prefix.
	 */
	public const NOT_EMPTY = 'not_empty';

	/**
	 * A separate database the person entered under Advanced.
	 */
	public const ADVANCED = 'advanced';

	/**
	 * The live database with a table prefix, chosen under Advanced.
	 */
	public const MANUAL_PREFIX = 'manual_prefix';

	/**
	 * Separate database or table prefix.
	 *
	 * @var string
	 */
	private $mode;

	/**
	 * One of the reason constants.
	 *
	 * @var string
	 */
	private $reason;

	/**
	 * Separate database name, empty for a table prefix.
	 *
	 * @var string
	 */
	private $db_name;

	/**
	 * Table prefix.
	 *
	 * @var string
	 */
	private $prefix;

	/**
	 * Prefixes passed over because live settings or user data already use them.
	 *
	 * @var list<string>
	 */
	private $skipped;

	/**
	 * The first thing found using a prefix that was passed over.
	 *
	 * @var array{prefix?: string, kind?: string, name?: string}
	 */
	private $found;

	/**
	 * Constructor.
	 *
	 * @param string                                               $mode    Topology::DATABASE_SEPARATE or Topology::DATABASE_PREFIX.
	 * @param string                                               $reason  One of the reason constants.
	 * @param string                                               $db_name Separate database name, empty for a table prefix.
	 * @param string                                               $prefix  Table prefix.
	 * @param string[]                                             $skipped Prefixes passed over because live names already use them.
	 * @param array{prefix?: string, kind?: string, name?: string} $found The first thing found using a prefix that was passed over.
	 */
	public function __construct( string $mode, string $reason, string $db_name, string $prefix, array $skipped = array(), array $found = array() ) {
		$this->mode    = $mode;
		$this->reason  = $reason;
		$this->db_name = $db_name;
		$this->prefix  = $prefix;
		$this->skipped = $skipped;
		$this->found   = $found;
	}

	/**
	 * Prefixes passed over because live settings or user data already use them.
	 *
	 * @return list<string>
	 */
	public function skipped_prefixes(): array {
		return $this->skipped;
	}

	/**
	 * Separate database or table prefix.
	 */
	public function mode(): string {
		return $this->mode;
	}

	/**
	 * Why.
	 */
	public function reason(): string {
		return $this->reason;
	}

	/**
	 * Separate database name, empty for a table prefix.
	 */
	public function db_name(): string {
		return $this->db_name;
	}

	/**
	 * Table prefix.
	 */
	public function prefix(): string {
		return $this->prefix;
	}

	/**
	 * Whether the separate database is created when staging is created.
	 */
	public function creates_database(): bool {
		return self::CREATE === $this->reason;
	}

	/**
	 * A short plain note for the Staging screen.
	 */
	public function note(): string {
		$note  = $this->reason_note();
		$named = $this->found_label();
		if ( '' !== $named ) {
			$prefixes = $this->skipped;
			if ( array() === $prefixes ) {
				$prefixes = array( (string) $this->found['prefix'] );
			}
			/* translators: 1: table prefixes such as "sbs4k7q_, sbs9x2m_", 2: what was found, such as "the option row stg_user_roles". */
			$note .= ' ' . sprintf( __( 'StageBridge did not use %1$s because this site already has %2$s, probably left by an earlier staging tool.', 'stagebridge' ), implode( ', ', $prefixes ), $named );
		} elseif ( array() !== $this->skipped ) {
			/* translators: %s: table prefixes such as "sbs4k7q_, sbs9x2m_". */
			$note .= ' ' . sprintf( __( 'StageBridge did not use %s because this site already has settings or user data named with it, probably left by an earlier staging tool.', 'stagebridge' ), implode( ', ', $this->skipped ) );
		}
		return $note;
	}

	/**
	 * What was found, in words, or an empty string when nothing is named.
	 */
	private function found_label(): string {
		return self::describe( (string) ( $this->found['kind'] ?? '' ), (string) ( $this->found['name'] ?? '' ) );
	}

	/**
	 * A found table, option row or user meta key in words, shared with the preflight warnings.
	 *
	 * @param string $kind "table", "option" or "usermeta".
	 * @param string $name Table name, option name or user meta key.
	 * @return string Empty when nothing is named.
	 */
	public static function describe( string $kind, string $name ): string {
		if ( '' === $name ) {
			return '';
		}
		switch ( $kind ) {
			case 'table':
				/* translators: %s: database table name. */
				return sprintf( __( 'the table %s', 'stagebridge' ), $name );
			case 'option':
				/* translators: %s: option name. */
				return sprintf( __( 'the option row %s', 'stagebridge' ), $name );
			case 'usermeta':
				/* translators: %s: user meta key. */
				return sprintf( __( 'the user meta key %s', 'stagebridge' ), $name );
		}
		return '';
	}

	/**
	 * The note for the reason alone.
	 */
	private function reason_note(): string {
		switch ( $this->reason ) {
			case self::EXISTING:
				/* translators: %s: database name. */
				return sprintf( __( 'Staging will use its own database, %s, which already exists and is ready. There is nothing to fill in.', 'stagebridge' ), $this->db_name );
			case self::CREATE:
				/* translators: %s: database name. */
				return sprintf( __( 'Staging will get its own database, %s. StageBridge creates it when you create the staging site. There is nothing to fill in.', 'stagebridge' ), $this->db_name );
			case self::ADVANCED:
				/* translators: %s: database name. */
				return sprintf( __( 'Staging will use the database %s that you entered.', 'stagebridge' ), $this->db_name );
			case self::MANUAL_PREFIX:
				/* translators: %s: table prefix such as sbs4k7q_. */
				return sprintf( __( 'Staging will use this database with its own table prefix, %s.', 'stagebridge' ), $this->prefix );
			case self::NOT_EMPTY:
				/* translators: 1: database name, 2: table prefix such as sbs4k7q_. */
				return sprintf( __( 'The database %1$s already holds other tables, so staging will use this database with its own table prefix, %2$s. This is safe: StageBridge only ever changes tables with that prefix and checks this before every change.', 'stagebridge' ), $this->db_name, $this->prefix );
		}
		/* translators: %s: table prefix such as sbs4k7q_. */
		return sprintf( __( 'Staging will use this database with the table prefix %s because your hosting does not allow creating a database. This is safe: StageBridge only ever changes tables with that prefix and checks this before every change.', 'stagebridge' ), $this->prefix );
	}

	/**
	 * Array form for REST responses and the job metrics. Never holds credentials.
	 *
	 * @return array{mode: string, reason: string, db_name: string, prefix: string, create: bool, skipped: list<string>, note: string}
	 */
	public function to_array(): array {
		return array(
			'mode'    => $this->mode,
			'reason'  => $this->reason,
			'db_name' => $this->db_name,
			'prefix'  => $this->prefix,
			'create'  => $this->creates_database(),
			'skipped' => $this->skipped,
			'note'    => $this->note(),
		);
	}

	/**
	 * Whether the choice is the live database with a table prefix.
	 */
	public function shares_live_database(): bool {
		return Topology::DATABASE_PREFIX === $this->mode;
	}
}
