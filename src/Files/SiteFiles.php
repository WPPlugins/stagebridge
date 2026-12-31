<?php
/**
 * File index of one site.
 *
 * @package StageBridge
 */

namespace StageBridge\Files;

use StageBridge\Kernel\Contracts\Clock;
use StageBridge\Kernel\Fingerprint;
use StageBridge\Kernel\IncompleteWork;
use StageBridge\Storage\ProtectedStorage;

defined( 'ABSPATH' ) || exit;

/**
 * Scans the supported locations of one site into manifest buckets and keeps
 * content hashes up to date lazily (sections 16.3 and 12).
 *
 * Each bucket has a manifest in protected storage recording, per file, its
 * size, modification time, change time, inode and content hash. A file is
 * only hashed again when that metadata changed. A hash taken within a second
 * of the file's last change is not trusted on the next scan, because a
 * second write in the same second would not change the metadata. Files the
 * engine wrote itself are trusted, because their bytes were verified as
 * they were written.
 *
 * Hashing is done chunk by chunk within the request's work budget. When the
 * budget runs out the partial chunk hashes are saved and IncompleteWork is
 * thrown, and the next request continues where this one stopped. Hashes
 * finished before that point are kept.
 *
 * The file a scan stopped at is recorded as waiting. When the next scan
 * starts it gets exactly one chunk before anything else (see WorkBudget), so
 * work that recurs on every request cannot starve it. A hash finished there
 * is trusted once, by the scan that follows in the same request, even when it
 * was taken within a second of a change. Only planning scans resume or trust
 * it: hashing for a deployment, recovery copy or rollback never does.
 *
 * A file that changes on every request (a growing log or archive) can never
 * be hashed. After it is found changed on three resumes in a row it is set
 * aside as restless: scans hash every other file first and try it last. One
 * that still cannot be hashed is left out of that scan (left_out()): it is
 * unknown, not absent, so its bucket gets a summary that equals nothing and
 * the planner leaves it out on both sites. The next scan tries it again.
 * Waiting and restless records are dropped after a day.
 *
 * Symlinks are never followed, excluded paths are never descended into, and
 * names that are not portable are skipped. All three are reported.
 */
final class SiteFiles {

	/**
	 * Manifest format version.
	 */
	private const FORMAT = 1;

	/**
	 * Paths reported per exclusion reason.
	 */
	private const REPORT_LIMIT = 100;

	/**
	 * Start of the summary of a bucket with a file that could not be hashed.
	 */
	private const UNKNOWN = 'unknown:';

	/**
	 * Deepest directory level scanned below a location root.
	 */
	private const MAX_DEPTH = 64;

	/**
	 * Seconds after which a partial transfer file nobody wrote to is removed.
	 */
	private const STALE_PARTIAL = 86400;

	/**
	 * Site configuration.
	 *
	 * @var FileSite
	 */
	private $site;

	/**
	 * Work budget of this request.
	 *
	 * @var WorkBudget
	 */
	private $budget;

	/**
	 * Chunk size for content hashes.
	 *
	 * @var int
	 */
	private $chunk_bytes;

	/**
	 * Bucket whose manifest is loaded.
	 *
	 * @var string|null
	 */
	private $loaded = null;

	/**
	 * Entries of the loaded manifest keyed by portable path.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private $entries = array();

	/**
	 * Whether the loaded manifest has unsaved changes.
	 *
	 * @var bool
	 */
	private $dirty = false;

	/**
	 * Long paths keyed by the hash used in their local key.
	 *
	 * @var array<string, string>|null
	 */
	private $long_paths = null;

	/**
	 * Whether the long path index has unsaved changes.
	 *
	 * @var bool
	 */
	private $long_paths_dirty = false;

	/**
	 * Excluded paths found by the last scan, keyed by reason.
	 *
	 * @var array<string, list<string>>
	 */
	private $excluded = array();

	/**
	 * Counters for the current request.
	 *
	 * @var array{hashed_files: int, hashed_bytes: int}
	 */
	private $stats = array(
		'hashed_files' => 0,
		'hashed_bytes' => 0,
	);

	/**
	 * Request the counters belong to.
	 *
	 * @var int
	 */
	private $stats_request = 0;

	/**
	 * Resumes that may find the waiting file changed before it is set aside as restless.
	 */
	private const MAX_CHANGED_RESUMES = 3;

	/**
	 * Seconds a waiting or restless record is kept.
	 */
	private const RECORD_TTL = 86400;

	/**
	 * File waiting for its next chunk since an earlier request, once read.
	 *
	 * @var array{path: string, since: int, sig: list<int>, changes: int}|null
	 */
	private $waiting = null;

	/**
	 * Files that kept changing, tried last, keyed by path, valued by when they were set aside.
	 *
	 * @var array<string, int>
	 */
	private $restless = array();

	/**
	 * Restless files a scan of this request left unhashed, keyed by path, valued by absolute path.
	 *
	 * @var array<string, string>
	 */
	private $deferred = array();

	/**
	 * Buckets of the current scan holding deferred files, valued by those paths.
	 *
	 * @var array<string, list<string>>
	 */
	private $open = array();

	/**
	 * Restless files the last scan could not hash and left out.
	 *
	 * @var list<string>
	 */
	private $left_out = array();

	/**
	 * Restless files the last scan found, hashed at the last moment or left out.
	 *
	 * @var list<string>
	 */
	private $unsettled = array();

