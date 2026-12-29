<?php
/**
 * Bounded, guarded pack writing and publication.
 *
 * @package StageBridge
 */

namespace StageBridge\Storage\Packs;

use StageBridge\Files\WorkBudget;
use StageBridge\Files\SourceChanged;

defined( 'ABSPATH' ) || exit;

/** One active descriptor, with no growing list of entries or sealed packs. */
final class PackWriter {
	public const CURSOR_KEY = '_packs';

	/**
	 * Most index batches one seal() call works through, so one request stays bounded on a frozen clock.
	 */
	private const SEAL_ROUNDS = 20;
	/**
	 * Most entries whose public index rows are written together while a pack is sealed.
	 */
	private const PUBLISH_ROWS = 100;
	/**
	 * Bounds of a group of entries that share one flush and one save: entries, payload bytes and age in seconds.
	 */
	private const GROUP_ENTRIES = 64;
	private const GROUP_BYTES   = 4194304;
	private const GROUP_SECONDS = 1.0;
	/**
	 * Io.
	 *
	 * @var PackIO
	 */
	private $io;
	/**
	 * Guard.
	 *
	 * @var RequestGuard
	 */
	private $guard;
	/**
	 * Index.
	 *
	 * @var PackIndex
	 */
	private $index;
	/**
	 * Family.
	 *
	 * @var int
	 */
	private $family;
	/**
	 * Site.
	 *
	 * @var string
	 */
	private $site;
	/**
	 * Owner.
	 *
	 * @var string
	 */
	private $owner;
	/**
	 * Target.
	 *
	 * @var int
	 */
	private $target;
	/**
	 * Limit.
	 *
	 * @var int
	 */
	private $limit;
	/**
	 * Block.
	 *
	 * @var int
	 */
	private $block;
	/**
	 * Event.
	 *
	 * @var callable(string):void
	 */
	private $event;
	/**
	 * Resumed.
	 *
	 * @var bool
	 */
	private $resumed = false;
	/**
	 * Pack UUID and indexed offset reached by private rows inserted after the last save.
	 *
	 * @var array{0:string,1:int}|null
	 */
	private $indexed;
	/**
	 * Whether finished entries may wait in a group.
	 *
	 * @var bool
	 */
	private $grouping = false;
	/**
	 * Finished and verified entries whose bytes are not forced to disk and not saved yet, with the descriptor that
	 * holds them. The saved cursor still ends before the first of them, so to a later request they are an unsaved
	 * tail, as a half written entry is. Whoever names one of them durably calls settle() first.
	 *
	 * @var array{pack:array<string,mixed>,entries:array<string,array<string,mixed>>,bytes:int,since:float}|null
	 */
	private $group;

	/**
	 * Bind to authenticated orchestration, never a recovery payload's root.
	 *
	 * @param PackIO                     $io Storage.
	 * @param RequestGuard               $guard Held request.
	 * @param PackIndex                  $index Metadata.
	 * @param int                        $family Family.
	 * @param string                     $site Registered site identity.
	 * @param string                     $owner Owner UUID.
	 * @param int                        $target Rotation target.
	 * @param int                        $limit Entry limit.
	 * @param int                        $block Copy block ceiling, at most one PACK_IO_BYTES write.
	 * @param callable(string):void|null $event Fault injection boundary.
	 */
	public function __construct( PackIO $io, RequestGuard $guard, PackIndex $index, int $family, string $site, string $owner, int $target = Format::PACK_TARGET_BYTES, int $limit = Format::PACK_MAX_ENTRIES, int $block = Format::PACK_IO_BYTES, ?callable $event = null ) {
		Format::check( $target > 0 && $limit > 0 && $limit <= Format::PACK_MAX_ENTRIES && $block > 0 && $block <= Format::PACK_IO_BYTES );
		$this->io     = $io;
		$this->guard  = $guard;
		$this->index  = $index;
		$this->family = $family;
		$this->site   = $site;
		$this->owner  = $owner;
		$this->target = $target;
		$this->limit  = $limit;
		$this->block  = $block;
		$this->event  = $event ?? static function ( string $name ): void {
		};
	}

