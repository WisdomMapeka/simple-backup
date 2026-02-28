<?php
/**
 * Plugin Name: Simple Backup
 * Description: Create a manual backup of your database and wp-content folder.
 * Version: 1.0
 * Author: Your Name
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Prevent direct access
}

class Simple_Backup {

    /**
     * Constructor – hooks into admin menu.
     */
    public function __construct() {
        add_action( 'admin_menu', array( $this, 'add_admin_menu' ) );
        add_action( 'admin_post_simple_backup_create', array( $this, 'handle_backup_request' ) );
    }

    /**
     * Add the admin menu page under Tools.
     */
    public function add_admin_menu() {
        add_management_page(
            'Simple Backup',
            'Simple Backup',
            'manage_options',
            'simple-backup',
            array( $this, 'render_admin_page' )
        );
    }

    /**
     * Render the admin page with the backup button.
     */
    public function render_admin_page() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( 'You do not have sufficient permissions.' );
        }
        ?>
        <div class="wrap">
            <h1>Simple Backup</h1>
            <p>Click the button below to create a backup of your database and <code>wp-content</code> folder. The backup will be downloaded as a ZIP file.</p>
            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                <?php wp_nonce_field( 'simple_backup_action', 'simple_backup_nonce' ); ?>
                <input type="hidden" name="action" value="simple_backup_create">
                <?php submit_button( 'Create Backup Now', 'primary', 'submit', false ); ?>
            </form>
        </div>
        <?php
    }

    /**
     * Handle the backup creation request.
     */
    public function handle_backup_request() {
        // Verify nonce and capabilities
        if ( ! isset( $_POST['simple_backup_nonce'] ) || ! wp_verify_nonce( $_POST['simple_backup_nonce'], 'simple_backup_action' ) ) {
            wp_die( 'Security check failed.' );
        }
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( 'You do not have permission to create backups.' );
        }

        // Create the backup
        $backup_file = $this->create_backup();

        if ( $backup_file && file_exists( $backup_file ) ) {
            // Force download
            header( 'Content-Description: File Transfer' );
            header( 'Content-Type: application/zip' );
            header( 'Content-Disposition: attachment; filename="' . basename( $backup_file ) . '"' );
            header( 'Expires: 0' );
            header( 'Cache-Control: must-revalidate' );
            header( 'Pragma: public' );
            header( 'Content-Length: ' . filesize( $backup_file ) );
            readfile( $backup_file );

            // Delete the temporary file after download (optional)
            unlink( $backup_file );
            exit;
        } else {
            wp_die( 'Backup creation failed.' );
        }
    }

    /**
     * Generate the database dump and zip it with wp-content.
     *
     * @return string|false Path to the created ZIP file, or false on failure.
     */
    private function create_backup() {
        // Create a temporary directory in the system temp folder
        $temp_dir = get_temp_dir() . 'simple-backup-' . uniqid();
        if ( ! wp_mkdir_p( $temp_dir ) ) {
            return false;
        }

        // 1. Create database dump
        $sql_file = $temp_dir . '/database.sql';
        if ( ! $this->export_database( $sql_file ) ) {
            return false;
        }

        // 2. Copy wp-content folder to temp dir
        $wp_content = WP_CONTENT_DIR;
        $dest_wp_content = $temp_dir . '/wp-content';
        if ( ! $this->copy_directory( $wp_content, $dest_wp_content ) ) {
            return false;
        }

        // 3. Create ZIP archive
        $zip_file = get_temp_dir() . 'backup-' . date( 'Y-m-d-H-i-s' ) . '.zip';
        if ( ! $this->create_zip( $temp_dir, $zip_file ) ) {
            return false;
        }

        // 4. Clean up temporary directory
        $this->delete_directory( $temp_dir );

        return $zip_file;
    }

    /**
     * Export all database tables to an SQL file.
     *
     * @param string $file Path to the output SQL file.
     * @return bool True on success, false on failure.
     */
    private function export_database( $file ) {
        global $wpdb;

        $tables = $wpdb->get_col( 'SHOW TABLES' );
        if ( empty( $tables ) ) {
            return false;
        }

        $sql = "-- Database backup generated on " . date( 'Y-m-d H:i:s' ) . "\n\n";

        foreach ( $tables as $table ) {
            // Table structure
            $create = $wpdb->get_row( "SHOW CREATE TABLE `$table`", ARRAY_N );
            if ( isset( $create[1] ) ) {
                $sql .= "\n\n" . $create[1] . ";\n\n";
            }

            // Table data
            $rows = $wpdb->get_results( "SELECT * FROM `$table`", ARRAY_A );
            if ( ! empty( $rows ) ) {
                foreach ( $rows as $row ) {
                    $values = array_map( array( $this, 'escape_sql_value' ), array_values( $row ) );
                    $sql .= "INSERT INTO `$table` VALUES (" . implode( ', ', $values ) . ");\n";
                }
            }
        }

        return file_put_contents( $file, $sql ) !== false;
    }

    /**
     * Escape a value for SQL INSERT.
     *
     * @param mixed $value
     * @return string
     */
    private function escape_sql_value( $value ) {
        if ( is_null( $value ) ) {
            return 'NULL';
        }
        return "'" . esc_sql( $value ) . "'";
    }

    /**
     * Recursively copy a directory.
     *
     * @param string $source
     * @param string $destination
     * @return bool
     */
    private function copy_directory( $source, $destination ) {
        if ( ! is_dir( $source ) ) {
            return false;
        }
        if ( ! wp_mkdir_p( $destination ) ) {
            return false;
        }

        $dir = opendir( $source );
        while ( false !== ( $file = readdir( $dir ) ) ) {
            if ( $file == '.' || $file == '..' ) {
                continue;
            }
            $src = $source . '/' . $file;
            $dst = $destination . '/' . $file;

            if ( is_dir( $src ) ) {
                // Exclude the temporary backup folder if it somehow appears (should not happen)
                if ( strpos( $src, 'simple-backup-' ) !== false ) {
                    continue;
                }
                $this->copy_directory( $src, $dst );
            } else {
                copy( $src, $dst );
            }
        }
        closedir( $dir );
        return true;
    }

    /**
     * Create a ZIP archive from a source directory.
     *
     * @param string $source_dir
     * @param string $zip_file
     * @return bool
     */
    private function create_zip( $source_dir, $zip_file ) {
        if ( ! class_exists( 'ZipArchive' ) ) {
            return false;
        }

        $zip = new ZipArchive();
        if ( $zip->open( $zip_file, ZipArchive::CREATE | ZipArchive::OVERWRITE ) !== true ) {
            return false;
        }

        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator( $source_dir ),
            RecursiveIteratorIterator::LEAVES_ONLY
        );

        foreach ( $files as $file ) {
            if ( ! $file->isDir() ) {
                $relative_path = substr( $file->getRealPath(), strlen( $source_dir ) + 1 );
                $zip->addFile( $file->getRealPath(), $relative_path );
            }
        }

        $zip->close();
        return file_exists( $zip_file );
    }

    /**
     * Recursively delete a directory.
     *
     * @param string $dir
     */
    private function delete_directory( $dir ) {
        if ( ! is_dir( $dir ) ) {
            return;
        }
        $files = array_diff( scandir( $dir ), array( '.', '..' ) );
        foreach ( $files as $file ) {
            $path = $dir . '/' . $file;
            is_dir( $path ) ? $this->delete_directory( $path ) : unlink( $path );
        }
        rmdir( $dir );
    }
}

// Initialize the plugin
new Simple_Backup();