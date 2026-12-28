<?php
/**
 * UploadCheckoutService Tests
 *
 * Covers the public upload routes behind the Image Uploader block.
 *
 * @package SellMyImages\Tests
 */

namespace SellMyImages\Tests\Unit\Services;

use SellMyImages\Managers\JobManager;
use SellMyImages\Managers\UploadManager;
use SellMyImages\Services\UpscalingService;
/**
 * UploadCheckoutServiceTest class
 */
class UploadCheckoutServiceTest extends \WP_UnitTestCase {

	/**
	 * Requests the Stripe library tried to send, as "path => parameters".
	 *
	 * @var \ArrayObject
	 */
	private $stripe_requests;

	/**
	 * Set up each test.
	 */
	public function set_up(): void {
		parent::set_up();

		update_option(
			'stripe_integration_settings',
			array(
				'test_mode'       => true,
				'test_secret_key' => 'sk_test_fake',
			)
		);

		// Replace the network under the real Stripe library, not our own code.
		$this->stripe_requests = new \ArrayObject();
		\Stripe\ApiRequestor::setHttpClient(
			new class( $this->stripe_requests ) implements \Stripe\HttpClient\ClientInterface {
				/**
				 * Request log.
				 *
				 * @var \ArrayObject
				 */
				private $log;

				/**
				 * Keep the log.
				 *
				 * @param \ArrayObject $log Request log.
				 */
				public function __construct( $log ) {
					$this->log = $log;
				}

				/**
				 * Answer like Stripe, including its refusal of made-up refund reasons.
				 *
				 * @param string $method   HTTP method.
				 * @param string $url      URL.
				 * @param array  $headers  Headers.
				 * @param array  $params   Parameters.
				 * @param bool   $has_file Whether a file is attached.
				 * @param string $api_mode API mode.
				 * @return array Body, status code and headers.
				 */
				public function request( $method, $url, $headers, $params, $has_file, $api_mode = 'v1' ) {
					$path               = wp_parse_url( $url, PHP_URL_PATH );
					$this->log[ $path ] = $params;
					if ( isset( $params['reason'] ) && ! in_array( $params['reason'], array( 'duplicate', 'fraudulent', 'requested_by_customer' ), true ) ) {
						return array( '{"error":{"type":"invalid_request_error","message":"Invalid reason"}}', 400, array() );
					}
					$body = '/v1/refunds' === $path
						? '{"id":"re_test","object":"refund"}'
						: '{"id":"cs_test_upload","object":"checkout.session","url":"https://checkout.stripe.com/c/pay/cs_test_upload","amount_total":130}';
					return array( $body, 200, array() );
				}
			}
		);
		update_option( 'smi_markup_percentage', 550 );
	}

	/**
	 * Give Stripe its network back.
	 */
	public function tear_down(): void {
		\Stripe\ApiRequestor::setHttpClient( null );
		parent::tear_down();
	}

	/**
	 * Make a JPEG.
	 *
	 * @param int $width  Width.
	 * @param int $height Height.
	 * @return string Image bytes.
	 */
	private function jpeg( int $width, int $height ): string {
		ob_start();
		imagejpeg( imagecreatetruecolor( $width, $height ) );
		return ob_get_clean();
	}

	/**
	 * Send a picture to the upload route.
	 *
	 * @param string $bytes Request body.
	 * @return \WP_REST_Response
	 */
	private function upload( string $bytes ): \WP_REST_Response {
		$request = new \WP_REST_Request( 'POST', '/smi/v1/upload-image' );
		$request->set_header( 'content-type', 'image/jpeg' );
		$request->set_body( $bytes );
		return rest_do_request( $request );
	}

	/**
	 * Ask the checkout route for a session.
	 *
	 * @param array $params Request parameters.
	 * @return \WP_REST_Response
	 */
	private function checkout( array $params ): \WP_REST_Response {
		$request = new \WP_REST_Request( 'POST', '/smi/v1/create-checkout-upload' );
		$request->set_body_params( $params );
		return rest_do_request( $request );
	}