	/**
	 * Append or resume one entry. Null means a normal budget yield.
	 *
	 * @param int                      $kind Kind.
	 * @param string                   $id Stable full entry ID.
	 * @param int                      $length Expected payload length.
	 * @param string                   $source Stable source identity, including its signature.
	 * @param callable(int,int):string $read Exact bounded source range.
	 * @param callable():bool          $unchanged Recheck source signature before and after capture.
	 * @param WorkBudget               $budget Shared request budget.
	 * @param string|null              $expected_sha Optional reviewed raw digest, also checked on duplicate capture.
	 * @return array<string,mixed>|null Verified private locator. While group_small() is on it is stored for good only after settle().
	 */
	public function append( int $kind, string $id, int $length, string $source, callable $read, callable $unchanged, WorkBudget $budget, ?string $expected_sha = null ): ?array {
		if ( $budget->charged() > 0 && $budget->exhausted() ) {
			return null;
		}
		Format::kind( $kind, $this->family );
		Format::hex( $id );
		if ( null !== $expected_sha ) {
			Format::hex( $expected_sha );
		}
		Format::check( $length >= 0 && '' !== $source );
		$active = $this->active();
		if ( null !== $active && ! in_array( $active['phase'], array( 'writing', 'sealed' ), true ) && null === $this->seal( $budget ) ) {
			// A full pack being sealed finishes first, a batch of index rows at a time within the budget.
			return null;
		}
		// One bounded call shares one short storage lease for all of its growth.
		return $this->guard->batch(
			function () use ( $kind, $id, $length, $source, $read, $unchanged, $budget, $expected_sha ): ?array {
				return $this->append_batch( $kind, $id, $length, $source, $read, $unchanged, $budget, $expected_sha );
			}
		);
	}

	/**
	 * Let entries appended from now on share one flush and one save, or stop that and settle what waits.
	 *
	 * Only for a caller that names an entry durably after settle(), never on the return of append() alone.
	 *
	 * @param bool $on Whether to group.
	 */
	public function group_small( bool $on ): void {
		if ( ! $on ) {
			$this->settle();
		}
		$this->grouping = $on;
	}

	/**
	 * Force the waiting entries to disk, save the cursor that holds them and store their private index rows.
	 *
	 * In that order, as for a single entry: a death after the save leaves rows the next request makes again from
	 * the headers. When the flush or the save fails the group stays and nothing of it counts as stored.
	 */
	public function settle(): void {
		if ( null === $this->group ) {
			return;
		}
		$this->checkpoint( $this->group['pack'] );
		$this->publish_group();
	}

	/**
	 * Drop the waiting entries of a writer that ends as failed. Their bytes are an unsaved tail.
	 *
	 * Only when nothing that names one of them is written afterwards.
	 */
	public function forget(): void {
		$this->group    = null;
		$this->grouping = false;
	}

	/** Store the private rows of a group whose descriptor was just saved. */
	private function publish_group(): void {
		$group = $this->group;
		if ( null === $group ) {
			return;
		}
		$this->group = null;
		$this->emit( 'cursor_save' );
		// The save just made proved the lease and the exact cursor in the database.
		$this->guard->hold();
		$entries = array_values( $group['entries'] );
		$this->index->put_many( $group['pack'], $entries, false );
		$this->emit( 'pending_insert' );
		$last          = $entries[ count( $entries ) - 1 ];
		$this->indexed = array( $group['pack']['uuid'], Format::add( $last['offset'], $last['length'] ) );
	}

