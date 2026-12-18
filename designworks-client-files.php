<?php
/**
 * Plugin Name: DesignWorks Client Files
 * Description: Private company workspaces for sharing files through WordPress.
 * Version: 1.0.2
 * Requires at least: 6.8
 * Requires PHP: 8.1
 * Author: DesignWorks Technical Services
 * License: GPL-2.0-or-later
 * Text Domain: designworks-client-files
 */
defined( 'ABSPATH' ) || exit;

final class DWCF_Client_Files {
	const USER = 'dwcf_company';
	const PAGE = 'dwcf_portal_page';
	const LEGACY_HEADER = "<?php http_response_code(404); exit; __halt_compiler();\n";
	const CIPHER = 'aes-256-gcm';
	const CHUNK_BYTES = 65536;

	private static function table( string $name ): string {
		global $wpdb;
		return $wpdb->prefix . 'dwcf_' . $name;
	}

	public static function activate(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$companies = self::table( 'companies' );
		$files = self::table( 'files' );
		$collate = $wpdb->get_charset_collate();
		dbDelta( "CREATE TABLE $companies (
			id bigint unsigned NOT NULL AUTO_INCREMENT,
			name varchar(160) NOT NULL,
			quota bigint unsigned NOT NULL,
			PRIMARY KEY  (id)
		) $collate;" );
		dbDelta( "CREATE TABLE $files (
			id char(36) NOT NULL,
			company bigint unsigned NOT NULL,
			folder_id char(36) NOT NULL DEFAULT '',
			name varchar(220) NOT NULL,
			mime varchar(120) NOT NULL DEFAULT '',
			bytes bigint unsigned NOT NULL DEFAULT 0,
			trash tinyint unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			KEY company_folder (company,folder_id,trash)
		) $collate;" );
		self::ensure_chunk_table();
		add_option( 'dwcf_storage_id', wp_generate_uuid4() );
		if ( ! get_post( (int) get_option( self::PAGE ) ) ) {
			$id = wp_insert_post( array( 'post_title' => 'Client Files', 'post_name' => 'client-files', 'post_content' => '[designworks_client_files]', 'post_type' => 'page', 'post_status' => 'publish' ), true );
			if ( ! is_wp_error( $id ) ) {
				update_option( self::PAGE, $id );
			}
		}
	}

	public static function boot(): void {
		register_activation_hook( __FILE__, array( self::class, 'activate' ) );
		add_shortcode( 'designworks_client_files', array( self::class, 'portal' ) );
		add_action( 'template_redirect', array( self::class, 'private_page' ) );
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		foreach ( array( 'manage', 'change', 'download' ) as $action ) {
			add_action( 'admin_post_dwcf_' . $action, array( self::class, $action ) );
			add_action( 'admin_post_nopriv_dwcf_' . $action, array( self::class, 'deny' ) );
		}
	}

	public static function private_page(): void {
		$page = get_queried_object();
		if ( $page instanceof WP_Post && has_shortcode( $page->post_content, 'designworks_client_files' ) ) {
			if ( ! defined( 'DONOTCACHEPAGE' ) ) {
				define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Standard cache-plugin signal.
			}
			nocache_headers();
			header( 'X-Robots-Tag: noindex, nofollow' );
			wp_enqueue_style( 'dwcf-client-files', plugins_url( 'portal.css', __FILE__ ), array(), '1.0.0' );
		}
	}

	private static function input( array $source, string $key ): string {
		return isset( $source[ $key ] ) && is_string( $source[ $key ] ) ? sanitize_text_field( wp_unslash( $source[ $key ] ) ) : '';
	}

	private static function id( array $source, string $key ): string {
		$id = self::input( $source, $key );
		return wp_is_uuid( $id, 4 ) ? strtolower( $id ) : '';
	}

	private static function company( int $id ): ?object {
		global $wpdb;
		$table = self::table( 'companies' );
		return $id > 0 ? $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE id = %d", $table, $id ) ) : null; // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Private plugin tables require fresh access and quota reads.
	}

	private static function mine(): ?object {
		return self::company( (int) get_user_meta( get_current_user_id(), self::USER, true ) );
	}

	private static function item( int $company, string $id ): ?object {
		global $wpdb;
		$table = self::table( 'files' );
		return $id ? $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE company = %d AND id = %s", $table, $company, $id ) ) : null; // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Private plugin tables require fresh access and quota reads.
	}

