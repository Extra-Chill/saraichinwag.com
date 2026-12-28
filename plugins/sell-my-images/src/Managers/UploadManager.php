<?php
/**
 * Upload Manager Class
 * 
 * Handles temporary user-uploaded images for upscaling
 * 
 * @package SellMyImages
 * @since 1.2.3
 */

namespace SellMyImages\Managers;

use SellMyImages\Config\Constants;

// Prevent direct access
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * UploadManager class
 */
class UploadManager {
    
	/**
	 * Largest picture accepted, in bytes (8MB).
	 */
	const MAX_FILE_SIZE = 8388608;

	/**
	 * Most disk space waiting pictures may use, in bytes (500MB).
	 */
	const MAX_FOLDER_SIZE = 524288000;

    /**
     * Upload expiry time (in hours)
     */
    const UPLOAD_EXPIRY_HOURS = 26; // Longer than Stripe's 24 hour checkout session.
    
    /**
     * Upload directory for temporary user uploads
     */
    private static $upload_dir = null;
    
    /**
     * Get secure upload directory for user uploads
     * 
     * @return string Upload directory path
     */
    private static function get_upload_dir() {
        if ( self::$upload_dir === null ) {
            $wp_upload_dir = wp_upload_dir();
            self::$upload_dir = $wp_upload_dir['basedir'] . '/sell-my-images/uploads';
            
            // Create directory if it doesn't exist
            if ( ! file_exists( self::$upload_dir ) ) {
                wp_mkdir_p( self::$upload_dir );
                
                // Add htaccess protection
                self::protect_upload_directory();
            }
        }
        
        return self::$upload_dir;
    }
    
    /**
     * Protect upload directory from direct browsing
     */
    private static function protect_upload_directory() {
        // Add index.php to prevent directory listing
        $index_file = self::get_upload_dir() . '/index.php';
        if ( ! file_exists( $index_file ) ) {
            file_put_contents( $index_file, '<?php // Silence is golden' );
        }
        
        // Note: We don't add .htaccess protection here because Upsampler needs to access
        // the uploaded files via URL. Files are automatically cleaned up after 24 hours.
    }
    
	/**
	 * Largest picture this server accepts, in bytes.
	 *
	 * Pictures arrive as a raw request body, so PHP's upload_max_filesize does not
	 * apply but post_max_size does.
	 *
	 * @return int Bytes.
	 */
	public static function get_max_file_size(): int {
		$post_max = wp_convert_hr_to_bytes( (string) ini_get( 'post_max_size' ) );

		return $post_max > 0 ? min( self::MAX_FILE_SIZE, $post_max ) : self::MAX_FILE_SIZE;
	}