	/**
	 * Keep a finished entry in the group instead of saving it, when it follows what is indexed or waiting.
	 *
	 * @param array<string,mixed> $pack Descriptor that ends with the entry.
	 * @param array<string,mixed> $entry Verified locator.
	 * @param WorkBudget          $budget Shared request budget, for its clock.
	 * @return bool Whether the entry waits or was settled with its group.
	 */
	private function hold_entry( array $pack, array $entry, WorkBudget $budget ): bool {
		if ( ! $this->grouping || ( null === $this->group && $pack['indexed'] !== $entry['offset'] - 128 ) ) {
			return false;
		}
		$group                            = $this->group ?? array(
			'pack'    => $pack,
			'entries' => array(),
			'bytes'   => 0,
			'since'   => $budget->now(),
		);
		$group['pack']                    = $pack;
		$group['entries'][ $entry['id'] ] = $entry;
		$group['bytes']                  += $entry['length'];
		$this->group                      = $group;
		$this->emit( 'held' );
		if ( count( $group['entries'] ) >= self::GROUP_ENTRIES || $group['bytes'] >= self::GROUP_BYTES || $budget->now() - $group['since'] >= self::GROUP_SECONDS ) {
			$this->settle();
		}
		return true;
	}

	/**
	 * Whether appending a new entry of this length could seal the active pack first.
	 *
	 * True with no pack being written, so a caller never holds work that names a
	 * pack across the start of another one. Reads the saved descriptor only.
	 *
	 * @param int $length Payload length.
	 */
	public function would_rotate( int $length ): bool {
		$pack = $this->active();
		if ( null === $pack || 'writing' !== $pack['phase'] ) {
			return true;
		}
		return ! isset( $pack['entry'] ) && $pack['count'] > 0 && ( $pack['count'] >= $this->limit || Format::add( Format::add( $pack['end'], 128 ), Format::add( $length, 96 ) ) > $this->target );
	}

