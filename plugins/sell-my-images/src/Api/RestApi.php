<?php
/**
 * REST API Class
 *
 * Minimal REST endpoints that cannot be replaced by Abilities API
 * (file downloads and picture uploads, which are binary).
 *
 * The Image Uploader block (src/blocks/image-uploader/view.ts) calls the two upload
 * routes. Buying a picture that is already on the site uses CheckoutAbilities.php.
 *
 * @package SellMyImages
 * @since 2.0.0
 */

namespace SellMyImages\Api;

use SellMyImages\Config\Constants;
use SellMyImages\Managers\DownloadManager;
use SellMyImages\Services\UploadCheckoutService;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RestApi {

	const NAMESPACE = 'smi/v1';

	public function __construct() {
		add_action( 'rest_api_init', array( $this, 'register_endpoints' ) );
	}

	/**
	 * Register REST API endpoints.
	 *
	 * The upload routes take no nonce: they are public, and pages are cached for
	 * longer than a nonce lives.
	 */
	public function register_endpoints() {
		register_rest_route(
			self::NAMESPACE,
			'/download/(?P<token>[a-zA-Z0-9]+)',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'download_image' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'token' => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/upload-image',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'upload_image' ),
				'permission_callback' => '__return_true',
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/create-checkout-upload',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'create_checkout_upload' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'upload_id'  => array(
						'required' => true,
						'type'     => 'string',
						'format'   => 'uuid',
					),
					'resolution' => array(
						'required' => true,
						'type'     => 'string',
						'enum'     => Constants::VALID_RESOLUTIONS,
					),
					'post_id'    => array(
						'type'    => 'integer',
						'minimum' => 0,
						'default' => 0,
					),
				),
			)
		);
	}

	/**
	 * Store a visitor's picture, sent as the raw request body.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return array|\WP_Error Upload data and prices, or error.
	 */
	public function upload_image( $request ) {
		return UploadCheckoutService::upload( (string) $request->get_body() );
	}

	/**
	 * Start checkout for an uploaded picture.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return array|\WP_Error Checkout data or error.
	 */
	public function create_checkout_upload( $request ) {
		return UploadCheckoutService::create_checkout( $request['upload_id'], $request['resolution'], (int) $request['post_id'] );
	}

	/**
	 * Serve image download via token.
	 *
	 * @param \WP_REST_Request $request Request object.
	 */
	public function download_image( $request ) {
		$token = $request->get_param( 'token' );
		DownloadManager::serve_download( $token );
		exit;
	}
}