	/**
	 * A visitor can upload a picture, see prices and reach Stripe without an email.
	 */
	public function test_upload_then_checkout(): void {
		$upload = $this->upload( $this->jpeg( 896, 1280 ) );
		$this->assertSame( 200, $upload->get_status() );
		$this->assertSame( 1.3, $upload->get_data()['prices']['4x']['price'] );
		$this->assertSame( array( '4x', '8x' ), array_keys( $upload->get_data()['prices'] ) );

		$checkout = $this->checkout(
			array(
				'upload_id'  => $upload->get_data()['upload_id'],
				'resolution' => '4x',
			)
		);
		$this->assertSame( 200, $checkout->get_status() );
		$this->assertSame( 'https://checkout.stripe.com/c/pay/cs_test_upload', $checkout->get_data()['checkout_url'] );

		$job = JobManager::get_job( $checkout->get_data()['job_id'] );
		$this->assertSame( 'upload', $job->source_type );
		$this->assertFileExists( $job->upload_file_path );
	}

	/**
	 * Files that are not usable pictures are refused.
	 */
	public function test_refuses_bad_pictures(): void {
		$this->assertSame( 'no_file_provided', $this->upload( '' )->get_data()['code'] );
		$this->assertSame( 'invalid_image_type', $this->upload( '<?php echo 1;' )->get_data()['code'] );
		$this->assertSame( 'image_too_small', $this->upload( $this->jpeg( 50, 500 ) )->get_data()['code'] );
		$this->assertSame( 'image_too_large', $this->upload( $this->jpeg( 3000, 3000 ) )->get_data()['code'] );
		$this->assertSame( 'file_too_large', $this->upload( str_repeat( 'x', UploadManager::get_max_file_size() + 1 ) )->get_data()['code'] );
	}

	/**
	 * A size that is too big to make is neither priced nor sold.
	 */
	public function test_oversized_result_is_not_sold(): void {
		$upload = $this->upload( $this->jpeg( 2000, 2000 ) )->get_data();
		$this->assertSame( array( '4x' ), array_keys( $upload['prices'] ) );

		$checkout = $this->checkout(
			array(
				'upload_id'  => $upload['upload_id'],
				'resolution' => '8x',
			)
		);
		$this->assertSame( 'resolution_unavailable', $checkout->get_data()['code'] );
	}

	/**
	 * Upload IDs reach glob(), so patterns must not match other people's files.
	 */
	public function test_upload_id_cannot_be_a_pattern(): void {
		$this->upload( $this->jpeg( 200, 200 ) );
		$this->assertWPError( UploadManager::get_upload( '*' ) );
		$this->assertWPError( UploadManager::get_upload( '../../2026/01/photo' ) );
	}

	/**
	 * One visitor cannot upload forever.
	 */
	public function test_uploads_are_rate_limited(): void {
		$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
		for ( $i = 0; $i < 20; $i++ ) {
			$this->upload( '' );
		}
		$this->assertSame( 429, $this->upload( $this->jpeg( 200, 200 ) )->get_status() );
	}

	/**
	 * A paid job the upscaler refuses is refunded, not just marked failed.
	 */
	public function test_refunds_when_upscaling_cannot_start(): void {
		$upload = $this->upload( $this->jpeg( 200, 200 ) )->get_data();
		$job_id = $this->checkout(
			array(
				'upload_id'  => $upload['upload_id'],
				'resolution' => '4x',
			)
		)->get_data()['job_id'];
		JobManager::update_payment_status( $job_id, 'paid', array( 'stripe_payment_intent_id' => 'pi_upload' ) );

		$upscaler = new class() {
			/**
			 * Refuse the job.
			 */
			public function upscale_image() {
				return new \WP_Error( 'api_error', 'Not enough credits' );
			}
		};
		( new UpscalingService( $upscaler ) )->start_upscaling_process( $job_id );

		$this->assertSame( 'pi_upload', $this->stripe_requests['/v1/refunds']['payment_intent'] ?? null );
		$job = JobManager::get_job( $job_id );
		$this->assertSame( 'failed', $job->status );
		$this->assertSame( 'refunded', $job->payment_status );
		$this->assertNotEmpty( $job->refunded_at );
	}
}