	/**
	 * The body of append(), inside one storage allocation batch.
	 *
	 * Crash safety rests on the durable offset alone: bytes after the saved
	 * durable offset are an unsaved tail that resume truncates, so an entry
	 * finished within one call needs a single flushed cursor save. An entry is
	 * saved part way only when the budget yields, with its hash and copy state.
	 *
	 * @param int                      $kind Kind.
	 * @param string                   $id Stable full entry ID.
	 * @param int                      $length Expected payload length.
	 * @param string                   $source Stable source identity, including its signature.
	 * @param callable(int,int):string $read Exact bounded source range.
	 * @param callable():bool          $unchanged Recheck source signature before and after capture.
	 * @param WorkBudget               $budget Shared request budget.
	 * @param string|null              $expected_sha Optional reviewed raw digest.
	 * @return array<string,mixed>|null Verified private locator.
	 */
	private function append_batch( int $kind, string $id, int $length, string $source, callable $read, callable $unchanged, WorkBudget $budget, ?string $expected_sha ): ?array {
		$this->resume();
		$pack = $this->active();
		if ( null !== $pack && 'writing' !== $pack['phase'] ) {
			if ( null === $this->seal_batch( $budget ) || ( $budget->charged() > 0 && $budget->exhausted() ) ) {
				return null;
			}
			$this->clear();
			$pack = null;
		}
		if ( null !== $pack ) {
			// A group begins only where nothing is left to index, and its own entries get their rows in settle().
			if ( null === $this->group && ! $this->index_gap( $pack, $budget ) ) {
				return null;
			}
			$found = $this->group['entries'][ $id ] ?? $this->index->find( $pack, $id );
			if ( null !== $found ) {
				Format::check( $found['kind'] === $kind && $found['length'] === $length && ( null === $expected_sha || hash_equals( $expected_sha, $found['sha256'] ) ) );
				return $found;
			}
			if ( $budget->charged() > 0 && $budget->exhausted() ) {
				return null;
			}
			if ( ! isset( $pack['entry'] ) && $pack['count'] > 0 && ( $pack['count'] >= $this->limit || Format::add( Format::add( $pack['end'], 128 ), Format::add( $length, 96 ) ) > $this->target ) ) {
				if ( null === $this->seal_batch( $budget ) || ( $budget->charged() > 0 && $budget->exhausted() ) ) {
					return null;
				}
				$this->clear();
				$pack = null;
			}
		}
		if ( null === $pack ) {
			$pack  = $this->io->descriptor( $this->family, $this->site, $this->owner );
			$pack += array(
				'phase'       => 'writing',
				'durable'     => 0,
				'end'         => 96,
				'count'       => 0,
				'entry_bytes' => 0,
				'indexed'     => 96,
				'headers'     => ( new Sha256() )->state(),
			);
			$this->save( $pack );
			$this->emit( 'descriptor_save' );
			$this->guard->check();
			$this->index->pack( $pack );
		}
		if ( 0 === $pack['durable'] ) {
			$header = Format::header( $this->family, $pack['uuid'], 2 === $this->family ? $this->owner : '' );
			$this->io->write( $pack, 0, $header, $this->guard );
			$pack['header_digest'] = bin2hex( substr( $header, 64 ) );
			$pack['durable']       = 96;
			$this->checkpoint( $pack );
		}
		if ( ! isset( $pack['entry'] ) ) {
			$this->trim( $pack );
			$this->check_source( $unchanged );
			// Not saved here: until the next checkpoint this entry is an unsaved tail.
			$pack['entry'] = array(
				'id'           => $id,
				'kind'         => $kind,
				'at'           => $pack['end'],
				'offset'       => Format::add( $pack['end'], 128 ),
				'length'       => $length,
				'source'       => $source,
				'expected_sha' => $expected_sha,
				'progress'     => 0,
				// A caller that already hashed the source supplies its identity; otherwise capture it first.
				'phase'        => null === $expected_sha ? 'source' : 'payload',
				'capture'      => ( new BlockDigest( $length ) )->state(),
			);
			if ( null !== $expected_sha ) {
				$pack['entry']['sha256'] = $expected_sha;
			}
		}
		$entry = &$pack['entry'];
		Format::check( $entry['id'] === $id && $entry['kind'] === $kind && $entry['length'] === $length && $entry['source'] === $source && $entry['expected_sha'] === $expected_sha );
		// A capture still hashing its source has written nothing, except that a cursor saved by the
		// earlier writer already reserved a zero header; the payload phase then writes after it.
		Format::check( $pack['durable'] === $entry['at'] || ( $pack['durable'] >= $entry['offset'] && ( 'source' !== $entry['phase'] || $pack['durable'] === $entry['offset'] ) ) );
		$this->check_source( $unchanged );
		$worked = false;
		while ( true ) {
			if ( $worked && $budget->exhausted() ) {
				// The descriptor saved here holds the waiting entries too.
				$this->checkpoint( $pack );
				$this->publish_group();
				return null;
			}
			if ( 'source' === $entry['phase'] ) {
				// One capture hash: whole native blocks, resumable only at block boundaries.
				$capture = new BlockDigest( $length, $entry['capture'] );
				if ( ! $capture->done() ) {
					$take  = $capture->take();
					$bytes = $read( $capture->offset(), $take );
					Format::check( strlen( $bytes ) === $take );
					$capture->update( $bytes );
					$entry['capture'] = $capture->state();
					$budget->charge( $take );
					$worked = true;
					continue;
				}
				$entry['sha256'] = $capture->digest();
				$entry['phase']  = 'payload';
			}
			if ( 'payload' === $entry['phase'] ) {
				Format::check( is_string( $entry['sha256'] ?? null ) );
				Format::check( null === $expected_sha || hash_equals( $expected_sha, $entry['sha256'] ) );
				if ( 1 === $this->family ) {
					Format::check( hash_equals( $id, Format::restore_id( $kind, $entry['sha256'] ) ) );
				}
				if ( $pack['durable'] < $entry['offset'] ) {
					// The identity is known before any byte is written, so the first range carries
					// the complete header with the first payload bytes. Both stay an unsaved tail
					// until the flushed checkpoint after readback verification.
					Format::check( 0 === $entry['progress'] );
					$take  = min( $length, $this->block, Format::PACK_IO_BYTES - 128 );
					$bytes = 0 === $take ? '' : $read( 0, $take );
					Format::check( strlen( $bytes ) === $take );
					$this->io->write( $pack, $entry['at'], Format::entry( $kind, $id, $entry['at'], $length, $entry['sha256'] ) . $bytes, $this->guard );
					$entry['progress'] = $take;
					$pack['durable']   = Format::add( $entry['offset'], $take );
					$budget->charge( 128 + $take );
					$worked = true;
					$this->emit( 'partial_payload' );
					continue;
				}
				if ( $entry['progress'] < $length ) {
					$take  = min( $this->block, $length - $entry['progress'] );
					$bytes = $read( $entry['progress'], $take );
					Format::check( strlen( $bytes ) === $take );
					$this->io->write( $pack, Format::add( $entry['offset'], $entry['progress'] ), $bytes, $this->guard );
					$entry['progress'] += $take;
					$pack['durable']    = Format::add( $entry['offset'], $entry['progress'] );
					$budget->charge( $take );
					$worked = true;
					$this->emit( 'partial_payload' );
					continue;
				}
				$this->check_source( $unchanged );
				// Write the final header again: identical bytes for an entry begun with it, and the
				// header of an entry whose first range was written by an earlier version of this code.
				$this->io->write( $pack, $entry['at'], Format::entry( $kind, $id, $entry['at'], $length, $entry['sha256'] ), $this->guard );
				$this->emit( 'header_rewrite' );
				$entry['phase']  = 'verify';
				$entry['verify'] = ( new BlockDigest( $length ) )->state();
				unset( $entry['capture'] );
			}
			// One readback verify of the stored payload, in whole native blocks.
			$verify = new BlockDigest( $length, $entry['verify'] );
			if ( ! $verify->done() ) {
				$take  = $verify->take();
				$bytes = $this->exact( $pack, false, Format::add( $entry['offset'], $verify->offset() ), $take );
				$verify->update( $bytes );
				$entry['verify'] = $verify->state();
				$budget->charge( $take );
				$worked = true;
				continue;
			}
			$this->check_source( $unchanged );
			Format::check( hash_equals( $entry['sha256'], $verify->digest() ) );
			$header  = $this->exact( $pack, false, $entry['at'], 128 );
			$locator = Format::parse_entry( $header, $entry['at'], $pack['durable'], $this->family );
			Format::check( $locator['id'] === $id && $locator['sha256'] === $entry['sha256'] );
			$this->emit( 'readback' );
			$headers = new Sha256( $pack['headers'] );
			$headers->update( $header );
			$pack['headers'] = $headers->state();
			$pack['end']     = $pack['durable'];
			++$pack['count'];
			$pack['entry_bytes'] = $pack['end'] - 96;
			unset( $entry, $pack['entry'] );
			if ( $this->hold_entry( $pack, $locator + array( 'pack' => $pack['uuid'] ), $budget ) ) {
				return $locator + array( 'pack' => $pack['uuid'] );
			}
			$this->checkpoint( $pack );
			$this->emit( 'cursor_save' );
			$this->publish_pending( $pack, $locator + array( 'pack' => $pack['uuid'] ) );
			return $locator + array( 'pack' => $pack['uuid'] );
		}
	}

