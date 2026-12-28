<?php
/**
 * Server-side rendering of the Image Uploader block
 *
 * @package SellMyImages
 *
 * @param array    $attributes Block attributes.
 * @param string   $content    Block default content.
 * @param WP_Block $block      Block instance.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$smi_title       = $attributes['title'] ?? __( 'Upscale Your Image', 'sell-my-images' );
$smi_description = $attributes['description'] ?? '';
$smi_terms_url   = ( $attributes['showTermsLink'] ?? true ) ? get_option( 'smi_terms_conditions_url', '' ) : '';
$smi_max_bytes   = min( absint( $attributes['maxFileSize'] ?? 8 ) * MB_IN_BYTES, \SellMyImages\Managers\UploadManager::get_max_file_size() );
$smi_example     = \SellMyImages\Services\UploadCheckoutService::get_prices( 1024, 1024 );
?>

<div
	<?php
	echo wp_kses_data(
		get_block_wrapper_attributes(
			array(
				'class'          => 'smi-image-uploader',
				'data-api'       => esc_url( rest_url( 'smi/v1/' ) ),
				'data-post-id'   => (string) get_the_ID(),
				'data-max-bytes' => (string) $smi_max_bytes,
			)
		)
	);
	?>
>
	<div class="smi-uploader-container">
		<div class="smi-uploader-header">
			<h3 class="smi-uploader-title"><?php echo esc_html( $smi_title ); ?></h3>
			<?php if ( $smi_description ) : ?>
				<p class="smi-uploader-description"><?php echo esc_html( $smi_description ); ?></p>
			<?php endif; ?>
			<p class="smi-uploader-description">
				<?php
				printf(
					/* translators: 1: price at 4x, 2: price at 8x */
					esc_html__( 'A 1024 × 1024 picture costs $%1$s at 4x or $%2$s at 8x. You see your exact price before you pay.', 'sell-my-images' ),
					esc_html( number_format( $smi_example['4x']['price'], 2 ) ),
					esc_html( number_format( $smi_example['8x']['price'], 2 ) )
				);
				?>
			</p>
		</div>

		<div class="smi-dropzone">
			<p class="smi-dropzone-text"><?php esc_html_e( 'Drop your picture here', 'sell-my-images' ); ?></p>
			<button type="button" class="smi-browse-button"><?php esc_html_e( 'Choose a picture', 'sell-my-images' ); ?></button>
			<input type="file" class="smi-file-input" accept="image/jpeg,image/png,image/webp" hidden />
			<p class="smi-dropzone-hint">
				<?php
				printf(
					/* translators: %d: maximum file size in MB */
					esc_html__( 'JPEG, PNG or WebP, up to %dMB', 'sell-my-images' ),
					(int) floor( $smi_max_bytes / MB_IN_BYTES )
				);
				?>
			</p>
		</div>

		<div class="smi-uploader-loading" role="status" hidden>
			<div class="smi-spinner"></div>
			<p><?php esc_html_e( 'Uploading your picture…', 'sell-my-images' ); ?></p>
		</div>

		<div class="smi-chosen" hidden>
			<div class="smi-preview-image-container">
				<img class="smi-upload-preview" alt="<?php esc_attr_e( 'Your picture', 'sell-my-images' ); ?>" />
				<button type="button" class="smi-remove-image" aria-label="<?php esc_attr_e( 'Choose a different picture', 'sell-my-images' ); ?>">&times;</button>
			</div>
			<p class="smi-image-dimensions"></p>

			<div class="smi-resolution-options">
				<?php foreach ( \SellMyImages\Config\Constants::VALID_RESOLUTIONS as $smi_resolution ) : ?>
					<label class="smi-resolution-option">
						<input type="radio" name="smi-upload-resolution" value="<?php echo esc_attr( $smi_resolution ); ?>" />
						<span class="smi-resolution-card">
							<span class="smi-resolution-label"><?php echo esc_html( $smi_resolution ); ?></span>
							<span class="smi-resolution-output"></span>
							<span class="smi-resolution-price"></span>
						</span>
					</label>
				<?php endforeach; ?>
			</div>

			<div class="smi-checkout-section">
				<button type="button" class="smi-checkout-button" disabled><?php esc_html_e( 'Checkout', 'sell-my-images' ); ?></button>
				<?php if ( $smi_terms_url ) : ?>
					<p class="smi-terms-notice">
						<?php esc_html_e( 'By paying you agree to the', 'sell-my-images' ); ?>
						<a href="<?php echo esc_url( $smi_terms_url ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Terms & Conditions', 'sell-my-images' ); ?></a>
					</p>
				<?php endif; ?>
			</div>
		</div>

		<p class="smi-error" role="alert" hidden></p>
	</div>
</div>