	/**
	 * Validate and store a picture.
	 *
	 * @param string $bytes Raw image bytes.
	 * @return array|\WP_Error Upload data or error.
	 */
	public static function store_image( string $bytes ) {
		if ( '' === $bytes ) {
			return new \WP_Error( 'no_file_provided', __( 'No picture arrived. It may be too big.', 'sell-my-images' ), array( 'status' => 400 ) );
		}

		if ( strlen( $bytes ) > self::get_max_file_size() ) {
			return new \WP_Error(
				'file_too_large',
				/* translators: %s: maximum file size */
				sprintf( __( 'That file is over the %s limit.', 'sell-my-images' ), size_format( self::get_max_file_size() ) ),
				array( 'status' => 413 )
			);
		}

		$info       = @getimagesizefromstring( $bytes ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Broken files are expected here.
		$extensions = array(
			'image/jpeg' => 'jpg',
			'image/png'  => 'png',
			'image/webp' => 'webp',
		);
		if ( ! $info || ! isset( $extensions[ $info['mime'] ] ) ) {
			return new \WP_Error( 'invalid_image_type', __( 'Please choose a JPEG, PNG or WebP picture.', 'sell-my-images' ), array( 'status' => 400 ) );
		}

		if ( min( $info[0], $info[1] ) < Constants::MIN_IMAGE_SIZE ) {
			return new \WP_Error(
				'image_too_small',
				/* translators: %d: minimum size in pixels */
				sprintf( __( 'That picture is too small. It needs to be at least %d pixels on each side.', 'sell-my-images' ), Constants::MIN_IMAGE_SIZE ),
				array( 'status' => 400 )
			);
		}

		$smallest = min( array_map( array( Constants::class, 'get_upscale_factor' ), Constants::VALID_RESOLUTIONS ) );
		if ( $info[0] * $info[1] * $smallest * $smallest > Constants::MAX_UPLOAD_OUTPUT_MEGAPIXELS * 1000000 ) {
			return new \WP_Error(
				'image_too_large',
				/* translators: 1: width in pixels, 2: height in pixels */
				sprintf( __( 'Good news: your picture is already %1$d × %2$d pixels, which is plenty for a big print. Save your money.', 'sell-my-images' ), $info[0], $info[1] ),
				array( 'status' => 400 )
			);
		}

		$files = glob( self::get_upload_dir() . '/*.*' );
		if ( array_sum( array_map( 'filesize', $files ? $files : array() ) ) + strlen( $bytes ) > self::MAX_FOLDER_SIZE ) {
			return new \WP_Error( 'uploads_full', __( 'Too many pictures are waiting right now. Please try again tomorrow.', 'sell-my-images' ), array( 'status' => 503 ) );
		}

		$upload_id = wp_generate_uuid4();
		$file_path = self::get_upload_dir() . '/' . $upload_id . '.' . $extensions[ $info['mime'] ];

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		if ( strlen( $bytes ) !== file_put_contents( $file_path, $bytes ) ) {
			wp_delete_file( $file_path );
			return new \WP_Error( 'file_save_failed', __( 'Your picture could not be saved. Please try again.', 'sell-my-images' ), array( 'status' => 500 ) );
		}

		return self::get_upload( $upload_id );
	}

	/**
	 * Restart the cleanup clock for a picture somebody is paying for.
	 *
	 * @param string $file_path Uploaded file.
	 */
	public static function keep_for_checkout( string $file_path ): void {
		touch( $file_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch
	}

    /**
     * Get upload information
     * 
     * @param string $upload_id Upload ID
     * @return array|WP_Error Upload data or error
     */
    public static function get_upload( $upload_id ) {
		// Only a real ID may reach glob() below.
		if ( ! is_string( $upload_id ) || ! wp_is_uuid( $upload_id ) ) {
            return new \WP_Error(
                'invalid_upload_id',
                __( 'Upload ID is required', 'sell-my-images' ),
                array( 'status' => 400 )
            );
        }
        
        // Find file with this upload ID
        $upload_dir = self::get_upload_dir();
        $clean_id = str_replace( array( '{', '}' ), '', $upload_id );
        $pattern = $upload_dir . '/' . $clean_id . '.*';
        $files = glob( $pattern );
        
        if ( empty( $files ) ) {
            return new \WP_Error(
                'upload_not_found',
                __( 'Upload not found', 'sell-my-images' ),
                array( 'status' => 404 )
            );
        }
        
        $file_path = $files[0];
        
        // Get file info
        $file_info = getimagesize( $file_path );
        if ( ! $file_info ) {
            return new \WP_Error(
                'invalid_upload',
                __( 'Upload is not a valid image', 'sell-my-images' ),
                array( 'status' => 400 )
            );
        }
        
        return array(
            'upload_id' => $upload_id,
            'file_path' => $file_path,
            'width' => $file_info[0],
            'height' => $file_info[1],
            'mime_type' => $file_info['mime'],
            'file_size' => filesize( $file_path ),
        );
    }
    
    /**
     * Delete upload file
     * 
     * @param string $upload_id Upload ID
     * @return bool|WP_Error Success status or error
     */
    public static function delete_upload( $upload_id ) {
        $upload = self::get_upload( $upload_id );
        
        if ( is_wp_error( $upload ) ) {
            return $upload;
        }
        
        if ( file_exists( $upload['file_path'] ) ) {
            if ( ! wp_delete_file( $upload['file_path'] ) ) {
                return new \WP_Error(
                    'delete_failed',
                    __( 'Failed to delete upload', 'sell-my-images' ),
                    array( 'status' => 500 )
                );
            }
        }
        
        return true;
    }
    
    /**
     * Cleanup expired uploads (older than 24 hours)
     * 
     * @return int Number of uploads cleaned up
     */
    public static function cleanup_expired_uploads() {
        $upload_dir = self::get_upload_dir();
        $cleaned_count = 0;
        
        if ( ! is_dir( $upload_dir ) ) {
            return 0;
        }
        
        // Get all upload files
        $files = glob( $upload_dir . '/*.*' );
        $cutoff_time = time() - ( self::UPLOAD_EXPIRY_HOURS * HOUR_IN_SECONDS );
        
        foreach ( $files as $file ) {
            // Skip .htaccess and index.php
            $basename = basename( $file );
            if ( in_array( $basename, array( '.htaccess', 'index.php' ), true ) ) {
                continue;
            }
            
            // Check if file is older than 24 hours
            if ( file_exists( $file ) && filemtime( $file ) < $cutoff_time ) {
                if ( wp_delete_file( $file ) ) {
                    $cleaned_count++;
                }
            }
        }
        
        return $cleaned_count;
    }
}