	/**
	 * Insert the private lookup of the entry just saved below the durable offset.
	 *
	 * The cursor's indexed offset advances with the next save. Until then a resume
	 * rescans this one header and repeats the idempotent insert, so the scan
	 * offset never moves past a row that exists only in memory.
	 *
	 * @param array<string,mixed> $pack Active descriptor, just saved.
	 * @param array<string,mixed> $entry Verified locator below the durable offset.
	 */
	private function publish_pending( array $pack, array $entry ): void {
		if ( $pack['indexed'] !== $entry['offset'] - 128 ) {
			// An earlier gap is still open: the ordinary scan indexes it in order.
			return;
		}
		// The save just made proved the lease and the exact cursor in the database.
		$this->guard->hold();
		$this->index->put( $pack, $entry, false );
		$this->emit( 'pending_insert' );
		$this->indexed = array( $pack['uuid'], Format::add( $entry['offset'], $entry['length'] ) );
	}

	/**
	 * Drop an unfinished entry whose source disappeared. It never had a locator.
	 *
	 * The descriptor without the entry is saved first, then the unsaved tail is
	 * truncated, so a death between the two is repaired by the ordinary resume.
	 *
	 * @param string $source Source identity of the abandoned capture.
	 */
	public function abandon( string $source ): void {
		$this->resume();
		$pack = $this->active();
		if ( null !== $pack && ! isset( $pack['entry'] ) && 'writing' === $pack['phase'] ) {
			// An entry abandoned before any save left at most an unsaved tail.
			$this->trim( $pack );
			$this->emit( 'abandon' );
			return;
		}
		if ( null === $pack || ! isset( $pack['entry'] ) ) {
			return;
		}
		Format::check( 'writing' === $pack['phase'] && $pack['entry']['source'] === $source && $pack['entry']['at'] === $pack['end'] );
		$at = $pack['entry']['at'];
		unset( $pack['entry'] );
		$pack['durable'] = $at;
		$this->save( $pack );
		$this->guard->check();
		$this->io->truncate( $pack, $at, $this->guard );
		$this->emit( 'abandon' );
	}

