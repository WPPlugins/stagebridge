<?php
/**
 * Cross-environment operation lease.
 *
 * Production and staging use different options tables, so destructive jobs
 * coordinate through one lock directory under the production uploads tree.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class StageBridge_Operation_Lock {

    const STALE_AFTER = 2 * HOUR_IN_SECONDS;
    const QUIET_PROGRESS_STALE_AFTER = 5 * MINUTE_IN_SECONDS;

    private $root;
    private $directory;

    public function __construct( $root = '' ) {
        $this->root = $root ? trailingslashit( wp_normalize_path( $root ) ) : $this->get_coordinator_root();
        $this->directory = $this->get_coordinator_directory();
    }

    public function acquire( $operation, $owner ) {
        $operation = sanitize_key( $operation );
        $owner     = sanitize_key( $owner );
        if ( '' === $operation || '' === $owner || '' === $this->root ) {
            return new WP_Error( 'operation_lock_invalid', 'StageBridge could not identify this operation safely.' );
        }

        $filesystem = stagebridge_wp_filesystem();
        if ( is_wp_error( $filesystem ) ) {
            return $filesystem;
        }

        $parent = dirname( $this->directory );
        if ( ! wp_mkdir_p( $parent ) ) {
            return new WP_Error( 'operation_lock_parent', 'StageBridge could not create its operation lock directory.' );
        }
        if ( ! file_exists( trailingslashit( $parent ) . 'index.php' ) ) {
            stagebridge_write_local_file( trailingslashit( $parent ) . 'index.php', "<?php\n// Silence is golden.\n" );
        }
        if ( ! file_exists( trailingslashit( $parent ) . '.htaccess' ) ) {
            stagebridge_write_local_file( trailingslashit( $parent ) . '.htaccess', "Deny from all\n" );
        }

        $existing = $this->read();
        if ( $existing ) {
            if ( $this->has_finished_progress( $existing ) ) {
                $filesystem->rmdir( $this->directory, true );
            } elseif ( hash_equals( (string) ( $existing['owner'] ?? '' ), $owner ) ) {
                return $this->heartbeat( $owner );
            } else {
                $age = time() - (int) ( $existing['heartbeat'] ?? $existing['created_at'] ?? time() );
                if ( $age < self::STALE_AFTER ) {
                    if ( $this->appears_abandoned( $existing ) ) {
                        $filesystem->rmdir( $this->directory, true );
                    } else {
                        return new WP_Error(
                            'stagebridge_operation_busy',
                            sprintf( 'Another StageBridge %s operation is already running.', sanitize_text_field( $existing['operation'] ?? 'site' ) )
                        );
                    }
                } else {
                    $filesystem->rmdir( $this->directory, true );
                }
            }
        } elseif ( $filesystem->is_dir( $this->directory ) ) {
            $mtime = method_exists( $filesystem, 'mtime' ) ? (int) $filesystem->mtime( $this->directory ) : time();
            if ( time() - $mtime < self::STALE_AFTER ) {
                return new WP_Error( 'stagebridge_operation_busy', 'Another StageBridge operation is starting. Please retry shortly.' );
            }
            $filesystem->rmdir( $this->directory, true );
        }

        if ( ! $filesystem->mkdir( $this->directory, FS_CHMOD_DIR ) ) {
            return new WP_Error( 'stagebridge_operation_busy', 'Another StageBridge operation acquired the site lock first.' );
        }

        $state = array(
            'operation' => $operation,
            'owner'     => $owner,
            'user_id'   => get_current_user_id(),
            'created_at'=> time(),
            'heartbeat' => time(),
        );
        if ( ! stagebridge_write_local_file_atomic( $this->state_path(), $this->encode_state( $state ) ) ) {
            $filesystem->rmdir( $this->directory, true );
            return new WP_Error( 'operation_lock_write', 'StageBridge could not persist the operation lock.' );
        }

        return true;
    }

    public function force_release() {
        $state = $this->read();
        $filesystem = stagebridge_wp_filesystem();
        if ( is_wp_error( $filesystem ) ) {
            return $filesystem;
        }
        if ( $filesystem->is_dir( $this->directory ) ) {
            $filesystem->rmdir( $this->directory, true );
        }
        return $state;
    }

    public function heartbeat( $owner ) {
        $owner = sanitize_key( $owner );
        $state = $this->read();
        if ( ! $state || '' === $owner || ! hash_equals( (string) ( $state['owner'] ?? '' ), $owner ) ) {
            return new WP_Error( 'operation_lock_lost', 'This operation no longer owns the StageBridge site lock.' );
        }
        $state['heartbeat'] = time();
        return stagebridge_write_local_file_atomic( $this->state_path(), $this->encode_state( $state ) )
            ? true
            : new WP_Error( 'operation_lock_heartbeat', 'StageBridge could not refresh the operation lock.' );
    }

    public function release( $owner ) {
        $owner = sanitize_key( $owner );
        $state = $this->read();
        if ( ! $state || '' === $owner || ! hash_equals( (string) ( $state['owner'] ?? '' ), $owner ) ) {
            return false;
        }
        $filesystem = stagebridge_wp_filesystem();
        return ! is_wp_error( $filesystem ) && $filesystem->rmdir( $this->directory, true );
    }

    public function read() {
        $path = $this->state_path();
        if ( ! file_exists( $path ) ) {
            return array();
        }
        $contents = stagebridge_read_local_file( $path );
        $newline  = strpos( $contents, "\n" );
        if ( false === $newline || '<?php exit; ?>' !== trim( substr( $contents, 0, $newline ) ) ) {
            return array();
        }
        $state = json_decode( substr( $contents, $newline + 1 ), true );
        return is_array( $state ) ? $state : array();
    }

    private function state_path() {
        return trailingslashit( $this->directory ) . 'owner.php';
    }

    private function appears_abandoned( $state ) {
        if ( ! class_exists( 'StageBridge_Progress' ) ) {
            return false;
        }

        $progress = StageBridge_Progress::get_raw();
        if ( ! is_array( $progress ) || 'running' !== (string) ( $progress['status'] ?? '' ) ) {
            return false;
        }

        $operation = sanitize_key( (string) ( $state['operation'] ?? '' ) );
        $progress_operation = sanitize_key( (string) ( $progress['operation'] ?? '' ) );
        if ( '' !== $operation && '' !== $progress_operation && $operation !== $progress_operation ) {
            return false;
        }

        $updated = isset( $progress['updated'] ) ? strtotime( (string) $progress['updated'] ) : 0;
        if ( ! $updated ) {
            return false;
        }

        return time() - $updated > self::QUIET_PROGRESS_STALE_AFTER;
    }

    private function has_finished_progress( $state ) {
        if ( ! class_exists( 'StageBridge_Progress' ) ) {
            return false;
        }

        $progress = StageBridge_Progress::get_raw();
        if ( ! is_array( $progress ) ) {
            return false;
        }

        $status = (string) ( $progress['status'] ?? '' );
        if ( ! in_array( $status, array( 'complete', 'failed' ), true ) ) {
            return false;
        }

        $operation = sanitize_key( (string) ( $state['operation'] ?? '' ) );
        $progress_operation = sanitize_key( (string) ( $progress['operation'] ?? '' ) );
        return '' === $operation || '' === $progress_operation || $operation === $progress_operation;
    }

    private function encode_state( $state ) {
        return "<?php exit; ?>\n" . wp_json_encode( $state );
    }

    private function get_coordinator_root() {
        if ( defined( 'STAGEBRIDGE_IS_STAGING' ) && STAGEBRIDGE_IS_STAGING && defined( 'STAGEBRIDGE_PRODUCTION_PATH' ) && STAGEBRIDGE_PRODUCTION_PATH ) {
            return trailingslashit( wp_normalize_path( STAGEBRIDGE_PRODUCTION_PATH ) );
        }
        return stagebridge_site_root_path();
    }

    private function get_coordinator_directory() {
        $is_staging = defined( 'STAGEBRIDGE_IS_STAGING' ) && STAGEBRIDGE_IS_STAGING;

        if ( $is_staging && defined( 'STAGEBRIDGE_PRODUCTION_UPLOADS_PATH' ) && STAGEBRIDGE_PRODUCTION_UPLOADS_PATH ) {
            $uploads = trailingslashit( wp_normalize_path( STAGEBRIDGE_PRODUCTION_UPLOADS_PATH ) );
        } elseif ( ! $is_staging ) {
            $uploads = stagebridge_uploads_base_dir();
        } else {
            $uploads = $this->root . trailingslashit( stagebridge_uploads_relative_path() );
        }

        return trailingslashit( wp_normalize_path( $uploads ) ) . 'stagebridge/locks/active-operation';
    }
}
