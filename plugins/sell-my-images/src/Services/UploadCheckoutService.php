<?php
/**
 * Upload Checkout Service - lets a visitor buy an upscale of their own picture
 *
 * @package SellMyImages
 */

namespace SellMyImages\Services;

use SellMyImages\Api\CostCalculator;
use SellMyImages\Config\Constants;
use SellMyImages\Managers\JobManager;
use SellMyImages\Managers\UploadManager;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * UploadCheckoutService class
 */
class UploadCheckoutService {

	/**
	 * Uploads one visitor may make per hour.
	 */
	const UPLOADS_PER_HOUR = 20;

	/**
	 * Checkout sessions one visitor may create per hour.
	 */
	const CHECKOUTS_PER_HOUR = 20;

	/**
	 * Store a visitor's picture and price it.
	 *
	 * @param string $bytes Raw image bytes.
	 * @return array|\WP_Error Upload ID, dimensions and prices, or error.
	 */
	public static function upload( string $bytes ) {
		$allowed = self::check_rate_limit( 'upload', self::UPLOADS_PER_HOUR );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}

		$enabled = self::check_enabled();
		if ( is_wp_error( $enabled ) ) {
			return $enabled;
		}

		$upload = UploadManager::store_image( $bytes );
		if ( is_wp_error( $upload ) ) {
			return $upload;
		}

		return array(
			'upload_id' => $upload['upload_id'],
			'width'     => $upload['width'],
			'height'    => $upload['height'],
			'prices'    => self::get_prices( $upload['width'], $upload['height'] ),
		);
	}

	/**
	 * Create a job and Stripe checkout session for an uploaded picture.
	 *
	 * @param string $upload_id  Upload ID returned by upload().
	 * @param string $resolution Resolution multiplier.
	 * @param int    $post_id    Page the buyer is on, so Stripe can send them back to it.
	 * @return array|\WP_Error Job ID, checkout URL and amount, or error.
	 */
	public static function create_checkout( string $upload_id, string $resolution, int $post_id = 0 ) {
		$allowed = self::check_rate_limit( 'checkout', self::CHECKOUTS_PER_HOUR );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}

		$enabled = self::check_enabled();
		if ( is_wp_error( $enabled ) ) {
			return $enabled;
		}

		$upload = UploadManager::get_upload( $upload_id );
		if ( is_wp_error( $upload ) ) {
			return $upload;
		}

		if ( ! isset( self::get_prices( $upload['width'], $upload['height'] )[ $resolution ] ) ) {
			return new \WP_Error( 'resolution_unavailable', __( 'That size is not available for this picture.', 'sell-my-images' ), array( 'status' => 400 ) );
		}

		// A Stripe session lasts 24 hours; restart the cleanup clock so the file outlives it.
		UploadManager::keep_for_checkout( $upload['file_path'] );

		$job = JobManager::create_job(
			array(
				'image_url'        => $upload['file_path'],
				'resolution'       => $resolution,
				'post_id'          => $post_id,
				'image_width'      => $upload['width'],
				'image_height'     => $upload['height'],
				'source_type'      => 'upload',
				'upload_file_path' => $upload['file_path'],
			)
		);
		if ( is_wp_error( $job ) ) {
			return $job;
		}

		JobManager::update_cost_data( $job['job_id'], CostCalculator::calculate_cost_detailed( $upload, $resolution ) );

		$session = ( new PaymentService() )->create_checkout_session( $upload, $resolution, null, $job['job_id'] );
		if ( is_wp_error( $session ) ) {
			JobManager::delete_job( $job['job_id'] );
			error_log( 'SMI: Checkout failed for an uploaded picture: ' . $session->get_error_message() );
			return new \WP_Error( 'checkout_failed', __( 'Checkout is not working right now. Please try again later.', 'sell-my-images' ), array( 'status' => 502 ) );
		}

		JobManager::update_checkout_session( $job['job_id'], $session['session_id'] );

		return array(
			'job_id'       => $job['job_id'],
			'checkout_url' => $session['checkout_url'],
			'amount'       => $session['amount'],
		);
	}

	/**
	 * Prices for every size this picture can be upscaled to.
	 *
	 * @param int $width  Picture width.
	 * @param int $height Picture height.
	 * @return array Prices keyed by resolution. Empty when the picture is already too big.
	 */
	public static function get_prices( int $width, int $height ): array {
		$prices = array();

		foreach ( Constants::VALID_RESOLUTIONS as $resolution ) {
			$cost = CostCalculator::calculate_cost_detailed(
				array(
					'width'  => $width,
					'height' => $height,
				),
				$resolution
			);

			if ( $cost['output_megapixels'] > Constants::MAX_UPLOAD_OUTPUT_MEGAPIXELS ) {
				continue;
			}

			$prices[ $resolution ] = array(
				'price'  => $cost['customer_price'],
				'width'  => $cost['output_dimensions']['width'],
				'height' => $cost['output_dimensions']['height'],
			);
		}

		return $prices;
	}

	/**
	 * Check that images are on sale.
	 *
	 * Whether Stripe works is left to checkout, because asking means a call to Stripe.
	 *
	 * @return true|\WP_Error
	 */
	private static function check_enabled() {
		if ( ! get_option( 'smi_enabled', '1' ) ) {
			return new \WP_Error( 'unavailable', __( 'Upscaling is switched off right now. Please try again later.', 'sell-my-images' ), array( 'status' => 503 ) );
		}

		return true;
	}

	/**
	 * Count an attempt by this visitor, and refuse it past the hourly limit.
	 *
	 * The address header can be faked by skipping Cloudflare, so UploadManager also
	 * caps the total size of the upload folder.
	 *
	 * @param string $action Action name.
	 * @param int    $limit  Attempts allowed per hour.
	 * @return true|\WP_Error
	 */
	private static function check_rate_limit( string $action, int $limit ) {
		$ip    = sanitize_text_field( wp_unslash( $_SERVER['HTTP_CF_CONNECTING_IP'] ?? $_SERVER['REMOTE_ADDR'] ?? '' ) );
		$key   = 'smi_' . $action . '_' . md5( $ip . gmdate( 'YmdH' ) );
		$count = (int) get_transient( $key );

		if ( $count >= $limit ) {
			return new \WP_Error( 'too_many_requests', __( 'That is a lot of pictures! Please try again in an hour.', 'sell-my-images' ), array( 'status' => 429 ) );
		}

		set_transient( $key, $count + 1, HOUR_IN_SECONDS );

		return true;
	}
}
