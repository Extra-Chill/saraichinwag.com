<?php
/**
 * Block Processor Class
 * 
 * Handles Gutenberg image block detection and buy button injection
 * Replaces the complex DOM manipulation approach with clean block processing
 * 
 * @package SellMyImages
 * @since 1.1.0
 */

namespace SellMyImages\Content;

use SellMyImages\Api\CostCalculator;
use SellMyImages\Config\Constants;

// Prevent direct access
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * BlockProcessor class
 */
class BlockProcessor {
    
    /**
     * Constructor
     */
    public function __construct() {
        $this->init_hooks();
    }
    
    /**
     * Initialize WordPress hooks
     */
    private function init_hooks() {
        // Filter is used only to ensure assets load on pages with images
        add_filter( 'the_content', array( $this, 'process_content' ), 5 );
    }
    
    /**
     * Process post content to inject buy buttons into image blocks
     * 
     * @param string $content Post content
     * @return string Modified content with buttons
     */
    public function process_content( $content ) {
        // Only process single posts/pages
        if ( ! is_singular() || is_admin() ) {
            return $content;
        }
        
        // Check if buttons should appear on this post
        if ( ! FilterManager::should_show_buttons() ) {
            return $content;
        }
        
        // JavaScript will handle button injection - no need to modify content here
        // This filter is only used to trigger asset loading
        return $content;
    }
    
    
    /**
     * Extract image data from a Gutenberg image block
     * 
     * @param array $block The image block
     * @return array|false Image data array or false if invalid
     */
    private function extract_image_data_from_block( $block ) {
        $attrs = $block['attrs'] ?? array();
        
        // Must have an ID (attachment ID)
        if ( empty( $attrs['id'] ) ) {
            return false;
        }
        
        $attachment_id = intval( $attrs['id'] );
        $image_meta = wp_get_attachment_metadata( $attachment_id );
        $image_url = wp_get_attachment_url( $attachment_id );
        
        if ( ! $image_url || ! $image_meta ) {
            return false;
        }
        
        return array(
            'attachment_id' => $attachment_id,
            'src'           => $image_url,
            'width'         => $image_meta['width'] ?? 0,
            'height'        => $image_meta['height'] ?? 0,
            'alt'           => get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ),
            'title'         => get_the_title( $attachment_id ),
            'is_local'      => true, // WordPress attachments are always local
            'file_path'     => get_attached_file( $attachment_id ),
        );
    }
    
    /**
     * Check if an image is valid for processing
     * 
     * @param array $image_data Image data array
     * @return bool True if valid, false otherwise
     */
    private function is_valid_image( $image_data ) {
        // Must have dimensions
        if ( empty( $image_data['width'] ) || empty( $image_data['height'] ) ) {
            return false;
        }
        
        // Skip very small images (probably icons)
        $min_size = apply_filters( 'smi_min_image_size', Constants::MIN_IMAGE_SIZE );
        if ( $image_data['width'] < $min_size || $image_data['height'] < $min_size ) {
            return false;
        }
        
        // Skip SVG images (not suitable for upscaling)
        $file_type = wp_check_filetype( $image_data['src'] );
        if ( in_array( $file_type['type'], Constants::EXCLUDED_IMAGE_TYPES, true ) ) {
            return false;
        }
        
        return true;
    }
    
    /**
     * Add buy button to an image block's HTML
     * 
     * @param array $block The image block
     * @param array $image_data Image data
     * @return string Modified block HTML with button
     */
    private function add_button_to_image_block( $block, $image_data ) {
        $original_html = $block['innerHTML'];
        
        // Create button HTML
        $button_html = $this->generate_button_html( $image_data );
        
        // Find the figure element and add button
        if ( strpos( $original_html, '<figure' ) !== false ) {
            // Add button before the closing </figure> tag
            $modified_html = str_replace( '</figure>', $button_html . '</figure>', $original_html );
        } else {
            // Fallback: append button after the content
            $modified_html = $original_html . $button_html;
        }
        
        return $modified_html;
    }
    
    /**
     * Generate buy button HTML
     * 
     * @param array $image_data Image data
     * @return string Button HTML
     */
    private function generate_button_html( $image_data ) {
        return self::generate_external_button_html( $image_data['attachment_id'], get_the_ID() );
    }
    
	/**
	 * Get the buy button label for an image, including its lowest price.
	 *
	 * Without a price the button reads like a free download.
	 *
	 * @param int $attachment_id Attachment ID, or 0 for the label alone.
	 * @return string Button label.
	 */
	public static function get_button_text( int $attachment_id = 0 ): string {
		$label = (string) apply_filters( 'smi_button_text', get_option( 'smi_button_text', __( 'Download Hi-Res', 'sell-my-images' ) ) );
		$meta  = $attachment_id ? wp_get_attachment_metadata( $attachment_id ) : false;

		if ( empty( $meta['width'] ) || empty( $meta['height'] ) ) {
			return $label;
		}

		$prices = array();
		foreach ( Constants::VALID_RESOLUTIONS as $resolution ) {
			$prices[] = (float) CostCalculator::calculate_cost_detailed( $meta, $resolution )['customer_price'];
		}
		$prices = array_filter( $prices );

		if ( ! $prices ) {
			return $label;
		}

		/* translators: 1: button label, 2: lowest price, such as $1.30 */
		return sprintf( __( '%1$s from %2$s', 'sell-my-images' ), $label, '$' . number_format( min( $prices ), 2 ) );
	}

	/**
	 * Get the button label for every image in a post, keyed by attachment ID.
	 *
	 * Covers the featured image as well as images in the content, because themes
	 * can show the featured image as an image block with its own buy button.
	 *
	 * @param int $post_id Post ID.
	 * @return array<int, string> Labels.
	 */
	public static function get_post_button_texts( int $post_id ): array {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return array();
		}

		preg_match_all( '/wp-image-(\d+)/', $post->post_content, $matches );
		$ids   = array_map( 'intval', $matches[1] );
		$ids[] = (int) get_post_thumbnail_id( $post );
		$ids   = array_unique( array_filter( $ids ) );
		_prime_post_caches( $ids, false, true );

		$texts = array();
		foreach ( $ids as $attachment_id ) {
			$texts[ $attachment_id ] = self::get_button_text( $attachment_id );
		}

		return $texts;
	}

    /**
     * Generate button HTML for external integrations
     * 
     * This method can be called by themes or other plugins to generate
     * SMI download buttons for custom contexts (galleries, sliders, etc.)
     * 
     * @param int $attachment_id Attachment ID
     * @param int $post_id Source post ID  
     * @return string Button HTML or empty string if not valid
     */
    public static function generate_external_button_html( $attachment_id, $post_id ) {
        // Validate inputs
        $attachment_id = intval( $attachment_id );
        $post_id = intval( $post_id );
        
        if ( ! $attachment_id || ! $post_id ) {
            return '';
        }
        
        // Check if buttons should show for this post
        if ( ! FilterManager::should_show_buttons( $post_id ) ) {
            return '';
        }
        
        // Verify attachment exists and is an image
        if ( ! wp_attachment_is_image( $attachment_id ) ) {
            return '';
        }
        
        // Get image data
        $image_url = wp_get_attachment_url( $attachment_id );
        $image_meta = wp_get_attachment_metadata( $attachment_id );
        
        if ( ! $image_url || ! $image_meta ) {
            return '';
        }
        
		$button_text = self::get_button_text( $attachment_id );
        
        $button_html = sprintf(
            '<button class="smi-get-button" data-post-id="%d" data-attachment-id="%d" data-src="%s" data-width="%d" data-height="%d">
                <span class="smi-button-text">%s</span>
            </button>',
            $post_id,
            $attachment_id,
            esc_url( $image_url ),
            intval( $image_meta['width'] ?? 0 ),
            intval( $image_meta['height'] ?? 0 ),
            esc_html( $button_text )
        );
        
        return $button_html;
    }
    
    
    
    /**
     * Check if current post has image blocks (for asset loading optimization)
     * 
     * @param int|null $post_id Post ID (defaults to current post)
     * @return bool True if post has image blocks
     */
    public static function post_has_image_blocks( $post_id = null ) {
        if ( ! $post_id ) {
            $post_id = get_the_ID();
        }
        
        if ( ! $post_id ) {
            return false;
        }
        
        $content = get_post_field( 'post_content', $post_id );
        
        if ( ! has_blocks( $content ) ) {
            return false;
        }
        
        $blocks = parse_blocks( $content );
        return self::blocks_contain_images( $blocks );
    }
    
    /**
     * Recursively check if blocks contain image blocks
     * 
     * @param array $blocks Array of blocks to check
     * @return bool True if any block is an image block
     */
    private static function blocks_contain_images( $blocks ) {
        foreach ( $blocks as $block ) {
            if ( $block['blockName'] === 'core/image' ) {
                return true;
            }
            
            if ( ! empty( $block['innerBlocks'] ) && self::blocks_contain_images( $block['innerBlocks'] ) ) {
                return true;
            }
        }
        
        return false;
    }
}