	private static function used( int $company ): int {
		global $wpdb;
		$table = self::table( 'files' );
		$sum = $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(bytes),0) FROM %i WHERE company = %d", $table, $company ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Private plugin tables require fresh access and quota reads.
		if ( null === $sum ) {
			throw new RuntimeException( 'storage' );
		}
		return (int) $sum;
	}

	private static function within( string $path, string $root ): bool {
		$path = strtolower( untrailingslashit( wp_normalize_path( $path ) ) );
		$root = strtolower( untrailingslashit( wp_normalize_path( $root ) ) );
		return $path === $root || str_starts_with( $path, $root . '/' );
	}

	private static function ensure_chunk_table(): bool {
		global $wpdb;
		if ( '1' === get_option( 'dwcf_chunk_schema' ) ) {
			return true;
		}
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table = self::table( 'chunks' );
		$collate = $wpdb->get_charset_collate();
		dbDelta( "CREATE TABLE $table (
			file_id char(36) NOT NULL,
			chunk_index bigint unsigned NOT NULL,
			payload mediumtext NOT NULL,
			PRIMARY KEY  (file_id,chunk_index)
		) $collate;" );
		if ( false === $wpdb->query( $wpdb->prepare( 'SELECT payload FROM %i LIMIT 0', $table ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Probe the private table after installing its schema.
			return false;
		}
		update_option( 'dwcf_chunk_schema', '1' );
		return true;
	}

	private static function storage(): string {
		$uploads = wp_upload_dir( null, false );
		$id = get_option( 'dwcf_storage_id' );
		if ( ! self::ensure_chunk_table() || $uploads['error'] || ! wp_is_uuid( (string) $id, 4 ) || ! function_exists( 'openssl_encrypt' ) || ! in_array( self::CIPHER, openssl_get_cipher_methods(), true ) ) {
			throw new RuntimeException( 'storage' );
		}
		if ( ! wp_mkdir_p( $uploads['basedir'] ) ) {
			throw new RuntimeException( 'storage' );
		}
		$base = realpath( $uploads['basedir'] );
		if ( ! $base ) {
			throw new RuntimeException( 'storage' );
		}
		$root = $base . '/designworks-client-files';
		$target = $root . '/' . $id;
		if ( is_link( $root ) || is_link( $target ) || ! wp_mkdir_p( $target ) || ! is_readable( $target ) || ! wp_is_writable( $target ) ) {
			throw new RuntimeException( 'storage' );
		}
		$deny = "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder Allow,Deny\nDeny from all\n</IfModule>\n";
		self::protect_file( $root . '/.htaccess', $deny );
		// Leave an existing index alone. Fresh installations use an empty file.
		$index = $root . '/index.php';
		if ( ! is_file( $index ) ) {
			self::protect_file( $index, '' );
		}
		self::protect_file( $target . '/.dwcf-owner', $id );
		return $target;
	}

	private static function protect_file( string $path, string $contents ): void {
		if ( is_link( $path ) ) {
			throw new RuntimeException( 'storage' );
		}
		$owner = fopen( $path, 'c+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Initialise a protection file under a filesystem lock.
		if ( ! $owner ) {
			throw new RuntimeException( 'storage' );
		}
		try {
			if ( ! flock( $owner, LOCK_EX ) ) {
				throw new RuntimeException( 'storage' );
			}
			$stored = stream_get_contents( $owner, strlen( $contents ) + 1 );
			if ( '' === $stored ) {
				if ( strlen( $contents ) !== fwrite( $owner, $contents ) || ! fflush( $owner ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- The protection file is local and locked.
					throw new RuntimeException( 'storage' );
				}
			} elseif ( $stored !== $contents ) {
				throw new RuntimeException( 'storage' );
			}
		} finally {
			fclose( $owner ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- A local stream is required for downloads or file locking.
		}
	}

	private static function file_key(): string {
		$encoded = get_option( 'dwcf_file_key' );
		if ( false === $encoded ) {
			add_option( 'dwcf_file_key', base64_encode( random_bytes( 32 ) ), '', false );
			$encoded = get_option( 'dwcf_file_key' );
		}
		$key = is_string( $encoded ) ? base64_decode( $encoded, true ) : false;
		if ( false === $key || 32 !== strlen( $key ) ) {
			throw new RuntimeException( 'storage' );
		}
		return $key;
	}

	private static function legacy_plain_path( string $file_id ): string {
		$public = isset( $_SERVER['DOCUMENT_ROOT'] ) && is_string( $_SERVER['DOCUMENT_ROOT'] ) ? realpath( wp_unslash( $_SERVER['DOCUMENT_ROOT'] ) ) : false; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Canonicalize the server-provided path before checking legacy storage.
		$wp_root = realpath( ABSPATH );
		$id = get_option( 'dwcf_storage_id' );
		if ( ! $public || ! $wp_root || ! wp_is_uuid( (string) $id, 4 ) ) {
			return '';
		}
		// 1.0.0 stored files outside the web root. Read them only for an in-place upgrade.
		$old_path = defined( 'DWCF_PRIVATE_STORAGE' ) && is_string( DWCF_PRIVATE_STORAGE ) && DWCF_PRIVATE_STORAGE ? DWCF_PRIVATE_STORAGE : dirname( $public ) . '/dwcf-private-' . $id;
		$old = realpath( $old_path );
		if ( ! $old || is_link( $old_path ) || self::within( $old, $public ) || self::within( $old, $wp_root ) || self::within( $public, $old ) || self::within( $wp_root, $old ) ) {
			return '';
		}
		$marker = $old . '/.dwcf-owner';
		if ( is_link( $marker ) || ! is_readable( $marker ) || $id !== file_get_contents( $marker, false, null, 0, 64 ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read the local legacy ownership marker.
			return '';
		}
		$source = $old . '/' . $file_id . '.data';
		return ! is_link( $source ) && is_file( $source ) ? $source : '';
	}

	private static function url( array $args = array() ): string {
		return add_query_arg( $args, get_permalink( (int) get_option( self::PAGE ) ) ?: home_url( '/' ) );
	}

	private static function file_url( string $id, bool $preview = false ): string {
		return add_query_arg( array( 'action' => 'dwcf_download', 'item' => $id, 'preview' => (int) $preview ), admin_url( 'admin-post.php' ) );
	}

	public static function deny(): never {
		nocache_headers();
		wp_die( esc_html__( 'This file or workspace is unavailable.', 'designworks-client-files' ), '', array( 'response' => 404 ) );
	}

	private static function inline( string $type ): bool {
		return in_array( $type, array( 'application/pdf', 'image/jpeg', 'image/png', 'image/webp', 'image/gif' ), true );
	}

	public static function download(): never {
		$company = self::mine();
		$file = $company ? self::item( (int) $company->id, self::id( $_GET, 'item' ) ) : null; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view parameter; company access is checked.
		if ( ! $file || $file->trash || ! $file->mime ) {
			self::deny();
		}
		$bytes = (int) $file->bytes;
		if ( $bytes < 1 ) {
			self::deny();
		}
		$stream = false;
		try {
			$store = self::storage();
			$key = self::file_key();
			$first_frame = self::frame( $file->id, 0 );
			if ( null !== $first_frame ) {
				$first = self::decrypt_chunk( $first_frame, min( self::CHUNK_BYTES, $bytes ), $key, $file->id . ':0' );
			} else {
				$path = $store . '/' . $file->id . '.php';
				$legacy_encrypted = ! is_link( $path ) && is_file( $path );
				$source = $legacy_encrypted ? $path : self::legacy_plain_path( $file->id );
				$stream = $source && is_readable( $source ) ? fopen( $source, 'rb' ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Open a read-only stream for an existing upload.
				if ( ! $stream ) {
					self::deny();
				}
				$frames = intdiv( $bytes - 1, self::CHUNK_BYTES ) + 1;
				$expected = $legacy_encrypted ? strlen( self::LEGACY_HEADER ) + $bytes + 28 * $frames : $bytes;
				if ( fstat( $stream )['size'] !== $expected || ( $legacy_encrypted && self::LEGACY_HEADER !== stream_get_contents( $stream, strlen( self::LEGACY_HEADER ) ) ) ) {
					self::deny();
				}
				$first = self::legacy_chunk( $stream, $legacy_encrypted, min( self::CHUNK_BYTES, $bytes ), $key, $file->id . ':0' );
			}
		} catch ( RuntimeException $exception ) {
			self::deny();
		}
		if ( false === $first ) {
			self::deny();
		}
		$preview = '1' === self::input( $_GET, 'preview' ) && self::inline( $file->mime ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view parameter; company access is checked.
		nocache_headers();
		header( 'X-Content-Type-Options: nosniff' );
		header( 'X-Robots-Tag: noindex, nofollow' );
		header( 'Content-Type: ' . ( $preview ? $file->mime : 'application/octet-stream' ) );
		$disposition = $preview ? 'inline' : 'attachment';
		$safe_name = preg_replace( '/[^A-Za-z0-9._-]/', '_', $file->name );
		header( "Content-Disposition: $disposition; filename=\"$safe_name\"; filename*=UTF-8''" . rawurlencode( $file->name ) );
		header( 'Content-Length: ' . $bytes );
		echo $first; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Authenticated file bytes, with an explicit safe MIME and disposition above.
		for ( $offset = strlen( $first ), $index = 1; $offset < $bytes; $offset += self::CHUNK_BYTES, ++$index ) {
			$length = min( self::CHUNK_BYTES, $bytes - $offset );
			$context = $file->id . ':' . $index;
			$plain = $stream
				? self::legacy_chunk( $stream, $legacy_encrypted, $length, $key, $context )
				: self::decrypt_chunk( self::frame( $file->id, $index ), $length, $key, $context );
			if ( false === $plain ) {
				break;
			}
			echo $plain; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Authenticated file bytes; a corrupt frame terminates the response.
		}
		if ( $stream ) {
			fclose( $stream ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the legacy download stream.
		}
		exit;
	}

	private static function frame( string $id, int $index ): string|false|null {
		global $wpdb;
		$payload = $wpdb->get_var( $wpdb->prepare( 'SELECT payload FROM %i WHERE file_id = %s AND chunk_index = %d', self::table( 'chunks' ), $id, $index ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Stream each private chunk without caching file data.
		return null === $payload ? null : base64_decode( $payload, true );
	}

	private static function legacy_chunk( $stream, bool $encrypted, int $bytes, string $key, string $context ): string|false {
		$frame = stream_get_contents( $stream, $encrypted ? $bytes + 28 : $bytes );
		if ( $encrypted ) {
			return self::decrypt_chunk( $frame, $bytes, $key, $context );
		}
		return is_string( $frame ) && strlen( $frame ) === $bytes ? $frame : false;
	}

	private static function decrypt_chunk( string|false|null $frame, int $bytes, string $key, string $context ): string|false {
		if ( ! is_string( $frame ) || strlen( $frame ) !== $bytes + 28 ) {
			return false;
		}
		return openssl_decrypt( substr( $frame, 28 ), self::CIPHER, $key, OPENSSL_RAW_DATA, substr( $frame, 0, 12 ), substr( $frame, 12, 16 ), $context );
	}

	private static function locked( int $company, callable $action ): string {
		$storage = self::storage();
		$lock_path = $storage . '/company-' . $company . '.lock';
		self::protect_file( $lock_path, '' );
		$lock = fopen( $lock_path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- A local stream provides a company lock.
		if ( ! $lock ) {
			throw new RuntimeException( 'storage' );
		}
		try {
			if ( ! flock( $lock, LOCK_EX ) ) {
				throw new RuntimeException( 'storage' );
			}
			return $action( $storage );
		} finally {
			fclose( $lock ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- A local stream is required for downloads or file locking.
		}
	}


	private static function mimes(): array {
		return array(
			'pdf' => 'application/pdf', 'jpg|jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp',
			'txt' => 'text/plain', 'zip' => 'application/zip', 'mp4' => 'video/mp4',
			'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
			'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
		);
	}

	private static function upload( object $company, string $folder, array $set, int &$added ): string {
		if ( empty( $set['name'] ) || ! is_array( $set['name'] ) ) {
			return 'upload_error';
		}
		$remaining = max( 0, (int) $company->quota - self::used( (int) $company->id ) );
		foreach ( $set['name'] as $index => $name ) {
			$tmp = $set['tmp_name'][ $index ] ?? '';
			if ( UPLOAD_ERR_OK !== ( $set['error'][ $index ] ?? null ) || ! is_string( $tmp ) || ! is_uploaded_file( $tmp ) ) {
				return 'upload_error';
			}
			$bytes = filesize( $tmp );
			if ( ! $bytes || $bytes > wp_max_upload_size() ) {
				return 'upload_error';
			}
			if ( $bytes > $remaining ) {
				return 'quota';
			}
			$name = is_string( $name ) ? sanitize_file_name( $name ) : '';
			$type = wp_check_filetype_and_ext( $tmp, $name, self::mimes() );
			if ( ! $name || strlen( $name ) > 220 || empty( $type['ext'] ) || empty( $type['type'] ) || ! empty( $type['proper_filename'] ) ) {
				return 'type';
			}
			$file = array( 'id' => wp_generate_uuid4(), 'company' => $company->id, 'folder_id' => $folder, 'name' => $name, 'mime' => $type['type'], 'bytes' => $bytes );
			if ( ! self::save_private_file( $tmp, $file ) ) {
				return 'storage';
			}
			$remaining -= $bytes;
			++$added;
		}
		return 'uploaded';
	}

	private static function save_private_file( string $source, array $file ): bool {
		global $wpdb;
		$key = self::file_key();
		$input = fopen( $source, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Stream the validated local upload.
		if ( ! $input ) {
			return false;
		}
		$committed = false;
		try {
			if ( false === $wpdb->query( 'START TRANSACTION' ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Commit file metadata and chunks together.
				return false;
			}
			for ( $remaining = $file['bytes'], $index = 0; $remaining > 0; $remaining -= self::CHUNK_BYTES, ++$index ) {
				$length = min( self::CHUNK_BYTES, $remaining );
				$plain = stream_get_contents( $input, $length );
				if ( false === $plain || strlen( $plain ) !== $length ) {
					return false;
				}
				$iv = random_bytes( 12 );
				$encrypted = openssl_encrypt( $plain, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag, $file['id'] . ':' . $index );
				if ( false === $encrypted ) {
					return false;
				}
				$chunk = array( 'file_id' => $file['id'], 'chunk_index' => $index, 'payload' => base64_encode( $iv . $tag . $encrypted ) );
				if ( ! $wpdb->insert( self::table( 'chunks' ), $chunk, array( '%s', '%d', '%s' ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write private authenticated ciphertext, one chunk at a time.
					return false;
				}
			}
			$committed = $wpdb->insert( self::table( 'files' ), $file ) && false !== $wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Publish the file and its chunks atomically.
			return $committed;
		} finally {
			if ( ! $committed ) {
				$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Discard any chunks written by an incomplete upload.
			}
			fclose( $input ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the local upload stream.
		}
	}

	private static function folder( int $company, string $id ): bool {
		if ( '' === $id ) {
			return true;
		}
		$row = self::item( $company, $id );
		return $row && ! $row->mime && ! $row->trash;
	}

	public static function change(): never {
		$company = self::mine();
		if ( ! $company ) {
			self::deny();
		}
		check_admin_referer( 'dwcf_change' );
		$folder = self::id( $_POST, 'folder' );
		$item = self::id( $_POST, 'item' );
		$action = self::input( $_POST, 'operation' );
		$name = self::input( $_POST, 'name' );
		$confirm = '1' === self::input( $_POST, 'confirm' );
		$uploads = isset( $_FILES['uploads'] ) && is_array( $_FILES['uploads'] ) ? $_FILES['uploads'] : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each PHP upload and original filename is validated before use.
		$added = 0;
		try {
			$notice = self::locked( (int) $company->id, static function ( string $store ) use ( $company, $folder, $item, $action, $name, $confirm, $uploads, &$added ): string {
				$fresh = self::mine();
				if ( ! $fresh || $fresh->id !== $company->id || ! self::folder( (int) $fresh->id, $folder ) ) {
					return 'invalid';
				}
				if ( 'upload' === $action ) {
					return self::upload( $fresh, $folder, $uploads, $added );
				}
				return self::edit_item( (int) $fresh->id, $folder, $item, $action, $store, $name, $confirm );
			} );
		} catch ( RuntimeException $exception ) {
			$notice = 'storage';
		}
		wp_safe_redirect( self::url( array( 'folder' => $folder, 'bin' => '1' === self::input( $_POST, 'bin' ) ? 1 : 0, 'notice' => $notice, 'added' => $added ) ), 303 );
		exit;
	}

	private static function edit_item( int $company, string $folder, string $id, string $action, string $store, string $name, bool $confirm ): string {
		global $wpdb;
		$table = self::table( 'files' );
		if ( 'mkdir' === $action ) {
			if ( ! $name || strlen( $name ) > 160 ) {
				return 'invalid';
			}
			return $wpdb->insert( $table, array( 'id' => wp_generate_uuid4(), 'company' => $company, 'folder_id' => $folder, 'name' => $name ) ) ? 'saved' : 'storage'; // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Private plugin tables require fresh access and quota reads.
		}
		$row = self::item( $company, $id );
		if ( ! $row || ! self::folder( $company, $row->folder_id ) ) {
			return 'invalid';
		}
		$where = array( 'id' => $id, 'company' => $company );
		if ( 'trash' === $action && ! $row->trash ) {
			if ( ! $row->mime ) {
				$children = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE company = %d AND folder_id = %s", $table, $company, $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Private plugin tables require fresh access and quota reads.
				if ( null === $children || (int) $children > 0 ) {
					return 'nonempty';
				}
			}
			return $wpdb->update( $table, array( 'trash' => 1 ), $where ) ? 'saved' : 'storage'; // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Private plugin tables require fresh access and quota reads.
		}
		if ( 'restore' === $action && $row->trash ) {
			return $wpdb->update( $table, array( 'trash' => 0 ), $where ) ? 'saved' : 'storage'; // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Private plugin tables require fresh access and quota reads.
		}
		if ( 'purge' === $action && $row->trash && $confirm ) {
			if ( $row->mime ) {
				$legacy = self::legacy_plain_path( $id );
				if ( $legacy && ! wp_delete_file_from_directory( $legacy, dirname( $legacy ) ) ) {
					return 'storage';
				}
				if ( false === $wpdb->delete( self::table( 'chunks' ), array( 'file_id' => $id ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Remove the encrypted contents of the authorised file.
					return 'storage';
				}
			}
			$path = "$store/$id.php";
			if ( $row->mime && is_file( $path ) && ! wp_delete_file_from_directory( $path, $store ) ) {
				return 'storage';
			}
			return $wpdb->delete( $table, $where ) ? 'saved' : 'storage'; // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Private plugin tables require fresh access and quota reads.
		}
		return 'invalid';
	}

	private static function form( string $kind, string $op, string $folder = '', string $item = '', bool $bin = false ): void {
		printf( '<input type="hidden" name="action" value="%s"><input type="hidden" name="operation" value="%s"><input type="hidden" name="folder" value="%s"><input type="hidden" name="item" value="%s"><input type="hidden" name="bin" value="%d">',
			esc_attr( 'dwcf_' . $kind ), esc_attr( $op ), esc_attr( $folder ), esc_attr( $item ), $bin ? 1 : 0 );
		wp_nonce_field( 'dwcf_' . $kind );
	}

	public static function portal(): string {
		global $wpdb;
		if ( ! is_user_logged_in() ) {
			return sprintf( '<p><a href="%s">%s</a> · <a href="%s">%s</a></p>',
				esc_url( wp_login_url( self::url() ) ), esc_html__( 'Sign in to Client Files', 'designworks-client-files' ),
				esc_url( wp_lostpassword_url( self::url() ) ), esc_html__( 'Forgot password?', 'designworks-client-files' ) );
		}
		$company = self::mine();
		if ( ! $company ) {
			return '<p>' . esc_html__( 'Ask your administrator to give you access to a company workspace.', 'designworks-client-files' ) . '</p>';
		}
		$id = (int) $company->id;
		$folder = self::id( $_GET, 'folder' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view parameter; company access is checked.
		$current = self::item( $id, $folder );
		if ( ! self::folder( $id, $folder ) ) {
			return '<p>' . esc_html__( 'This folder is unavailable.', 'designworks-client-files' ) . '</p>';
		}
		$bin = '1' === self::input( $_GET, 'bin' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view parameter; company access is checked.
		$list = 'list' === self::input( $_GET, 'view' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view parameter; company access is checked.
		$query = self::input( $_GET, 'q' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view parameter; company access is checked.
		$notice = self::input( $_GET, 'notice' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view parameter; company access is checked.
		$added = absint( self::input( $_GET, 'added' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view parameter; company access is checked.
		$table = self::table( 'files' );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Scope and permissions must be read at request time.
		$rows = $bin
			? $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE company = %d AND trash = 1 ORDER BY name", $table, $id ) )
			: $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE company = %d AND folder_id = %s AND trash = 0 AND name LIKE %s ORDER BY mime, name", $table, $id, $folder, '%' . $wpdb->esc_like( $query ) . '%' ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		try {
			$used = self::used( $id );
		} catch ( RuntimeException $exception ) {
			return '<p>' . esc_html__( 'File storage is temporarily unavailable.', 'designworks-client-files' ) . '</p>';
		}
		$endpoint = admin_url( 'admin-post.php' );
		ob_start();
		self::render_portal( $company, $folder, $current, $bin, $list, $query, $notice, $added, $rows, $used, $endpoint );
		return ob_get_clean();
	}

	public static function menu(): void {
		add_menu_page( __( 'Client Files', 'designworks-client-files' ), __( 'Client Files', 'designworks-client-files' ), 'manage_options', 'dwcf-client-files', array( self::class, 'admin_screen' ), 'dashicons-portfolio' );
	}

	public static function manage(): never {
		global $wpdb;
		if ( ! current_user_can( 'manage_options' ) ) {
			self::deny();
		}
		check_admin_referer( 'dwcf_manage' );
		$op = self::input( $_POST, 'operation' );
		$company = absint( self::input( $_POST, 'company' ) );
		$status = 'invalid';
		if ( in_array( $op, array( 'new', 'limit' ), true ) ) {
			$limit = self::input( $_POST, 'limit' );
			$name = self::input( $_POST, 'name' );
			if ( preg_match( '/^\d{1,7}$/', $limit ) && (int) $limit >= 1 && (int) $limit <= 1048576 ) {
				$bytes = (int) $limit * 1048576;
				$table = self::table( 'companies' );
				if ( 'new' === $op && $name && strlen( $name ) <= 160 ) {
					$status = $wpdb->insert( $table, array( 'name' => $name, 'quota' => $bytes ) ) ? 'saved' : 'invalid'; // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Private plugin tables require fresh access and quota reads.
				} elseif ( 'limit' === $op && self::company( $company ) ) {
					try {
						$status = self::locked( $company, static function () use ( $wpdb, $table, $company, $bytes ): string {
							return false !== $wpdb->update( $table, array( 'quota' => $bytes ), array( 'id' => $company ) ) ? 'saved' : 'invalid'; // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Private plugin tables require fresh access and quota reads.
						} );
					} catch ( RuntimeException $exception ) {
						$status = 'storage';
					}
				}
			}
		} elseif ( in_array( $op, array( 'assign', 'revoke' ), true ) ) {
			$status = self::access( $op, $company, sanitize_email( self::input( $_POST, 'email' ) ), '1' === self::input( $_POST, 'notify' ) );
		}
		wp_safe_redirect( add_query_arg( array( 'page' => 'dwcf-client-files', 'notice' => $status ), admin_url( 'admin.php' ) ), 303 );
		exit;
	}

	private static function access( string $op, int $company, string $email, bool $notify ): string {
		if ( ! is_email( $email ) ) {
			return 'invalid';
		}
		$user = get_user_by( 'email', $email );
		if ( 'revoke' === $op ) {
			if ( ! $user || ! current_user_can( 'edit_user', $user->ID ) ) {
				return 'invalid';
			}
			delete_user_meta( $user->ID, self::USER );
			return 'saved';
		}
		$workspace = self::company( $company );
		if ( ! $workspace ) {
			return 'invalid';
		}
		if ( ! $user && current_user_can( 'create_users' ) ) {
			$id = wp_insert_user( array( 'user_login' => 'client-' . wp_generate_password( 20, false ), 'user_email' => $email, 'user_pass' => wp_generate_password( 32, true, true ), 'role' => 'subscriber' ) );
			$user = is_wp_error( $id ) ? false : get_user_by( 'id', $id );
		}
		if ( ! $user || ! current_user_can( 'edit_user', $user->ID ) ) {
			return 'invalid';
		}
		if ( (int) get_user_meta( $user->ID, self::USER, true ) !== $company && ! update_user_meta( $user->ID, self::USER, $company ) ) {
			return 'invalid';
		}
		if ( ! $notify ) {
			return 'saved';
		}
		// Existing users can keep their password or use WordPress's own reset page.
		$subject = __( 'Your Client Files access', 'designworks-client-files' );
		$message = sprintf(
			/* translators: 1: workspace name, 2: workspace URL, 3: WordPress password reset URL. */
			__( 'You can now open %1$s in Client Files.

Open your workspace: %2$s

To set or reset your password, enter this email address on the password page: %3$s', 'designworks-client-files' ),
			$workspace->name, self::url(), wp_lostpassword_url( self::url() ) );
		return wp_mail( $email, $subject, $message ) ? 'emailed' : 'email_error';
	}

	public static function admin_screen(): void {
		global $wpdb;
		if ( ! current_user_can( 'manage_options' ) ) {
			self::deny();
		}
		$table = self::table( 'companies' );
		$companies = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i ORDER BY name", $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Private plugin tables require fresh access and quota reads.
		$notice = self::input( $_GET, 'notice' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view parameter; company access is checked.
		try {
			self::storage();
			$storage_ready = true;
		} catch ( RuntimeException $exception ) {
			$storage_ready = false;
		}
		$endpoint = admin_url( 'admin-post.php' );
		self::render_admin( $companies, $notice, $storage_ready, $endpoint );
	}
	private static function render_portal( object $company, string $folder, ?object $current, bool $bin, bool $list, string $query, string $notice, int $added, array $rows, int $used, string $endpoint ): void {

		$messages = array(
			'uploaded'     => __( 'Files uploaded.', 'designworks-client-files' ),
			'saved'        => __( 'Changes saved.', 'designworks-client-files' ),
			'quota'        => __( 'Storage limit reached. Free up space or ask your administrator for a higher limit.', 'designworks-client-files' ),
			'type'         => __( 'This file type is unavailable or the file could not be read.', 'designworks-client-files' ),
			'upload_error' => __( 'The upload did not finish. Check the file size and try again.', 'designworks-client-files' ),
			'storage'      => __( 'Private file storage is unavailable. Ask your administrator to check it.', 'designworks-client-files' ),
			'invalid'      => __( 'The file or folder is unavailable.', 'designworks-client-files' ),
			'nonempty'     => __( 'Remove or permanently delete the folder’s contents before deleting the folder.', 'designworks-client-files' ),
		);
		$view = $list ? 'list' : 'grid';
		?>
		<section class="dwcf">
			<header>
				<h2><?php echo esc_html( $company->name ); ?></h2>
				<p><?php echo esc_html( sprintf( /* translators: 1: used space, 2: total space. */ __( '%1$s used of %2$s', 'designworks-client-files' ), size_format( $used ), size_format( (int) $company->quota ) ) ); ?></p>
			</header>
			<?php if ( isset( $messages[ $notice ] ) ) : ?>
				<p class="dwcf-notice" role="status"><?php echo esc_html( $messages[ $notice ] ); ?>
				<?php if ( $added && 'uploaded' !== $notice ) { echo ' ' . esc_html( sprintf( /* translators: %d: number of files saved. */ __( 'Files saved before the error: %d.', 'designworks-client-files' ), $added ) ); } ?></p>
			<?php endif; ?>
			<nav aria-label="<?php esc_attr_e( 'File navigation', 'designworks-client-files' ); ?>">
				<a href="<?php echo esc_url( self::url() ); ?>"><?php esc_html_e( 'All files', 'designworks-client-files' ); ?></a>
				<?php if ( ! $bin && $current ) : ?>
					<a href="<?php echo esc_url( self::url( array( 'folder' => $current->folder_id, 'view' => $view ) ) ); ?>"><?php esc_html_e( 'Up one folder', 'designworks-client-files' ); ?></a>
					<strong><?php echo esc_html( $current->name ); ?></strong>
				<?php endif; ?>
				<a href="<?php echo esc_url( self::url( array( 'bin' => 1 ) ) ); ?>"><?php esc_html_e( 'Recycle bin', 'designworks-client-files' ); ?></a>
				<a href="<?php echo esc_url( wp_logout_url( self::url() ) ); ?>"><?php esc_html_e( 'Sign out', 'designworks-client-files' ); ?></a>
			</nav>
			<?php if ( $bin ) : ?>
				<h3><?php esc_html_e( 'Recycle bin', 'designworks-client-files' ); ?></h3>
				<p><?php esc_html_e( 'Items here still use storage. Permanently deleting them frees that space.', 'designworks-client-files' ); ?></p>
			<?php else : ?>
				<div class="dwcf-tools">
					<form method="post" enctype="multipart/form-data" action="<?php echo esc_url( $endpoint ); ?>">
						<?php self::form( 'change', 'upload', $folder ); ?>
						<label><?php esc_html_e( 'Choose files', 'designworks-client-files' ); ?> <input type="file" name="uploads[]" multiple required></label>
						<button><?php esc_html_e( 'Upload', 'designworks-client-files' ); ?></button>
					</form>
					<form method="post" action="<?php echo esc_url( $endpoint ); ?>">
						<?php self::form( 'change', 'mkdir', $folder ); ?>
						<label><?php esc_html_e( 'Folder name', 'designworks-client-files' ); ?> <input name="name" maxlength="160" required></label>
						<button><?php esc_html_e( 'Create folder', 'designworks-client-files' ); ?></button>
					</form>
					<form method="get" action="<?php echo esc_url( self::url() ); ?>">
						<?php if ( ! get_option( 'permalink_structure' ) ) : ?><input type="hidden" name="page_id" value="<?php echo esc_attr( get_option( self::PAGE ) ); ?>"><?php endif; ?>
						<input type="hidden" name="folder" value="<?php echo esc_attr( $folder ); ?>">
						<input type="hidden" name="view" value="<?php echo esc_attr( $view ); ?>">
						<label><?php esc_html_e( 'Search this folder', 'designworks-client-files' ); ?> <input type="search" name="q" value="<?php echo esc_attr( $query ); ?>"></label>
						<button><?php esc_html_e( 'Search', 'designworks-client-files' ); ?></button>
					</form>
				</div>
				<p><a href="<?php echo esc_url( self::url( array( 'folder' => $folder, 'q' => $query, 'view' => $list ? 'grid' : 'list' ) ) ); ?>"><?php echo esc_html( $list ? __( 'Thumbnail view', 'designworks-client-files' ) : __( 'List view', 'designworks-client-files' ) ); ?></a></p>
			<?php endif; ?>
			<?php if ( ! $rows ) : ?><p><?php esc_html_e( 'There are no items to show.', 'designworks-client-files' ); ?></p><?php endif; ?>
			<ul class="dwcf-items <?php echo $list || $bin ? 'dwcf-list' : 'dwcf-grid'; ?>">
				<?php foreach ( $rows as $row ) : ?>
				<li>
					<?php if ( ! $bin && ! $list && str_starts_with( $row->mime, 'image/' ) ) : ?>
						<img src="<?php echo esc_url( self::file_url( $row->id, true ) ); ?>" alt="" loading="lazy">
					<?php endif; ?>
					<strong>
					<?php if ( ! $bin && ! $row->mime ) : ?>
						<a href="<?php echo esc_url( self::url( array( 'folder' => $row->id, 'view' => $view ) ) ); ?>"><?php echo esc_html( $row->name ); ?></a>
					<?php else : ?>
						<?php echo esc_html( $row->name ); ?>
					<?php endif; ?>
					</strong>
					<small><?php echo esc_html( $row->mime ? size_format( (int) $row->bytes ) : __( 'Folder', 'designworks-client-files' ) ); ?></small>
					<div class="dwcf-actions">
					<?php if ( ! $bin && $row->mime ) : ?>
						<?php if ( self::inline( $row->mime ) ) : ?><a rel="noopener" target="_blank" href="<?php echo esc_url( self::file_url( $row->id, true ) ); ?>"><?php esc_html_e( 'Preview', 'designworks-client-files' ); ?></a><?php endif; ?>
						<a href="<?php echo esc_url( self::file_url( $row->id ) ); ?>"><?php esc_html_e( 'Download', 'designworks-client-files' ); ?></a>
					<?php endif; ?>
					<form method="post" action="<?php echo esc_url( $endpoint ); ?>">
						<?php self::form( 'change', $bin ? 'restore' : 'trash', $folder, $row->id, $bin ); ?>
						<button><?php echo esc_html( $bin ? __( 'Restore', 'designworks-client-files' ) : __( 'Move to recycle bin', 'designworks-client-files' ) ); ?></button>
					</form>
					</div>
					<?php if ( $bin ) : ?>
						<details><summary><?php esc_html_e( 'Delete permanently', 'designworks-client-files' ); ?></summary>
							<form method="post" action="<?php echo esc_url( $endpoint ); ?>">
								<?php self::form( 'change', 'purge', '', $row->id, true ); ?>
								<label><input type="checkbox" name="confirm" value="1" required> <?php esc_html_e( 'I understand this cannot be undone.', 'designworks-client-files' ); ?></label>
								<button><?php esc_html_e( 'Confirm deletion', 'designworks-client-files' ); ?></button>
							</form>
						</details>
					<?php endif; ?>
				</li>
				<?php endforeach; ?>
			</ul>
		</section>
		<?php
	}

	private static function render_admin( array $companies, string $notice, bool $storage_ready, string $endpoint ): void {
		$messages = array(
			'saved' => __( 'Changes saved.', 'designworks-client-files' ),
			'emailed' => __( 'Access saved. WordPress accepted the email for sending.', 'designworks-client-files' ),
			'email_error' => __( 'Access saved, but WordPress could not send the email.', 'designworks-client-files' ),
			'invalid' => __( 'Could not save the change. Check the details and try again.', 'designworks-client-files' ),
			'storage' => __( 'The private storage folder is unavailable.', 'designworks-client-files' ),
		);
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Client Files', 'designworks-client-files' ); ?></h1>
			<p><a class="button" href="<?php echo esc_url( self::url() ); ?>"><?php esc_html_e( 'Open Client Files', 'designworks-client-files' ); ?></a></p>
			<?php if ( isset( $messages[ $notice ] ) ) : ?><div class="notice"><p><?php echo esc_html( $messages[ $notice ] ); ?></p></div><?php endif; ?>
			<?php if ( ! $storage_ready ) : ?><div class="notice notice-error"><p><?php esc_html_e( 'Private storage is unavailable. Ask your host to check that WordPress uploads are writable and PHP supports OpenSSL.', 'designworks-client-files' ); ?></p></div><?php endif; ?>
			<h2><?php esc_html_e( 'Add a company', 'designworks-client-files' ); ?></h2>
			<form method="post" action="<?php echo esc_url( $endpoint ); ?>">
				<?php self::form( 'manage', 'new' ); ?>
				<label><?php esc_html_e( 'Company name', 'designworks-client-files' ); ?> <input name="name" maxlength="160" required></label>
				<label><?php esc_html_e( 'Storage limit (MB)', 'designworks-client-files' ); ?> <input type="number" name="limit" value="15360" min="1" max="1048576" required></label>
				<button class="button button-primary"><?php esc_html_e( 'Add company', 'designworks-client-files' ); ?></button>
			</form>
			<?php if ( $companies ) : ?>
			<h2><?php esc_html_e( 'Companies and storage', 'designworks-client-files' ); ?></h2>
			<table class="widefat striped">
			<thead><tr><th><?php esc_html_e( 'Company', 'designworks-client-files' ); ?></th><th><?php esc_html_e( 'Storage used', 'designworks-client-files' ); ?></th><th><?php esc_html_e( 'Storage limit (MB)', 'designworks-client-files' ); ?></th></tr></thead>
			<tbody>
			<?php foreach ( $companies as $workspace ) : ?>
				<tr>
				<td><?php echo esc_html( $workspace->name ); ?></td>
				<td><?php try { echo esc_html( size_format( self::used( (int) $workspace->id ) ) ); } catch ( RuntimeException $exception ) { esc_html_e( 'Unavailable', 'designworks-client-files' ); } ?></td>
				<td><form method="post" action="<?php echo esc_url( $endpoint ); ?>">
					<?php self::form( 'manage', 'limit' ); ?>
					<input type="hidden" name="company" value="<?php echo esc_attr( $workspace->id ); ?>">
					<input type="number" name="limit" aria-label="<?php esc_attr_e( 'Storage limit (MB)', 'designworks-client-files' ); ?>" min="1" max="1048576" value="<?php echo esc_attr( intdiv( (int) $workspace->quota, 1048576 ) ); ?>" required>
					<button class="button"><?php esc_html_e( 'Save limit', 'designworks-client-files' ); ?></button>
				</form></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
			</table>
			<h2><?php esc_html_e( 'Give a client access', 'designworks-client-files' ); ?></h2>
			<p><?php esc_html_e( 'Existing WordPress users keep their sign-in. A new email creates a subscriber account. Each user belongs to one company.', 'designworks-client-files' ); ?></p>
			<form method="post" action="<?php echo esc_url( $endpoint ); ?>">
				<?php self::form( 'manage', 'assign' ); ?>
				<label><?php esc_html_e( 'Client email', 'designworks-client-files' ); ?> <input type="email" name="email" required></label>
				<label><?php esc_html_e( 'Company', 'designworks-client-files' ); ?> <select name="company">
					<?php foreach ( $companies as $workspace ) : ?><option value="<?php echo esc_attr( $workspace->id ); ?>"><?php echo esc_html( $workspace->name ); ?></option><?php endforeach; ?>
				</select></label>
				<label><input type="checkbox" name="notify" value="1"> <?php esc_html_e( 'Send a welcome email', 'designworks-client-files' ); ?></label>
				<button class="button button-primary"><?php esc_html_e( 'Save client access', 'designworks-client-files' ); ?></button>
			</form>
			<h2><?php esc_html_e( 'Remove client access', 'designworks-client-files' ); ?></h2>
			<form method="post" action="<?php echo esc_url( $endpoint ); ?>">
				<?php self::form( 'manage', 'revoke' ); ?>
				<label><?php esc_html_e( 'Client email', 'designworks-client-files' ); ?> <input type="email" name="email" required></label>
				<button class="button"><?php esc_html_e( 'Remove access', 'designworks-client-files' ); ?></button>
			</form>
			<?php endif; ?>
		</div>
		<?php
	}

}

DWCF_Client_Files::boot();