	/**
	 * Whether the waiting record was read.
	 *
	 * @var bool
	 */
	private $waiting_loaded = false;

	/**
	 * Whether the waiting record has unsaved changes.
	 *
	 * @var bool
	 */
	private $waiting_dirty = false;

	/**
	 * Paths hashed first in the current request, trusted once, valued by request number.
	 *
	 * @var array<string, int>
	 */
	private $hashed_now = array();

	/**
	 * Buckets scanned to the end, valued by request number: their list is not older than the folder in that request.
	 *
	 * @var array<string, int>
	 */
	private $scanned = array();

	/**
	 * Constructor.
	 *
	 * @param FileSite   $site        Site configuration.
	 * @param WorkBudget $budget      Work budget of the request.
	 * @param int        $chunk_bytes Chunk size for content hashes.
	 */
	public function __construct( FileSite $site, WorkBudget $budget, int $chunk_bytes ) {
		$this->site        = $site;
		$this->budget      = $budget;
		$this->chunk_bytes = $chunk_bytes;
		$budget->enlist( $this );
	}

	/**
	 * Save pending manifest changes at the end of the request.
	 */
	public function __destruct() {
		try {
			$this->flush();
		} catch ( \Exception $e ) {
			// Manifests are a cache. A lost update only means hashing again.
			unset( $e );
		}
	}

	/**
	 * The only bucket this index scans, or null for every bucket.
	 *
	 * @var string|null
	 */
	private $only = null;

	/**
	 * Limit scans to one bucket, such as a plugin folder, for a job that replaces only that package.
	 *
	 * @param string $bucket Bucket.
	 */
	public function limit_to( string $bucket ): void {
		$this->only = $bucket;
	}

	/**
	 * Scan every location and return the summary of each non empty bucket.
	 *
	 * @return array<string, string>
	 * @throws IncompleteWork When hashing needs another request.
	 */
	public function buckets(): array {
		$this->count_request();
		$this->budget->resume_oldest();
		$this->load_waiting();
		$this->excluded  = array();
		$this->deferred  = array();
		$this->open      = array();
		$this->left_out  = array();
		$this->unsettled = array();

		$summaries = array();
		foreach ( $this->units() as $bucket => $units ) {
			$summary = $this->scan( (string) $bucket, $units );
			if ( null !== $summary ) {
				$summaries[ (string) $bucket ] = $summary;
			}
		}
		$this->flush();
		if ( array() !== $this->deferred ) {
			$this->unsettled = array_map( 'strval', array_keys( $this->deferred ) );
			// Only restless files are left: everything else is hashed.
			$this->hash_restless();
			foreach ( $this->open as $bucket => $paths ) {
				$summaries[ (string) $bucket ] = $this->open_summary( (string) $bucket, $paths );
			}
			$this->flush();
		}

		ksort( $summaries, SORT_STRING );
		return $summaries;
	}

	/**
	 * Make sure the loaded list of a bucket is the one a scan summarized, and scan the bucket again when it is not.
	 *
	 * Other requests save lists of the same folders, checks of another staging
	 * site of this live site among them, and the last one to save wins. An older
	 * list would hide a change, and one with unfinished hashes would make files
	 * look deleted. The list stays in memory until another bucket is loaded.
	 *
	 * @param string $bucket  Bucket.
	 * @param string $summary Its summary from buckets().
	 * @return string|null The summary of the list loaded now, null when the bucket is empty.
	 * @throws IncompleteWork When hashing needs another request.
	 */
	public function confirm( string $bucket, string $summary ): ?string {
		if ( 0 === strpos( $summary, self::UNKNOWN ) ) {
			// Holds a file nobody could hash: its summary equals nothing.
			return $summary;
		}
		$this->load( $bucket );
		if ( $this->hashed() && $this->summary( $this->entries ) === $summary ) {
			return $summary;
		}

		// Without resuming a waiting file: that could put away the list of the other site, confirmed a moment ago.
		$this->load_waiting();
		$this->deferred = array();
		$this->open     = array();
		$excluded       = $this->excluded;
		$only           = $this->only;
		$this->only     = $bucket;
		try {
			$found = $this->scan( $bucket, $this->units()[ $bucket ] ?? array() );
		} finally {
			$this->only     = $only;
			$this->excluded = $excluded;
		}
		$restless = $this->restless_in( $bucket );
		if ( array() !== $restless ) {
			$this->unsettled = array_values( array_unique( array_merge( $this->unsettled, $restless ) ) );
			$this->hash_restless();
			$found = $this->open_summary( $bucket, $restless );
		}
		return $found;
	}

	/**
	 * Restless files the current scan put off in a bucket.
	 *
	 * @param string $bucket Bucket.
	 * @return list<string>
	 */
	private function restless_in( string $bucket ): array {
		return $this->open[ $bucket ] ?? array();
	}

	/**
	 * Size and content hash of every file of a folder that exists, scanned again when the saved list is empty, unfinished
	 * or older than the folder.
	 *
	 * Another request may have saved an empty or unfinished list, and the folder would then look deleted. One that died
	 * after its scan leaves the list from before it.
	 *
	 * @param string $bucket Bucket.
	 * @return array<string, array{size: int, hash: string}>
	 */
	public function finished_entries( string $bucket ): array {
		$this->load( $bucket );
		if ( array() === $this->entries || ! $this->hashed() || ( ( $this->scanned[ $bucket ] ?? null ) !== $this->budget->request() && $this->outdated() ) ) {
			try {
				$this->confirm( $bucket, '' );
			} catch ( IncompleteWork $e ) {
				// Out of time: what is known now, as before, without files that are gone.
				return array_filter( $this->entries( $bucket ), fn( string $path ): bool => null !== $this->stat( $path ), ARRAY_FILTER_USE_KEY );
			}
		}
		return $this->entries( $bucket );
	}