	/**
	 * Seal the current pack and publish bounded header batches.
	 *
	 * @param WorkBudget $budget Shared request budget.
	 * @return array<string,mixed>|null Null for yield or an empty writer.
	 */
	public function seal( WorkBudget $budget ): ?array {
		// Each index batch is its own storage batch with a fresh short allocation, as a request
		// of one batch had. Further batches follow in the same request while the budget allows,
		// so a large pack no longer takes a request per batch of index rows.
		for ( $round = 0; $round < self::SEAL_ROUNDS; ++$round ) {
			if ( $budget->charged() > 0 && $budget->exhausted() ) {
				return null;
			}
			$pack = $this->guard->batch(
				function () use ( $budget ): ?array {
					return $this->seal_batch( $budget );
				}
			);
			if ( null !== $pack || null === $this->active() ) {
				return $pack;
			}
		}
		return null;
	}

	/**
	 * Whether no pack is being written, so seal() has nothing to do and never will.
	 */
	public function is_empty(): bool {
		return null === $this->active();
	}

	/**
	 * The body of seal(), inside one storage allocation batch.
	 *
	 * @param WorkBudget $budget Shared request budget.
	 * @return array<string,mixed>|null Null for yield or an empty writer.
	 */
	private function seal_batch( WorkBudget $budget ): ?array {
		if ( $budget->charged() > 0 && $budget->exhausted() ) {
			return null;
		}
		$this->resume();
		$this->settle();
		$pack = $this->active();
		if ( null === $pack ) {
			return null;
		}
		Format::check( ! isset( $pack['entry'] ) && $pack['count'] > 0 );
		if ( 'sealed' === $pack['phase'] ) {
			return $pack;
		}
		if ( 'writing' === $pack['phase'] ) {
			if ( ! $this->index_gap( $pack, $budget ) ) {
				return null;
			}
			$this->trim( $pack );
			$pack['phase']         = 'footer';
			$pack['publish']       = 96;
			$pack['publish_hash']  = ( new Sha256() )->state();
			$pack['publish_count'] = 0;
			$this->save( $pack );
		}
		if ( 'footer' === $pack['phase'] ) {
			$headers = ( new Sha256( $pack['headers'] ) )->digest();
			$footer  = Format::footer( $pack['count'], $pack['end'], $headers );
			$this->io->write( $pack, $pack['end'], $footer, $this->guard );
			$this->io->flush( $pack, $this->guard );
			$this->emit( 'footer_append' );
			Format::parse_footer( $this->exact( $pack, false, $pack['end'], 96 ), Format::add( $pack['end'], 96 ) );
			$pack['size']          = Format::add( $pack['end'], 96 );
			$pack['footer_digest'] = bin2hex( substr( $footer, 64 ) );
			$pack['durable']       = $pack['size'];
			$pack['phase']         = 'rename';
			$this->save( $pack );
			$this->guard->check();
			$this->index->pack( $pack );
		}
		if ( 'rename' === $pack['phase'] ) {
			if ( null !== $this->io->size( $pack, true ) ) {
				Format::check( null === $this->io->size( $pack, false ) );
			} else {
				$this->io->rename( $pack, $this->guard );
				$this->emit( 'rename' );
			}
			( new PackReader( $this->io, $this->family, $this->site, $this->owner ) )->validate( $pack );
			$pack['phase'] = 'publish';
			$this->save( $pack );
		}
		if ( 'publish' === $pack['phase'] ) {
			// One fenced check, then a batch of idempotent inserts, a group at a time, whose progress is
			// saved once per batch; a death inside it repeats the same comparing inserts.
			$units = 0;
			$this->guard->check();
			while ( $pack['publish'] < $pack['end'] ) {
				if ( $units > 0 && ( $budget->exhausted() || $units >= Format::PACK_INDEX_BATCH ) ) {
					$this->save( $pack );
					return null;
				}
				$entries   = array();
				$group     = 0;
				$at        = $pack['publish'];
				$published = new Sha256( $pack['publish_hash'] );
				do {
					$header        = $this->exact( $pack, true, $at, 128 );
					$entry         = Format::parse_entry( $header, $at, $pack['end'], $this->family );
					$entry['pack'] = $pack['uuid'];
					$entries[]     = $entry;
					$published->update( $header );
					$at = Format::add( $entry['offset'], $entry['length'] );
					$budget->charge( 128 );
					++$units;
					++$group;
				} while ( $at < $pack['end'] && $group < self::PUBLISH_ROWS && $units < Format::PACK_INDEX_BATCH && ! $budget->exhausted() );
				$this->guard->hold();
				$this->index->put_many( $pack, $entries, true );
				$pack['publish_hash']   = $published->state();
				$pack['publish_count'] += $group;
				$pack['publish']        = $at;
				$this->emit( 'index_batch' );
			}
			Format::check( $pack['publish_count'] === $pack['count'] && hash_equals( ( new Sha256( $pack['headers'] ) )->digest(), ( new Sha256( $pack['publish_hash'] ) )->digest() ) );
			$pack['phase'] = 'cleanup';
			$this->save( $pack );
		}
		if ( 'cleanup' === $pack['phase'] ) {
			$this->guard->check();
			$removed = $this->index->remove_pending( $pack, Format::PACK_INDEX_BATCH );
			// A cleanup batch is request work too, so a small budget still ends the request after it.
			$budget->charge( 128 );
			if ( ! $removed ) {
				return null;
			}
			$pack['phase'] = 'sealed';
			$this->guard->check();
			$this->index->pack( $pack );
			$this->save( $pack );
		}
		return $pack;
	}

