<?php
/**
 * Seed for the checkout-flow browser test: one post with one image, and a fake
 * Stripe so no real session or charge is ever created.
 *
 * @package SellMyImages\Tests
 */

require_once ABSPATH . 'wp-admin/includes/plugin.php';
require_once ABSPATH . 'wp-admin/includes/image.php';

wp_mkdir_p( WPMU_PLUGIN_DIR );
file_put_contents(
	WPMU_PLUGIN_DIR . '/fake-stripe.php',
	<<<'PHP'
<?php
namespace StripeIntegration {
	class StripeClient {
		public static function validate_configuration() { return true; }
		public static function create_checkout_session( array $params ) {
			update_option( 'fake_stripe_session', $params );
			return array( 'id' => 'cs_test_fake', 'url' => home_url( '/?fake_stripe=checkout' ), 'amount_total' => $params['line_items'][0]['price_data']['unit_amount'] );
		}
	}
}
namespace {
	// The upscaler accepts every job instantly.
	add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
		if ( false !== strpos( $url, 'upsampler.com' ) ) {
			update_option( 'fake_upscaler_image', json_decode( $args['body'], true )['input']['imageUrl'] );
		}
		return false === strpos( $url, 'upsampler.com' ) ? $pre : array( 'headers' => array(), 'body' => '{"id":"up_1"}', 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );
	}, 10, 3 );
	// Like the live theme: the featured image is shown as an image block that is not in post_content.
	add_filter( 'the_content', function ( $html ) {
		$id = get_post_thumbnail_id();
		return '<figure class="wp-block-image">' . wp_get_attachment_image( $id, 'full', false, array( 'class' => 'wp-image-' . $id ) ) . '</figure>' . $html;
	} );
	// A lazy loader that has not swapped in the real picture yet.
	add_filter( 'the_content', function ( $html ) {
		return preg_replace( '/(<img[^>]*?) src="[^"]+"/', '$1 src="data:image/svg+xml;base64,PHN2ZyB4bWxucz0naHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmcnIHZpZXdCb3g9JzAgMCA4OTYgMTI4MCc+PC9zdmc+"', preg_replace( '/ srcset="[^"]*"/', '', $html ) );
	}, 999 );
	add_action( 'init', function () {
		$step = $_GET['fake_stripe'] ?? '';
		$params = get_option( 'fake_stripe_session' );
		if ( 'checkout' === $step ) {
			echo '<h1 id="fake-stripe">Fake Stripe</h1><a id="pay" href="/?fake_stripe=pay">Pay</a> <a id="cancel" href="' . esc_url( $params['cancel_url'] ) . '">Cancel</a>';
			exit;
		}
		if ( 'pay' === $step ) {
			$job_id = $params['metadata']['job_id'];
			do_action( 'stripe_integration_webhook_checkout_session_completed', array( 'id' => 'cs_test_fake', 'metadata' => $params['metadata'], 'payment_intent' => 'pi_fake', 'amount_total' => 130, 'customer_details' => array( 'email' => 'buyer@example.com' ) ), null );
			$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->prefix . 'smi_jobs', array( 'status' => 'completed', 'download_token' => 'faketoken' ), array( 'job_id' => $job_id ) );
			update_option( 'fake_job', (array) \SellMyImages\Managers\JobManager::get_job( $job_id ) );
			wp_redirect( $params['success_url'] );
			exit;
		}
		if ( 'job' === $step ) {
			$job = get_option( 'fake_job' );
			$file = str_replace( wp_upload_dir()['baseurl'], wp_upload_dir()['basedir'], get_option( 'fake_upscaler_image' ) );
			wp_send_json( array( 'email' => $job['email'], 'payment_status' => $job['payment_status'], 'source_type' => $job['source_type'], 'resolution' => $job['resolution'], 'upsampler_url_ok' => file_exists( $file ) && 'http' === substr( get_option( 'fake_upscaler_image' ), 0, 4 ) ) );
		}
	}, 99 );
}
PHP
);

// Sell My Images declares stripe-integration as required; the fake client above replaces it.
wp_mkdir_p( WP_PLUGIN_DIR . '/stripe-integration' );
file_put_contents( WP_PLUGIN_DIR . '/stripe-integration/stripe-integration.php', "<?php\n/* Plugin Name: Stripe Integration (fake) */\n" );
wp_cache_delete( 'plugins', 'plugins' );
activate_plugin( 'stripe-integration/stripe-integration.php' );

$result = activate_plugin( 'sell-my-images/sell-my-images.php' );
if ( is_wp_error( $result ) ) {
	throw new Exception( $result->get_error_message() );
}
update_option( 'smi_upsampler_api_key', 'fake' );
update_option( 'smi_markup_percentage', '550' );

$upload = wp_upload_dir();
$file   = $upload['path'] . '/disco.jpg';
$image  = imagecreatetruecolor( 896, 1280 );
imagefill( $image, 0, 0, imagecolorallocate( $image, 90, 60, 140 ) );
imagejpeg( $image, $file );
$attachment_id = wp_insert_attachment( array( 'post_mime_type' => 'image/jpeg', 'post_title' => 'Disco', 'post_status' => 'inherit' ), $file );
wp_update_attachment_metadata( $attachment_id, wp_generate_attachment_metadata( $attachment_id, $file ) );
$url = wp_get_attachment_url( $attachment_id );

$post_id = wp_insert_post(
	array(
		'import_id'    => 4321,
		'post_title'   => 'Disco balls',
		'post_status'  => 'publish',
		'post_content' => '<p>Shiny.</p>',
	)
);
set_post_thumbnail( $post_id, $attachment_id );
wp_insert_post(
	array(
		'import_id'    => 4322,
		'post_type'    => 'page',
		'post_title'   => 'Upscale your own',
		'post_status'  => 'publish',
		'post_content' => '<!-- wp:smi/image-uploader /-->',
	)
);
echo 'seeded';
