/**
 * Frontend script for the Image Uploader block.
 *
 * Uploads a visitor's picture, shows what each size costs, and sends them to
 * Stripe. The checkout modal (src/checkout/index.ts) handles their return.
 */

interface Price {
	price: number;
	width: number;
	height: number;
}

interface UploadResult {
	upload_id: string;
	width: number;
	height: number;
	prices: Record< string, Price >;
}

interface CheckoutResult {
	checkout_url: string;
}

const FILE_TYPES = [ 'image/jpeg', 'image/png', 'image/webp' ];

/**
 * POST to the plugin's REST API.
 *
 * @param {string}   url  Endpoint URL.
 * @param {BodyInit} body Request body.
 * @param {string}   type Content type of the body.
 * @return {Promise<Object>} Parsed response. Rejects with a message fit to show the visitor.
 */
async function post< T >(
	url: string,
	body: BodyInit,
	type: string
): Promise< T > {
	const failed = 'Something went wrong. Please try again.';
	let response: Response;
	let data: ( T & { message?: string } ) | null;

	try {
		response = await fetch( url, {
			method: 'POST',
			headers: { 'Content-Type': type },
			body,
		} );
		data = await response.json();
	} catch {
		throw new Error( failed );
	}

	if ( ! response.ok || ! data ) {
		throw new Error( data?.message || failed );
	}
	return data;
}

/**
 * Wire up one uploader.
 *
 * @param {HTMLElement} root Block wrapper.
 */
function initUploader( root: HTMLElement ): void {
	const find = < T extends HTMLElement >( selector: string ): T =>
		root.querySelector< T >( selector ) as T;

	const dropzone = find( '.smi-dropzone' );
	const fileInput = find< HTMLInputElement >( '.smi-file-input' );
	const chosen = find( '.smi-chosen' );
	const preview = find< HTMLImageElement >( '.smi-upload-preview' );
	const button = find< HTMLButtonElement >( '.smi-checkout-button' );
	const loading = find( '.smi-uploader-loading' );
	const error = find( '.smi-error' );
	const radios = Array.from(
		root.querySelectorAll< HTMLInputElement >( '.smi-resolution-option input' )
	);

	const api = root.dataset.api || '/wp-json/smi/v1/';
	const maxBytes = Number( root.dataset.maxBytes );
	let upload: UploadResult | null = null;

	const showError = ( message: string ): void => {
		error.textContent = message;
		error.hidden = ! message;
	};

	const showStep = ( step: 'choose' | 'loading' | 'chosen' ): void => {
		dropzone.hidden = step !== 'choose';
		loading.hidden = step !== 'loading';
		chosen.hidden = step !== 'chosen';
	};

	const selected = (): string =>
		radios.find( ( radio ) => radio.checked )?.value || '';

	const updateButton = (): void => {
		const price = upload?.prices[ selected() ];
		button.disabled = ! price;
		button.textContent = price
			? `Checkout - $${ price.price.toFixed( 2 ) }`
			: 'Checkout';
	};

	const reset = (): void => {
		upload = null;
		fileInput.value = '';
		URL.revokeObjectURL( preview.src );
		preview.removeAttribute( 'src' );
		showStep( 'choose' );
	};

	const showPrices = ( result: UploadResult ): void => {
		find(
			'.smi-image-dimensions'
		).textContent = `Your picture: ${ result.width } × ${ result.height } px`;

		radios.forEach( ( radio ) => {
			const price = result.prices[ radio.value ];
			const option = radio.closest< HTMLElement >(
				'.smi-resolution-option'
			) as HTMLElement;
			option.hidden = ! price;
			if ( price ) {
				( option.querySelector(
					'.smi-resolution-output'
				) as HTMLElement ).textContent = `${ price.width } × ${ price.height } px`;
				( option.querySelector(
					'.smi-resolution-price'
				) as HTMLElement ).textContent = `$${ price.price.toFixed( 2 ) }`;
			}
		} );

		const first = radios.find( ( radio ) => result.prices[ radio.value ] );
		if ( first ) {
			first.checked = true;
		}
		updateButton();
	};

	const handleFile = async ( file: File ): Promise< void > => {
		showError( '' );

		if ( ! FILE_TYPES.includes( file.type ) ) {
			showError( 'Please choose a JPEG, PNG or WebP picture.' );
			return;
		}
		if ( file.size > maxBytes ) {
			showError(
				`That file is over the ${ Math.floor(
					maxBytes / 1024 / 1024
				) }MB limit.`
			);
			return;
		}

		preview.src = URL.createObjectURL( file );
		showStep( 'loading' );

		try {
			upload = await post< UploadResult >(
				api + 'upload-image',
				file,
				file.type
			);
			showPrices( upload );
			showStep( 'chosen' );
		} catch ( err ) {
			reset();
			showError( ( err as Error ).message );
		}
	};

	const checkout = async (): Promise< void > => {
		if ( ! upload ) {
			return;
		}
		showError( '' );
		button.disabled = true;
		button.textContent = 'Taking you to checkout…';

		try {
			const result = await post< CheckoutResult >(
				api + 'create-checkout-upload',
				JSON.stringify( {
					upload_id: upload.upload_id,
					resolution: selected(),
					post_id: Number( root.dataset.postId ) || 0,
				} ),
				'application/json'
			);
			window.location.href = result.checkout_url;
		} catch ( err ) {
			updateButton();
			showError( ( err as Error ).message );
		}
	};

	// The whole box opens the file picker; the button inside it is for keyboards.
	dropzone.addEventListener( 'click', ( e ) => {
		if ( e.target !== fileInput ) {
			fileInput.click();
		}
	} );
	fileInput.addEventListener( 'change', () => {
		if ( fileInput.files?.length ) {
			handleFile( fileInput.files[ 0 ] );
		}
	} );
	dropzone.addEventListener( 'dragover', ( e ) => {
		e.preventDefault();
		dropzone.classList.add( 'smi-dragover' );
	} );
	dropzone.addEventListener( 'dragleave', () =>
		dropzone.classList.remove( 'smi-dragover' )
	);
	dropzone.addEventListener( 'drop', ( e ) => {
		e.preventDefault();
		dropzone.classList.remove( 'smi-dragover' );
		if ( e.dataTransfer?.files.length ) {
			handleFile( e.dataTransfer.files[ 0 ] );
		}
	} );
	find( '.smi-remove-image' ).addEventListener( 'click', () => {
		reset();
		showError( '' );
	} );
	radios.forEach( ( radio ) =>
		radio.addEventListener( 'change', updateButton )
	);
	button.addEventListener( 'click', checkout );

	// Coming back from Stripe with the back button restores the page as it was left.
	window.addEventListener( 'pageshow', ( e ) => {
		if ( e.persisted ) {
			updateButton();
		}
	} );
}

document
	.querySelectorAll< HTMLElement >( '.smi-image-uploader' )
	.forEach( initUploader );