	/**
	 * Truncate an unsaved tail an entry left when it failed or was abandoned before any save.
	 *
	 * Resume does this once per request; this covers a later entry in the same request.
	 *
	 * @param array<string,mixed> $pack Saved active descriptor.
	 */
	private function trim( array $pack ): void {
		if ( $pack['durable'] <= 0 ) {
			return;
		}
		$size = $this->io->size( $pack, false );
		Format::check( null !== $size && $size >= $pack['durable'] );
		if ( $size > $pack['durable'] ) {
			$this->io->truncate( $pack, $pack['durable'], $this->guard );
		}
	}

	/** Recover only the unsaved physical tail under the current attempt. */
	private function resume(): void {
		if ( $this->resumed ) {
			$this->guard->hold();
			return;
		}
		$this->guard->check();
		$pack = $this->active();
		if ( null !== $pack ) {
			Format::check( $pack['family'] === $this->family && $pack['site'] === $this->site && $pack['owner'] === $this->owner );
			$part  = $this->io->size( $pack, false );
			$final = $this->io->size( $pack, true );
			Format::check( null === $part || null === $final );
			if ( null !== $final ) {
				Format::check( in_array( $pack['phase'], array( 'rename', 'publish', 'cleanup', 'sealed' ), true ) );
				( new PackReader( $this->io, $this->family, $this->site, $this->owner ) )->validate( $pack );
			} else {
				Format::check( ( null === $part ? 0 === $pack['durable'] : $part >= $pack['durable'] ) && in_array( $pack['phase'], array( 'writing', 'footer', 'rename' ), true ) );
				if ( null !== $part && $part > $pack['durable'] ) {
					$this->io->truncate( $pack, $pack['durable'], $this->guard );
				}
				if ( $pack['durable'] >= 96 ) {
					Format::parse_header( $this->exact( $pack, false, 0, 96 ), $this->family, $pack['uuid'], 2 === $this->family ? $this->owner : '' );
				}
			}
			$this->guard->check();
			$this->index->pack( $pack );
		}
		$this->resumed = true;
	}