	/**
	 * Whether a file of the loaded list is gone or changed since. Asks for each file once and reads none.
	 */
	private function outdated(): bool {
		foreach ( $this->entries as $path => $entry ) {
			$stat = $this->stat( (string) $path );
			if ( null === $stat || array( $entry['s'] ?? null, $entry['m'] ?? null, $entry['c'] ?? null, $entry['i'] ?? null ) !== $stat->signature() ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether every file of the loaded list has its content hash.
	 */
	private function hashed(): bool {
		foreach ( $this->entries as $entry ) {
			if ( ! is_string( $entry['h'] ?? null ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Restless files the last scan could not hash. They are unknown, not absent.
	 *
	 * @return list<string> Portable paths.
	 */
	public function left_out(): array {
		return $this->left_out;
	}

	/**
	 * Restless files the last scan found, whether they were hashed last or left out.
	 *
	 * @return list<string> Portable paths.
	 */
	public function unsettled(): array {
		return $this->unsettled;
	}

	/**
	 * Size and content hash of every file in a bucket as of the last scan.
	 *
	 * @param string $bucket Bucket.
	 * @return array<string, array{size: int, hash: string}>
	 */
	public function entries( string $bucket ): array {
		$this->load( $bucket );
		$files = array();
		foreach ( $this->entries as $path => $entry ) {
			if ( is_string( $entry['h'] ?? null ) ) {
				$files[ (string) $path ] = array(
					'size' => (int) $entry['s'],
					'hash' => (string) $entry['h'],
				);
			}
		}
		return $files;
	}

	/**
	 * Metadata of a file now, or null when it is absent, excluded or not a regular file. Reads no manifest and hashes nothing.
	 *
	 * @param string $path Portable path.
	 */
	public function stat( string $path ): ?FileStat {
		$file = $this->resolve( $path );
		$stat = null === $file ? null : $this->site->fs()->stat( $file );
		return null === $stat || ! $stat->is_file() ? null : $stat;
	}

	/**
	 * Live size and content hash of a file, or null when it is absent, excluded or not a regular file.
	 *
	 * @param string $path Portable path.
	 * @return array{size: int, hash: string}|null
	 * @throws IncompleteWork When hashing a large file needs another request.
	 */
	public function current( string $path ): ?array {
		try {
			$file = $this->site->locations()->absolute( $path, $this->site->fs() );
		} catch ( UnsafePath $e ) {
			return null;
		}
		if ( null !== $this->site->exclusions()->reason( $path, false ) ) {
			return null;
		}

		$stat = $this->site->fs()->stat( $file );
		if ( null === $stat || ! $stat->is_file() ) {
			return null;
		}

		$this->load( Buckets::of( $path ) );
		$entry = $this->fresh_entry( $path, $this->entries[ $path ] ?? null, $stat, false );
		if ( ! is_string( $entry['h'] ) ) {
			$entry = $this->hash( $path, $file, $entry );
		}
		if ( ( $this->entries[ $path ] ?? null ) !== $entry ) {
			$this->entries[ $path ] = $entry;
			$this->dirty            = true;
		}

		return array(
			'size' => (int) $entry['s'],
			'hash' => (string) $entry['h'],
		);
	}

	/**
	 * Record a file the engine just wrote and verified.
	 *
	 * @param string   $path Portable path.
	 * @param FileStat $stat Metadata after it was moved into place.
	 * @param string   $hash Verified content hash.
	 */
	public function record( string $path, FileStat $stat, string $hash ): void {
		$this->load( Buckets::of( $path ) );
		$this->entries[ $path ] = $this->entry( $stat ) + array(
			'h' => $hash,
			't' => (int) $this->site->fs_clock()->now(),
			'w' => 1,
		);
		$this->dirty            = true;
		$this->remember( $path );
	}

	/**
	 * Record the hash the staging copy took of a file it wrote while it created staging.
	 *
	 * Unlike a file written by a pull, push, Undo or package work, the entry is trusted while the
	 * file keeps exactly this metadata, settled or not, provided its change time is older than
	 * $served_from: the second configure began writing staging's real wp-config.php. Before that
	 * second staging's WordPress cannot run (the staging guard answers every request and loads no
	 * WordPress file, see StagingGuard; the guard itself serves nothing, so it never counts) and
	 * StageBridge rewrites no copied file in place, the copy hashed the bytes
	 * it wrote, and it took the metadata right after putting the file in place. A rewrite from
	 * that second on has a newer change time, so it never matches. Otherwise the entry is
	 * trusted only once settled, as a scanned one is.
	 *
	 * @param string   $path        Portable path.
	 * @param FileStat $stat        Metadata right after the copy put the file in place.
	 * @param string   $hash        Content hash of the bytes written.
	 * @param int      $at          When the metadata was taken, 0 when not known.
	 * @param int      $served_from Second from which code on staging may run, 0 when not known.
	 */
	public function record_copied( string $path, FileStat $stat, string $hash, int $at, int $served_from ): void {
		$this->load( Buckets::of( $path ) );
		$this->entries[ $path ] = $this->entry( $stat ) + array(
			'h' => $hash,
			't' => $at > 0 ? $at : (int) $this->site->fs_clock()->now(),
		) + ( $served_from > 0 ? array( 'k' => $served_from ) : array() );
		$this->dirty            = true;
		$this->remember( $path );
	}

	/**
	 * Record the hash of a file another process read in full while it copied
	 * it, with the metadata the file had before and after (the caller checked
	 * they match). Unlike record(), the file is not marked as written by the
	 * engine, so it is trusted only once it is settled, as a hash taken by a scan is.
	 *
	 * @param string   $path Portable path.
	 * @param FileStat $stat Metadata the file had throughout the read.
	 * @param string   $hash Content hash of the bytes read.
	 * @param int      $at   Time the metadata was checked after the read.
	 */
	public function record_observed( string $path, FileStat $stat, string $hash, int $at ): void {
		$this->load( Buckets::of( $path ) );
		$this->entries[ $path ] = $this->entry( $stat ) + array(
			'h' => $hash,
			't' => $at,
		);
		$this->dirty            = true;
		$this->remember( $path );
	}

	/**
	 * Forget a file that was removed.
	 *
	 * @param string $path Portable path.
	 */
	public function forget( string $path ): void {
		$this->load( Buckets::of( $path ) );
		if ( isset( $this->entries[ $path ] ) ) {
			unset( $this->entries[ $path ] );
			$this->dirty = true;
		}
	}

	/**
	 * Portable path of a long local key, or null when it is unknown.
	 *
	 * @param string $hash Hash part of the local key.
	 */
	public function long_path( string $hash ): ?string {
		$this->load_long_paths();
		return $this->long_paths[ $hash ] ?? null;
	}

	/**
	 * Remember a path whose local key is a hash.
	 *
	 * @param string $path Portable path.
	 */
	public function remember( string $path ): void {
		$key = FileAdapter::key_for( $path );
		if ( $key === $path ) {
			return;
		}
		$this->load_long_paths();
		$hash = substr( $key, 1 );
		if ( ( $this->long_paths[ $hash ] ?? null ) !== $path ) {
			$this->long_paths[ $hash ] = $path;
			$this->long_paths_dirty    = true;
		}
	}

	/**
	 * Excluded paths found by the last scan, keyed by reason.
	 *
	 * @return array<string, list<string>>
	 */
	public function excluded(): array {
		return $this->excluded;
	}

	/**
	 * Start the counters again when a new request began.
	 */
	private function count_request(): void {
		if ( $this->stats_request !== $this->budget->request() ) {
			$this->stats_request = $this->budget->request();
			$this->stats         = array(
				'hashed_files' => 0,
				'hashed_bytes' => 0,
			);
		}
	}

	/**
	 * Counters for the current request.
	 *
	 * @return array{hashed_files: int, hashed_bytes: int}
	 */
	public function stats(): array {
		return $this->stats;
	}

	/**
	 * Save pending manifest changes.
	 */
	public function flush(): void {
		if ( null !== $this->loaded && $this->dirty ) {
			$this->site->storage()->write_json(
				$this->manifest_file( $this->loaded ),
				array(
					'format' => self::FORMAT,
					'chunk'  => $this->chunk_bytes,
					'bucket' => $this->loaded,
					'files'  => $this->entries,
				)
			);
			$this->dirty = false;
		}
		if ( $this->long_paths_dirty ) {
			$this->site->storage()->write_json( $this->long_paths_file(), (array) $this->long_paths );
			$this->long_paths_dirty = false;
		}
		if ( $this->waiting_dirty ) {
			if ( null === $this->waiting && array() === $this->restless ) {
				$this->site->storage()->delete( $this->waiting_file() );
			} else {
				$this->site->storage()->write_json(
					$this->waiting_file(),
					array(
						'waiting'  => $this->waiting,
						'restless' => $this->restless,
					)
				);
			}
			$this->waiting_dirty = false;
		}
	}

	/**
	 * Since when a file of this site has waited for its next hash chunk, or null when none waits.
	 */
	public function waiting_since(): ?int {
		$this->load_waiting();
		return null === $this->waiting ? null : $this->waiting['since'];
	}

	/**
	 * Give the waiting file exactly one chunk.
	 *
	 * Called by the shared budget when a planning scan starts, before anything
	 * else is hashed in the request. A file found changed on several resumes in
	 * a row is set aside as restless instead.
	 */
	public function resume_waiting(): void {
		$this->load_waiting();
		if ( null === $this->waiting ) {
			return;
		}
		$path = $this->waiting['path'];
		$file = $this->resolve( $path );
		$stat = null === $file ? null : $this->site->fs()->stat( $file );
		if ( null === $file || null === $stat || ! $stat->is_file() ) {
			$this->stop_waiting( $path );
			$this->flush();
			return;
		}
		if ( $stat->signature() !== $this->waiting['sig'] ) {
			$this->waiting['sig'] = $stat->signature();
			++$this->waiting['changes'];
			$this->waiting_dirty = true;
			if ( $this->waiting['changes'] >= self::MAX_CHANGED_RESUMES ) {
				$this->restless[ $path ] = (int) $this->site->fs_clock()->now();
				$this->waiting           = null;
				$this->flush();
				return;
			}
		} elseif ( 0 !== $this->waiting['changes'] ) {
			// Unchanged since the last resume: only changes in a row count.
			$this->waiting['changes'] = 0;
			$this->waiting_dirty      = true;
		}

		$this->load( Buckets::of( $path ) );
		$entry = $this->fresh_entry( $path, $this->entries[ $path ] ?? null, $stat, false );
		if ( ! is_string( $entry['h'] ) ) {
			try {
				$entry = $this->hash( $path, $file, $entry, 1 );
			} catch ( IncompleteWork $e ) {
				// Its chunk is saved. It stays first in line.
				$this->flush();
				return;
			}
			$this->hashed_now[ $path ] = $this->budget->request();
		}
		$this->entries[ $path ] = $entry;
		$this->dirty            = true;
		$this->stop_waiting( $path );
		$this->flush();
	}

	/**
	 * Try the restless files a scan left unhashed, last and within the budget.
	 *
	 * One that cannot be hashed now is left out of this scan, not waited for.
	 */
	private function hash_restless(): void {
		foreach ( $this->deferred as $path => $file ) {
			$path = (string) $path;
			if ( $this->budget->charged() > 0 && $this->budget->exhausted() ) {
				break;
			}
			$stat = $this->site->fs()->stat( $file );
			if ( null === $stat || ! $stat->is_file() ) {
				continue;
			}
			$this->load( Buckets::of( $path ) );
			$entry = $this->fresh_entry( $path, $this->entries[ $path ] ?? null, $stat, false );
			try {
				$this->entries[ $path ] = is_string( $entry['h'] ) ? $entry : $this->hash( $path, $file, $entry );
				$this->dirty            = true;
			} catch ( IncompleteWork $e ) {
				// Changed again, or out of budget. Its chunks, if any, are kept for the next scan.
				continue;
			}
		}
		$this->flush();
	}

	/**
	 * Summary of a bucket that held restless files, once they were tried.
	 *
	 * When one is still unhashed it is left out, and the bucket gets a summary
	 * that equals no other, so it is never recorded as settled.
	 *
	 * @param string   $bucket Bucket.
	 * @param string[] $paths  Restless files in it.
	 */
	private function open_summary( string $bucket, array $paths ): string {
		$this->load( $bucket );
		$hashed = array();
		foreach ( $this->entries as $path => $entry ) {
			if ( is_string( $entry['h'] ?? null ) ) {
				$hashed[ (string) $path ] = $entry;
			}
		}
		$unknown = false;
		foreach ( $paths as $path ) {
			if ( ! isset( $hashed[ $path ] ) ) {
				$this->left_out[] = $path;
				$unknown          = true;
			}
		}
		if ( $unknown || array() === $hashed ) {
			return self::UNKNOWN . bin2hex( random_bytes( 16 ) );
		}
		return $this->summary( $hashed );
	}

	/**
	 * Absolute path of a portable path, or null when it is unsafe or excluded.
	 *
	 * @param string $path Portable path.
	 */
	private function resolve( string $path ): ?string {
		try {
			$file = $this->site->locations()->absolute( $path, $this->site->fs() );
		} catch ( UnsafePath $e ) {
			return null;
		}
		return null === $this->site->exclusions()->reason( $path, false ) ? $file : null;
	}

	/**
	 * Scan one bucket, hash what changed and return its summary, or null when it is empty.
	 *
	 * @param string                                             $bucket Bucket.
	 * @param list<array{path: string, file: string, dir: bool}> $units  Files and directories in it.
	 * @throws IncompleteWork When hashing needs another request.
	 */
	private function scan( string $bucket, array $units ): ?string {
		$this->load( $bucket );

		$found = array();
		foreach ( $units as $unit ) {
			if ( $unit['dir'] ) {
				$this->walk( $unit['file'], $unit['path'], 1, $found );
			} else {
				$stat = $this->site->fs()->stat( $unit['file'] );
				if ( null !== $stat && $stat->is_file() ) {
					$found[ $unit['path'] ] = array( $unit['file'], $stat );
				}
			}
		}

		$entries = array();
		foreach ( $found as $path => list( $file, $stat ) ) {
			$path  = (string) $path;
			$entry = $this->fresh_entry( $path, $this->entries[ $path ] ?? null, $stat, true );
			if ( ! is_string( $entry['h'] ) && isset( $this->restless[ $path ] ) ) {
				// Tried after every other bucket, which summarizes this one.
				$this->entries[ $path ]  = $entry;
				$this->dirty             = true;
				$this->deferred[ $path ] = $file;
				$this->open[ $bucket ][] = $path;
				$entries[ $path ]        = $entry;
				$this->remember( $path );
				continue;
			}
			if ( ! is_string( $entry['h'] ) ) {
				$this->entries[ $path ] = $entry;
				try {
					$entry = $this->hash( $path, $file, $entry );
				} catch ( IncompleteWork $e ) {
					$this->dirty = true;
					$this->flush();
					throw $e;
				}
				// Saved even when a later file runs out of budget, so it is never hashed again for nothing.
				$this->entries[ $path ] = $entry;
				$this->dirty            = true;
			}
			$entries[ $path ] = $entry;
			$this->remember( $path );
		}

		if ( $entries !== $this->entries ) {
			$this->entries = $entries;
			$this->dirty   = true;
		}
		$this->scanned[ $bucket ] = $this->budget->request();

		if ( array() === $entries ) {
			return null;
		}
		if ( isset( $this->open[ $bucket ] ) ) {
			return null;
		}
		return $this->summary( $entries );
	}

	/**
	 * Summary of hashed entries.
	 *
	 * @param array<string, array<string, mixed>> $entries Entries keyed by portable path.
	 */
	private function summary( array $entries ): string {
		ksort( $entries, SORT_STRING );
		$summary = array();
		foreach ( $entries as $path => $entry ) {
			$summary[] = array( (string) $path, (int) $entry['s'], (string) $entry['h'] );
		}
		return Fingerprint::value( $summary );
	}

	/**
	 * The scan units of every location, grouped by bucket.
	 *
	 * @return array<string, list<array{path: string, file: string, dir: bool}>>
	 */
	private function units(): array {
		$units = array();
		foreach ( $this->site->locations()->all() as $location ) {
			if ( null !== $this->only && explode( '/', $this->only )[0] !== $location->key() ) {
				// A limited scan never looks at another location, not even to list its top level.
				continue;
			}
			$root = $location->root();
			$stat = $this->site->fs()->stat( $root );
			if ( null === $stat || ! $stat->is_dir() ) {
				continue;
			}

			if ( Location::MU_PLUGINS === $location->key() ) {
				$units[ Location::MU_PLUGINS ][] = array(
					'path' => Location::MU_PLUGINS,
					'file' => $root,
					'dir'  => true,
				);
				continue;
			}

			foreach ( $this->children( $root, $location->key() ) as $path => list( $file, $child ) ) {
				$name = basename( $path );
				if ( Location::UPLOADS === $location->key() && $child->is_dir() && Buckets::is_year( $name ) ) {
					foreach ( $this->children( $file, $path ) as $year_path => list( $year_file, $year_child ) ) {
						$bucket             = $year_child->is_dir() && Buckets::is_month( basename( $year_path ) ) ? $year_path : $path;
						$units[ $bucket ][] = array(
							'path' => $year_path,
							'file' => $year_file,
							'dir'  => $year_child->is_dir(),
						);
					}
					continue;
				}

				$units[ Buckets::of( $child->is_dir() ? $path . '/x' : $path ) ][] = array(
					'path' => $path,
					'file' => $file,
					'dir'  => $child->is_dir(),
				);
			}
		}

		if ( null !== $this->only ) {
			$units = array_intersect_key( $units, array( $this->only => true ) );
		}
		ksort( $units, SORT_STRING );
		return $units;
	}

	/**
	 * Collect the files below a directory into $found.
	 *
	 * @param string                                 $dir   Absolute directory.
	 * @param string                                 $path  Its portable path.
	 * @param int                                    $depth Depth below the location root.
	 * @param array<string, array{string, FileStat}> $found Files keyed by portable path.
	 */
	private function walk( string $dir, string $path, int $depth, array &$found ): void {
		if ( $depth > self::MAX_DEPTH ) {
			$this->report( Exclusions::UNSAFE_NAME, $path );
			return;
		}
		foreach ( $this->children( $dir, $path ) as $child_path => list( $file, $stat ) ) {
			if ( $stat->is_dir() ) {
				$this->walk( $file, $child_path, $depth + 1, $found );
			} else {
				$found[ $child_path ] = array( $file, $stat );
			}
		}
	}

	/**
	 * Files and directories in a directory that may be synced, keyed by portable path.
	 *
	 * Symlinks, excluded entries, special files and names that are not
	 * portable are reported and left out.
	 *
	 * @param string $dir  Absolute directory.
	 * @param string $path Its portable path.
	 * @return array<string, array{string, FileStat}>
	 */
	private function children( string $dir, string $path ): array {
		$children = array();
		foreach ( $this->site->fs()->list_dir( $dir ) as $name ) {
			$child = $path . '/' . PortableName::encode( $name );
			try {
				PathGuard::normalize( $child );
			} catch ( UnsafePath $e ) {
				$this->report( Exclusions::UNSAFE_NAME, self::printable( $child ) );
				continue;
			}

			$file = $dir . '/' . $name;
			$stat = $this->site->fs()->stat( $file );
			if ( null === $stat ) {
				continue;
			}
			if ( $stat->is_link() ) {
				$this->report( Exclusions::SYMLINK, $child );
				continue;
			}
			if ( ! $stat->is_file() && ! $stat->is_dir() ) {
				continue;
			}

			$reason = $this->site->exclusions()->match( $child, $stat->is_dir() );
			if ( null !== $reason ) {
				if ( Exclusions::TEMPORARY === $reason && $this->remove_stale_partial( $file, $name, $stat ) ) {
					continue;
				}
				$this->report( $reason, $child );
				continue;
			}

			$children[ $child ] = array( $file, $stat );
		}
		return $children;
	}

	/**
	 * Remove a partial transfer file left behind by a cancelled or conflicted transfer.
	 *
	 * Only files with the engine's own partial file name that nothing wrote to
	 * for a day are removed. A running transfer writes to its file every request.
	 *
	 * @param string   $file Absolute path.
	 * @param string   $name File name.
	 * @param FileStat $stat Metadata.
	 * @return bool True when it was removed.
	 */
	private function remove_stale_partial( string $file, string $name, FileStat $stat ): bool {
		if ( ! $stat->is_file() || 1 !== preg_match( '/^\.sb-[0-9a-f]{16}\.part$/', $name ) ) {
			return false;
		}
		if ( $stat->modified_at() >= (int) $this->site->fs_clock()->now() - self::STALE_PARTIAL ) {
			return false;
		}
		try {
			$this->site->fs()->delete( $file );
		} catch ( \RuntimeException $e ) {
			return false;
		}
		return true;
	}

	/**
	 * An entry whose hash can be reused, or a new unhashed entry for the current metadata.
	 *
	 * A partially hashed entry with unchanged metadata keeps its chunk hashes.
	 *
	 * @param string                    $path  Portable path.
	 * @param array<string, mixed>|null $entry Previous entry.
	 * @param FileStat                  $stat  Current metadata.
	 * @param bool                      $scan  Whether a planning scan asks, which may use the hash resumed first in this request.
	 * @return array<string, mixed>
	 */
	private function fresh_entry( string $path, ?array $entry, FileStat $stat, bool $scan ): array {
		$fresh = $this->entry( $stat );
		if ( null === $entry || array( $entry['s'] ?? null, $entry['m'] ?? null, $entry['c'] ?? null, $entry['i'] ?? null ) !== $stat->signature() ) {
			return $fresh + array( 'h' => null );
		}

		if ( is_string( $entry['h'] ?? null ) ) {
			// A file the engine wrote is trusted like any other only once it settled: rewritten in place
			// with the same size in the second it was written, it keeps the same size, times and inode
			// (review of rc.12). It is hashed once more, and then trusted as usual.
			$settled = $stat->changed_at() < (int) ( $entry['t'] ?? 0 ) - 1;
			// Copied while staging was created, before code there could run (record_copied()).
			$copied = isset( $entry['k'] ) && $stat->changed_at() < (int) $entry['k'];
			// The file hashed first in this request, otherwise a file that keeps changing would need it again at once.
			$now = $scan && ( $this->hashed_now[ $path ] ?? 0 ) === $this->budget->request();
			if ( $scan ) {
				unset( $this->hashed_now[ $path ] );
			}
			if ( $settled || $copied || $now ) {
				return $entry;
			}
			return $fresh + array( 'h' => null );
		}

		return $fresh + array(
			'h' => null,
			'p' => is_array( $entry['p'] ?? null ) ? array_values( array_map( 'strval', $entry['p'] ) ) : array(),
		);
	}

	/**
	 * Metadata part of an entry.
	 *
	 * @param FileStat $stat Metadata.
	 * @return array<string, int>
	 */
	private function entry( FileStat $stat ): array {
		list( $size, $mtime, $ctime, $inode ) = $stat->signature();
		return array(
			's' => $size,
			'm' => $mtime,
			'c' => $ctime,
			'i' => $inode,
		);
	}

	/**
	 * Hash a file chunk by chunk within the work budget.
	 *
	 * @param string               $path  Portable path.
	 * @param string               $file  Absolute path.
	 * @param array<string, mixed> $entry Entry with any partial chunk hashes.
	 * @param int                  $max   Most chunks to hash now, 0 for as many as the budget allows.
	 * @return array<string, mixed> Entry with its content hash.
	 * @throws IncompleteWork When the budget runs out first, or the file changed while it was hashed.
	 */
	private function hash( string $path, string $file, array $entry, int $max = 0 ): array {
		$size   = (int) $entry['s'];
		$chunks = is_array( $entry['p'] ?? null ) ? $entry['p'] : array();
		$total  = ContentHash::chunk_count( $size, $this->chunk_bytes );

		$this->count_request();
		$done  = count( $chunks );
		$start = $done;
		while ( $done < $total ) {
			// At least one chunk per request, so a tight budget cannot stall a job.
			if ( ( $this->budget->charged() > 0 && $this->budget->exhausted() ) || ( $max > 0 && $done - $start >= $max ) ) {
				$entry['p']             = $chunks;
				$this->entries[ $path ] = $entry;
				$this->dirty            = true;
				$progress               = array(
					'path'  => $path,
					'bytes' => min( $size, $done * $this->chunk_bytes ),
					'total' => $size,
				);
				$this->wait( $path, $entry );
				throw new IncompleteWork( 'hashing', $progress ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Progress data, never rendered as HTML.
			}

			$offset   = $done * $this->chunk_bytes;
			$length   = min( $this->chunk_bytes, $size - $offset );
			$bytes    = $length > 0 ? $this->site->fs()->read( $file, $offset, $length ) : '';
			$chunks[] = ContentHash::chunk( $bytes );
			++$done;

			$this->budget->charge( strlen( $bytes ) );
			$this->stats['hashed_bytes'] += strlen( $bytes );
		}

		$after = $this->site->fs()->stat( $file );
		if ( null === $after || $after->signature() !== array( $entry['s'], $entry['m'], $entry['c'], $entry['i'] ) ) {
			// Changed while hashing. Start again next time.
			unset( $this->entries[ $path ] );
			$this->dirty = true;
			$this->wait( $path, $entry );
			throw new IncompleteWork( 'hashing', array( 'path' => $path ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Progress data, never rendered as HTML.
		}

		++$this->stats['hashed_files'];
		$this->stop_waiting( $path );
		unset( $entry['p'], $entry['w'], $entry['k'] );
		$entry['h'] = ContentHash::of_chunks( $chunks );
		$entry['t'] = (int) $this->site->fs_clock()->now();
		return $entry;
	}

	/**
	 * Load a bucket manifest, saving the previously loaded one.
	 *
	 * @param string $bucket Bucket.
	 */
	private function load( string $bucket ): void {
		if ( $bucket === $this->loaded ) {
			return;
		}
		$this->flush();

		$data          = $this->site->storage()->read_json( $this->manifest_file( $bucket ) );
		$this->entries = array();
		if ( is_array( $data ) && self::FORMAT === ( $data['format'] ?? null ) && ( $data['chunk'] ?? null ) === $this->chunk_bytes && ( $data['bucket'] ?? null ) === $bucket && is_array( $data['files'] ?? null ) ) {
			foreach ( $data['files'] as $path => $entry ) {
				if ( is_array( $entry ) ) {
					$this->entries[ (string) $path ] = $entry;
				}
			}
		}
		$this->loaded = $bucket;
		$this->dirty  = false;
	}

	/**
	 * Load the long path index.
	 */
	private function load_long_paths(): void {
		if ( null !== $this->long_paths ) {
			return;
		}
		$this->long_paths = array();
		foreach ( (array) $this->site->storage()->read_json( $this->long_paths_file() ) as $hash => $path ) {
			if ( is_string( $path ) ) {
				$this->long_paths[ (string) $hash ] = $path;
			}
		}
	}

	/**
	 * Record a file that needs another request, unless an older one already waits.
	 *
	 * Restless files never wait: they are tried last instead.
	 *
	 * @param string               $path  Portable path.
	 * @param array<string, mixed> $entry Its entry, for the metadata it was hashed with.
	 */
	private function wait( string $path, array $entry ): void {
		$this->load_waiting();
		if ( null === $this->waiting && ! isset( $this->restless[ $path ] ) ) {
			$this->waiting       = array(
				'path'    => $path,
				'since'   => (int) $this->site->fs_clock()->now(),
				'sig'     => array( (int) $entry['s'], (int) $entry['m'], (int) $entry['c'], (int) $entry['i'] ),
				'changes' => 0,
			);
			$this->waiting_dirty = true;
		}
	}

	/**
	 * Clear the waiting or restless record of a path that was hashed or is gone.
	 *
	 * @param string $path Portable path.
	 */
	private function stop_waiting( string $path ): void {
		$this->load_waiting();
		if ( null !== $this->waiting && $this->waiting['path'] === $path ) {
			$this->waiting       = null;
			$this->waiting_dirty = true;
		}
		if ( isset( $this->restless[ $path ] ) ) {
			unset( $this->restless[ $path ] );
			$this->waiting_dirty = true;
		}
	}

	/**
	 * Read the waiting record once.
	 */
	private function load_waiting(): void {
		if ( $this->waiting_loaded ) {
			return;
		}
		$this->waiting_loaded = true;
		$data                 = $this->site->storage()->read_json( $this->waiting_file() );
		$oldest               = (int) $this->site->fs_clock()->now() - self::RECORD_TTL;
		$waiting              = is_array( $data['waiting'] ?? null ) ? $data['waiting'] : array();
		$sig                  = $waiting['sig'] ?? null;
		if ( is_string( $waiting['path'] ?? null ) && '' !== $waiting['path'] && is_int( $waiting['since'] ?? null ) && is_int( $waiting['changes'] ?? null ) && is_array( $sig ) && 4 === count( $sig ) ) {
			if ( $waiting['since'] > $oldest ) {
				$this->waiting = array(
					'path'    => $waiting['path'],
					'since'   => $waiting['since'],
					'sig'     => array_values( array_map( 'intval', $sig ) ),
					'changes' => $waiting['changes'],
				);
			} else {
				$this->waiting_dirty = true;
			}
		}
		foreach ( is_array( $data['restless'] ?? null ) ? $data['restless'] : array() as $path => $since ) {
			if ( is_int( $since ) && $since > $oldest ) {
				$this->restless[ (string) $path ] = $since;
			} else {
				$this->waiting_dirty = true;
			}
		}
	}

	/**
	 * Record of the file waiting for its next hash chunk.
	 */
	private function waiting_file(): string {
		$storage = $this->site->storage();
		return $storage->path( ProtectedStorage::AREA_MANIFESTS, $storage->name( ProtectedStorage::AREA_MANIFESTS, 'hash-waiting', 'json' ) );
	}

	/**
	 * Manifest file of a bucket.
	 *
	 * @param string $bucket Bucket.
	 */
	private function manifest_file( string $bucket ): string {
		$storage = $this->site->storage();
		return $storage->path( ProtectedStorage::AREA_MANIFESTS, $storage->name( ProtectedStorage::AREA_MANIFESTS, 'bucket:' . $bucket, 'json' ) );
	}

	/**
	 * Long path index file.
	 */
	private function long_paths_file(): string {
		$storage = $this->site->storage();
		return $storage->path( ProtectedStorage::AREA_MANIFESTS, $storage->name( ProtectedStorage::AREA_MANIFESTS, 'long-paths', 'json' ) );
	}

	/**
	 * Add a path to the exclusion report.
	 *
	 * @param string $reason Reason.
	 * @param string $path   Portable path.
	 */
	private function report( string $reason, string $path ): void {
		if ( count( $this->excluded[ $reason ] ?? array() ) < self::REPORT_LIMIT ) {
			$this->excluded[ $reason ][] = $path;
		}
	}

	/**
	 * A path made safe to show, with control characters and invalid bytes replaced.
	 *
	 * @param string $path Path.
	 */
	private static function printable( string $path ): string {
		$path = (string) preg_replace( '/[\x00-\x1F\x7F]/', '?', $path );
		return 1 === preg_match( '//u', $path ) ? $path : (string) preg_replace( '/[\x80-\xFF]/', '?', $path );
	}
}