	/**
	 * Reconstruct only the unindexed durable gap, inserting before advancing.
	 *
	 * @param array<string,mixed> $pack Active descriptor.
	 * @param WorkBudget          $budget Budget.
	 */
	private function index_gap( array &$pack, WorkBudget $budget ): bool {
		$units = 0;
		while ( $pack['indexed'] < $pack['end'] ) {
			if ( $units > 0 && ( $units >= 64 || $budget->exhausted() ) ) {
				return false;
			}
			$entry         = Format::parse_entry( $this->exact( $pack, false, $pack['indexed'], 128 ), $pack['indexed'], $pack['end'], $this->family );
			$entry['pack'] = $pack['uuid'];
			$this->guard->check();
			$this->index->put( $pack, $entry, false );
			$this->emit( 'pending_insert' );
			$pack['indexed'] = Format::add( $entry['offset'], $entry['length'] );
			$this->save( $pack );
			$budget->charge( 128 );
			++$units;
		}
		return true;
	}
	/**
	 * A changed capture source remains a file-engine source conflict.
	 *
	 * @param callable():bool $unchanged Signature check.
	 * @throws SourceChanged When the reviewed source changed.
	 */
	private function check_source( callable $unchanged ): void {
		if ( ! $unchanged() ) {
			throw new SourceChanged( function_exists( '__' ) ? __( 'The pack source changed during capture.', 'stagebridge' ) : 'The pack source changed during capture.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Escaped by the caller.
		}
	}

	/**
	 * Full cursor active descriptor.
	 *
	 * @return array<string,mixed>|null
	 */
	private function active(): ?array {
		if ( null !== $this->group ) {
			return $this->group['pack'];
		}
		$pack = $this->guard->cursor()[ self::CURSOR_KEY ] ?? null;
		if ( is_array( $pack ) && null !== $this->indexed && $this->indexed[0] === $pack['uuid'] && $this->indexed[1] > $pack['indexed'] && $this->indexed[1] <= $pack['end'] && 'writing' === $pack['phase'] ) {
			// A private row this request inserted after its entry's save; the next save records it.
			$pack['indexed'] = $this->indexed[1];
		}
		return $pack;
	}
	/**
	 * Save without dropping executor cursor fields.
	 *
	 * @param array<string,mixed> $pack Descriptor.
	 */
	private function save( array $pack ): void {
		$cursor                     = $this->guard->cursor();
		$cursor[ self::CURSOR_KEY ] = $pack;
		$this->guard->save( $cursor );
	}
	/**
	 * Flush before making progress durable.
	 *
	 * @param array<string,mixed> $pack Descriptor.
	 */
	private function checkpoint( array $pack ): void {
		$this->io->flush( $pack, $this->guard );
		$this->save( $pack );
	}
	/** Forget only a published pack; the index enumerates sealed packs. */
	private function clear(): void {
		$cursor = $this->guard->cursor();
		unset( $cursor[ self::CURSOR_KEY ] );
		$this->guard->save( $cursor );
	}
	/**
	 * Exact reads even with a faulty I/O adapter.
	 *
	 * @param array<string,mixed> $pack Descriptor.
	 * @param bool                $sealed Final name.
	 * @param int                 $offset Offset.
	 * @param int                 $length Length.
	 */
	private function exact( array $pack, bool $sealed, int $offset, int $length ): string {
		$bytes = $this->io->read( $pack, $sealed, $offset, $length );
		Format::check( strlen( $bytes ) === $length );
		return $bytes;
	}
	/**
	 * Fault injection boundary.
	 *
	 * @param string $event Boundary.
	 */
	private function emit( string $event ): void {
		( $this->event )( $event );
	}
}
