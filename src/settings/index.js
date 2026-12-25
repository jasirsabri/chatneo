/**
 * ChatNeo > Settings (2.2). The settings form beside a live preview of the
 * chat widget, drawn with the widget's own HTML and stylesheet inside an
 * iframe, so what the admin sees is what visitors get.
 *
 * Loads and saves through chatneo/v1/settings; tests the CRM connection
 * through chatneo/v1/crm/test. Uses only long-stable @wordpress/components.
 */
import { createRoot, useState, useEffect, useRef, useCallback } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import {
	Button,
	ColorIndicator,
	ColorPicker,
	Dropdown,
	Notice,
	SelectControl,
	RadioControl,
	Spinner,
	TextControl,
	ToggleControl,
} from '@wordpress/components';

import COUNTRY_CODES from './countries.json';
import './style.css';

const config = window.wcwSettings || {};
const preview = config.preview || {};
const FIELD = { __nextHasNoMarginBottom: true, __next40pxDefaultSize: true };

const BACKGROUNDS = [
	{ name: __( 'WhatsApp green', 'whatomate-chat-widget' ), color: '#25D366' },
	{ name: __( 'Teal', 'whatomate-chat-widget' ), color: '#128C7E' },
	{ name: __( 'Dark green', 'whatomate-chat-widget' ), color: '#075E54' },
	{ name: __( 'Blue', 'whatomate-chat-widget' ), color: '#2271B1' },
	{ name: __( 'Charcoal', 'whatomate-chat-widget' ), color: '#1E1E1E' },
];
const FOREGROUNDS = [
	{ name: __( 'White', 'whatomate-chat-widget' ), color: '#FFFFFF' },
	{ name: __( 'Black', 'whatomate-chat-widget' ), color: '#000000' },
];

// Sizes the preview is drawn at before being scaled to fit. The widget's
// own CSS switches to its full-screen phone layout below 640px wide.
const DEVICES = {
	desktop: { width: 820, height: 600, maxShown: Infinity },
	phone: { width: 390, height: 760, maxShown: 300 },
};

/* ---------- Helpers ---------- */

function luminance( hex ) {
	const m = /^#?([0-9a-f]{6})$/i.exec( hex || '' );
	if ( ! m ) {
		return null;
	}
	const n = parseInt( m[ 1 ], 16 );
	return [ ( n >> 16 ) & 255, ( n >> 8 ) & 255, n & 255 ]
		.map( ( c ) => {
			const v = c / 255;
			return v <= 0.03928 ? v / 12.92 : Math.pow( ( v + 0.055 ) / 1.055, 2.4 );
		} )
		.reduce( ( sum, v, i ) => sum + v * [ 0.2126, 0.7152, 0.0722 ][ i ], 0 );
}

export function contrastRatio( a, b ) {
	const la = luminance( a );
	const lb = luminance( b );
	if ( la === null || lb === null ) {
		return null;
	}
	return ( Math.max( la, lb ) + 0.05 ) / ( Math.min( la, lb ) + 0.05 );
}

const digitsOf = ( number ) => ( number || '' ).replace( /\D/g, '' );

function greetingLines( values ) {
	if ( values.agent_name.trim() && values.site_name.trim() ) {
		return [ sprintf( preview.agentLine || '%1$s %2$s', values.agent_name.trim(), values.site_name.trim() ), ...( preview.agentRest || [] ) ];
	}
	return preview.lines || [];
}

let countriesCache = null;
function countryList() {
	if ( countriesCache ) {
		return countriesCache;
	}
	let names = null;
	try {
		names = new Intl.DisplayNames( [ document.documentElement.lang || 'en' ], { type: 'region' } );
	} catch ( e ) {}
	countriesCache = COUNTRY_CODES.map( ( code ) => {
		let name = code;
		try {
			name = ( names && names.of( code ) ) || code;
		} catch ( e ) {}
		return { value: code, label: `${ name } (${ code })` };
	} ).sort( ( a, b ) => a.label.localeCompare( b.label ) );
	return countriesCache;
}

/* ---------- Preview ---------- */

function WidgetPreview( { values, device, open } ) {
	const frameRef = useRef();
	const boxRef = useRef();
	const [ ready, setReady ] = useState( false );
	const [ boxWidth, setBoxWidth ] = useState( 0 );
	const size = DEVICES[ device ];

	// Built once: the widget's real markup on a blank sample page.
	const srcDoc = useRef(
		'<!DOCTYPE html><html><head><meta charset="utf-8">' +
			'<link rel="stylesheet" href="' + ( preview.css || '' ).replace( /"/g, '&quot;' ) + '">' +
			'<style>html,body{margin:0;height:100%;}body{font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;background:#f6f7f7;overflow:hidden;}' +
			'.page{max-width:900px;margin:48px auto;padding:0 32px;}.page i{display:block;height:14px;margin:0 0 14px;border-radius:7px;background:#dcdcde;}' +
			'.page i.h{height:28px;width:55%;margin-bottom:28px;background:#c3c4c7;}.page i.s{width:70%;}</style></head><body>' +
			'<div class="page" aria-hidden="true"><i class="h"></i><i></i><i></i><i class="s"></i><i></i><i class="s"></i></div>' +
			( preview.markup || '' ) +
			'</body></html>'
	).current;

	useEffect( () => {
		const box = boxRef.current;
		if ( ! box || typeof window.ResizeObserver === 'undefined' ) {
			setBoxWidth( box ? box.clientWidth : 0 );
			return undefined;
		}
		const ro = new window.ResizeObserver( ( entries ) => setBoxWidth( entries[ 0 ].contentRect.width ) );
		ro.observe( box );
		return () => ro.disconnect();
	}, [] );

	// Apply the current settings to the widget inside the frame.
	useEffect( () => {
		const doc = ready ? frameRef.current?.contentDocument : null;
		const root = doc?.getElementById( 'wcw-widget-root' );
		if ( ! root ) {
			return;
		}
		root.style.setProperty( '--wcw-background-color', values.bubble_color );
		root.style.setProperty( '--wcw-foreground-color', values.foreground_color );
		root.classList.toggle( 'wcw-pos-left', values.position === 'bottom-left' );
		root.classList.toggle( 'wcw-pos-right', values.position !== 'bottom-left' );
		root.classList.toggle( 'wcw-open', open );
		doc.getElementById( 'wcw-chat-panel' )?.classList.toggle( 'wcw-hidden', ! open );

		const label = values.greeting_text || ' ';
		doc.querySelectorAll( '#wcw-chat-title, .wcw-bubble-label' ).forEach( ( el ) => ( el.textContent = label ) );
		doc.querySelectorAll( '.wcw-online-sticker, .wcw-bubble-online-dot' ).forEach( ( el ) => ( el.style.display = values.show_online_sticker ? '' : 'none' ) );
		const stickerText = doc.querySelector( '.wcw-online-text' );
		if ( stickerText ) {
			stickerText.textContent = values.online_sticker_text;
		}

		const input = doc.getElementById( 'wcw-input-active' );
		if ( input ) {
			input.placeholder = preview.input || '';
		}

		// A sample conversation, up to the route buttons.
		const messages = doc.getElementById( 'wcw-chat-messages' );
		if ( messages ) {
			messages.textContent = '';
			const say = ( text, who ) => {
				const el = doc.createElement( 'div' );
				el.className = 'wcw-msg ' + who;
				el.textContent = text;
				messages.appendChild( el );
			};
			greetingLines( values ).forEach( ( line ) => say( line, 'bot' ) );
			say( preview.visitor || 'Jordan', 'user' );
			say( ( preview.askRoute || '' ).replace( '{name}', preview.visitor || 'Jordan' ), 'bot' );
			if ( ( preview.routes || [] ).length ) {
				const group = doc.createElement( 'div' );
				group.className = 'wcw-department-buttons';
				preview.routes.forEach( ( text ) => {
					const btn = doc.createElement( 'button' );
					btn.type = 'button';
					btn.className = 'wcw-department-btn';
					btn.tabIndex = -1;
					btn.textContent = text;
					group.appendChild( btn );
				} );
				messages.appendChild( group );
			}
		}
	}, [ ready, values, open, device ] );

	const shownWidth = Math.min( boxWidth || size.width, size.maxShown );
	const scale = shownWidth / size.width;

	return (
		<div ref={ boxRef } className={ `wcw-st-preview__box is-${ device }` }>
			<div className="wcw-st-preview__screen" style={ { width: size.width * scale, height: size.height * scale } }>
				<iframe
					ref={ frameRef }
					title={ __( 'Preview of the chat widget', 'whatomate-chat-widget' ) }
					srcDoc={ srcDoc }
					onLoad={ () => setReady( true ) }
					tabIndex={ -1 }
					style={ { width: size.width, height: size.height, transform: `scale(${ scale })` } }
				/>
				{ ! values.enabled && (
					<div className="wcw-st-preview__off">{ __( 'Hidden on your site: "Show the chat" is off.', 'whatomate-chat-widget' ) }</div>
				) }
			</div>
		</div>
	);
}

function Toggle2( { label, value, options, onChange } ) {
	return (
		<div className="wcw-st-switch" role="group" aria-label={ label }>
			{ options.map( ( o ) => (
				<Button key={ o.value } size="compact" variant={ value === o.value ? 'primary' : 'secondary' } aria-pressed={ value === o.value } onClick={ () => onChange( o.value ) }>
					{ o.label }
				</Button>
			) ) }
		</div>
	);
}

/* ---------- Form sections ---------- */

function Section( { title, children, description } ) {
	return (
		<section className="wcw-st-section">
			<h2>{ title }</h2>
			{ description && <p className="wcw-st-muted">{ description }</p> }
			<div className="wcw-st-fields">{ children }</div>
		</section>
	);
}

const isHex = ( v ) => /^#[0-9A-F]{6}$/i.test( v );

/**
 * Any colour: a swatch that opens a full colour picker, a hex box to type
 * or paste a code, and a few quick presets.
 */
function ColourField( { label, value, presets, onChange } ) {
	const [ text, setText ] = useState( value );
	useEffect( () => setText( value ), [ value ] );
	const id = useRef( `wcw-colour-${ Math.random().toString( 36 ).slice( 2, 8 ) }` ).current;

	const typed = ( v ) => {
		let next = v.trim();
		if ( next && next[ 0 ] !== '#' ) {
			next = '#' + next;
		}
		if ( /^#[0-9A-F]{3}$/i.test( next ) ) {
			next = '#' + next.slice( 1 ).split( '' ).map( ( c ) => c + c ).join( '' );
		}
		setText( v );
		if ( isHex( next ) ) {
			onChange( next.toUpperCase() );
		}
	};

	return (
		<div className="wcw-st-colour">
			<label className="wcw-st-label" htmlFor={ id }>{ label }</label>
			<div className="wcw-st-colour__row">
				<Dropdown
					popoverProps={ { placement: 'bottom-start' } }
					renderToggle={ ( { isOpen, onToggle } ) => (
						<Button
							className="wcw-st-colour__swatch"
							onClick={ onToggle }
							aria-expanded={ isOpen }
							label={ sprintf(
								/* translators: 1: field name, 2: hex colour */
								__( 'Choose %1$s colour (now %2$s)', 'whatomate-chat-widget' ),
								label,
								value
							) }
						>
							<ColorIndicator colorValue={ value } />
						</Button>
					) }
					renderContent={ () => (
						<div className="wcw-st-colour__picker">
							<ColorPicker color={ value } onChange={ ( c ) => isHex( c ) && onChange( c.toUpperCase() ) } enableAlpha={ false } copyFormat="hex" />
						</div>
					) }
				/>
				<input
					id={ id }
					className={ `wcw-st-colour__hex ${ isHex( text.startsWith( '#' ) ? text : '#' + text ) || /^#?[0-9A-F]{3}$/i.test( text ) ? '' : 'is-invalid' }` }
					type="text"
					value={ text }
					maxLength={ 7 }
					spellCheck={ false }
					autoComplete="off"
					aria-describedby={ `${ id }-help` }
					onChange={ ( e ) => typed( e.target.value ) }
					onBlur={ () => setText( value ) }
				/>
				<div className="wcw-st-colour__presets" role="group" aria-label={ __( 'Quick picks', 'whatomate-chat-widget' ) }>
					{ presets.map( ( p ) => (
						<Button
							key={ p.color }
							className={ `wcw-st-colour__preset ${ p.color === value ? 'is-current' : '' }` }
							onClick={ () => onChange( p.color ) }
							label={ p.name }
							showTooltip
							aria-pressed={ p.color === value }
						>
							<ColorIndicator colorValue={ p.color } />
						</Button>
					) ) }
				</div>
			</div>
			<p id={ `${ id }-help` } className="wcw-st-muted wcw-st-hint">{ __( 'Click the colour to pick any shade, or type a hex code such as #2E8B7A.', 'whatomate-chat-widget' ) }</p>
		</div>
	);
}

function ConnectionTest( { values, secret } ) {
	const [ state, setState ] = useState( null );
	const run = async () => {
		setState( { busy: true } );
		try {
			const r = await apiFetch( { path: '/chatneo/v1/crm/test', method: 'POST', data: { base_url: values.crm_base_url, api_key: values.crm_api_key, api_secret: secret } } );
			setState( { ok: r.success, message: r.message } );
		} catch ( e ) {
			setState( { ok: false, message: e.message || __( 'The test could not run. Reload the page and try again.', 'whatomate-chat-widget' ) } );
		}
	};
	return (
		<div className="wcw-st-test">
			<Button variant="secondary" onClick={ run } isBusy={ state?.busy } disabled={ state?.busy || ! values.crm_base_url.trim() } accessibleWhenDisabled>
				{ __( 'Test connection', 'whatomate-chat-widget' ) }
			</Button>
			<span className="wcw-st-muted">{ __( 'Uses the values above, even before saving. Nothing is created in ERPNext.', 'whatomate-chat-widget' ) }</span>
			{ state && ! state.busy && (
				<Notice status={ state.ok ? 'success' : 'error' } isDismissible={ false }>
					{ state.message }
				</Notice>
			) }
		</div>
	);
}

/* ---------- App ---------- */

function SettingsApp() {
	const [ values, setValues ] = useState( null );
	const [ saved, setSaved ] = useState( '' );
	const [ secret, setSecret ] = useState( '' );
	const [ notice, setNotice ] = useState( null );
	const [ saving, setSaving ] = useState( false );
	const [ device, setDevice ] = useState( 'desktop' );
	const [ open, setOpen ] = useState( true );

	const load = useCallback( ( s ) => {
		setValues( s );
		setSaved( JSON.stringify( s ) );
		setSecret( '' );
	}, [] );

	useEffect( () => {
		apiFetch( { path: '/chatneo/v1/settings' } )
			.then( ( r ) => load( r.settings ) )
			.catch( ( e ) => setNotice( { status: 'error', message: e.message || __( 'Could not load the settings.', 'whatomate-chat-widget' ) } ) );
	}, [ load ] );

	const dirty = values !== null && ( JSON.stringify( values ) !== saved || secret !== '' );

	useEffect( () => {
		const warn = ( e ) => {
			if ( dirty ) {
				e.preventDefault();
				e.returnValue = '';
			}
		};
		window.addEventListener( 'beforeunload', warn );
		return () => window.removeEventListener( 'beforeunload', warn );
	}, [ dirty ] );

	if ( values === null ) {
		return notice ? <Notice status={ notice.status } isDismissible={ false }>{ notice.message }</Notice> : <Spinner />;
	}

	const set = ( patch ) => setValues( ( v ) => ( { ...v, ...patch } ) );
	const countryOptions = [
		{ value: 'auto', label: __( "Visitor's location (automatic)", 'whatomate-chat-widget' ) },
		...countryList(),
	];
	const ratio = contrastRatio( values.bubble_color, values.foreground_color );
	const digits = digitsOf( values.whatsapp_number );
	const numberLooksWrong = values.whatsapp_number.trim() !== '' && ( digits.length < 8 || digits.length > 15 );

	const save = async () => {
		setSaving( true );
		try {
			const data = { ...values };
			delete data.has_secret;
			if ( secret.trim() !== '' ) {
				data.crm_api_secret = secret;
			}
			const r = await apiFetch( { path: '/chatneo/v1/settings', method: 'POST', data: { settings: data } } );
			load( r.settings );
			const parts = [ __( 'Settings saved.', 'whatomate-chat-widget' ), ...( r.warnings || [] ) ];
			if ( r.cache ) {
				parts.push( r.cache );
			}
			setNotice( { status: r.warnings?.length ? 'warning' : 'success', message: parts.join( ' ' ) } );
		} catch ( e ) {
			setNotice( { status: 'error', message: e.message || __( 'Could not save.', 'whatomate-chat-widget' ) } );
		}
		setSaving( false );
	};

	return (
		<div className="wcw-st">
			<div className="wcw-st__bar">
				<span className={ `wcw-st__state ${ dirty ? 'is-dirty' : '' }` } role="status">
					{ dirty ? __( 'Unsaved changes', 'whatomate-chat-widget' ) : __( 'All changes saved', 'whatomate-chat-widget' ) }
				</span>
				<Button variant="primary" onClick={ save } isBusy={ saving } disabled={ saving || ! dirty } accessibleWhenDisabled>
					{ __( 'Save settings', 'whatomate-chat-widget' ) }
				</Button>
			</div>
			{ notice && (
				<Notice status={ notice.status } onRemove={ () => setNotice( null ) } className="wcw-st__notice">
					{ notice.message }
				</Notice>
			) }

			<div className="wcw-st__layout">
				<div className="wcw-st__form">
					<Section title={ __( 'Chat bubble', 'whatomate-chat-widget' ) }>
						<ToggleControl
							__nextHasNoMarginBottom
							label={ __( 'Show the chat on your site', 'whatomate-chat-widget' ) }
							checked={ values.enabled }
							onChange={ ( enabled ) => set( { enabled } ) }
						/>
						<TextControl
							{ ...FIELD }
							label={ __( 'Bubble label', 'whatomate-chat-widget' ) }
							value={ values.greeting_text }
							onChange={ ( greeting_text ) => set( { greeting_text } ) }
							help={ __( 'Next to the bubble on computers, and as the chat window title.', 'whatomate-chat-widget' ) }
						/>
						<RadioControl
							label={ __( 'Position', 'whatomate-chat-widget' ) }
							selected={ values.position }
							options={ [
								{ value: 'bottom-right', label: __( 'Bottom right', 'whatomate-chat-widget' ) },
								{ value: 'bottom-left', label: __( 'Bottom left', 'whatomate-chat-widget' ) },
							] }
							onChange={ ( position ) => set( { position } ) }
						/>
						<ToggleControl
							__nextHasNoMarginBottom
							label={ __( 'Show an "online" badge', 'whatomate-chat-widget' ) }
							checked={ values.show_online_sticker }
							onChange={ ( show_online_sticker ) => set( { show_online_sticker } ) }
							help={ __( 'On phones it shrinks to a small dot on the bubble.', 'whatomate-chat-widget' ) }
						/>
						{ values.show_online_sticker && (
							<TextControl { ...FIELD } label={ __( 'Badge text', 'whatomate-chat-widget' ) } value={ values.online_sticker_text } onChange={ ( online_sticker_text ) => set( { online_sticker_text } ) } />
						) }
					</Section>

					<Section title={ __( 'Colours', 'whatomate-chat-widget' ) } description={ __( 'The background colour is used for the bubble, the window header and the visitor\'s own messages.', 'whatomate-chat-widget' ) }>
						<ColourField label={ __( 'Background', 'whatomate-chat-widget' ) } value={ values.bubble_color } presets={ BACKGROUNDS } onChange={ ( bubble_color ) => set( { bubble_color } ) } />
						<ColourField label={ __( 'Text and icons', 'whatomate-chat-widget' ) } value={ values.foreground_color } presets={ FOREGROUNDS } onChange={ ( foreground_color ) => set( { foreground_color } ) } />
						{ ratio !== null && ratio < 3 && ( () => {
							const better = values.foreground_color.toUpperCase() === '#000000' ? '#FFFFFF' : '#000000';
							const betterRatio = contrastRatio( values.bubble_color, better );
							return (
								<Notice status={ ratio < 1.5 ? 'warning' : 'info' } isDismissible={ false }>
									{ sprintf(
										/* translators: %s: contrast ratio such as 1.9 */
										__( 'Small text in this colour pair is hard for some visitors to read (contrast %s:1; 3:1 or more is easier).', 'whatomate-chat-widget' ),
										ratio.toFixed( 1 )
									) }
									{ betterRatio > ratio && betterRatio >= 3 && (
										<>
											{ ' ' }
											<Button variant="link" onClick={ () => set( { foreground_color: better } ) }>
												{ better === '#000000'
													? sprintf(
															/* translators: %s: contrast ratio */
															__( 'Use black text (%s:1)', 'whatomate-chat-widget' ),
															betterRatio.toFixed( 1 )
													  )
													: sprintf(
															/* translators: %s: contrast ratio */
															__( 'Use white text (%s:1)', 'whatomate-chat-widget' ),
															betterRatio.toFixed( 1 )
													  ) }
											</Button>
										</>
									) }
								</Notice>
							);
						} )() }
					</Section>

					<Section title={ __( 'Greeting', 'whatomate-chat-widget' ) } description={ __( 'With both filled in, the chat introduces a person from your company. Leave either blank for a general greeting.', 'whatomate-chat-widget' ) }>
						<div className="wcw-st-row">
							<TextControl { ...FIELD } label={ __( 'Agent name', 'whatomate-chat-widget' ) } value={ values.agent_name } placeholder="Sarah" onChange={ ( agent_name ) => set( { agent_name } ) } />
							<TextControl { ...FIELD } label={ __( 'Company name', 'whatomate-chat-widget' ) } value={ values.site_name } placeholder="Acme Corp" onChange={ ( site_name ) => set( { site_name } ) } />
						</div>
						<p className="wcw-st-muted">
							{ __( 'The departments visitors choose from, and what each asks, are set up in the Route Builder.', 'whatomate-chat-widget' ) }{ ' ' }
							<a href={ config.routesUrl }>{ __( 'Open Route Builder', 'whatomate-chat-widget' ) }</a>
						</p>
					</Section>

					<Section title={ __( 'WhatsApp', 'whatomate-chat-widget' ) }>
						<TextControl
							{ ...FIELD }
							label={ __( 'Business number', 'whatomate-chat-widget' ) }
							value={ values.whatsapp_number }
							placeholder="+971500000000"
							type="tel"
							onChange={ ( whatsapp_number ) => set( { whatsapp_number } ) }
							help={ __( 'With country code. Every route that ends on WhatsApp sends visitors here. Without a number the chat stays hidden.', 'whatomate-chat-widget' ) }
						/>
						{ numberLooksWrong && (
							<Notice status="warning" isDismissible={ false }>
								{ __( 'That doesn\'t look like a full international number. Include the country code, e.g. +971 for the UAE.', 'whatomate-chat-widget' ) }
							</Notice>
						) }
						{ digits.length >= 8 && (
							<p className="wcw-st-muted">
								<a href={ `https://wa.me/${ digits }` } target="_blank" rel="noopener noreferrer">
									{ __( 'Open this number in WhatsApp to check it', 'whatomate-chat-widget' ) }
									<span className="screen-reader-text">{ __( '(opens in a new tab)', 'whatomate-chat-widget' ) }</span>
								</a>
							</p>
						) }
						<SelectControl
							{ ...FIELD }
							label={ __( 'Phone questions start on', 'whatomate-chat-widget' ) }
							value={ values.phone_country }
							options={ countryOptions }
							onChange={ ( phone_country ) => set( { phone_country } ) }
							help={ __( 'When a route asks for a phone number, this country is selected first; visitors can still pick another. "Visitor\'s location" uses the time zone of their device (nothing is sent to any outside service), and falls back to your WhatsApp number\'s country.', 'whatomate-chat-widget' ) }
						/>
					</Section>

					<Section title={ __( 'CRM connection', 'whatomate-chat-widget' ) } description={ __( 'One ERPNext site serves both ERPNext CRM and Frappe CRM. Which one each route sends to is set in the Route Builder.', 'whatomate-chat-widget' ) }>
						<TextControl { ...FIELD } label={ __( 'ERPNext address', 'whatomate-chat-widget' ) } type="url" value={ values.crm_base_url } placeholder="https://erp.example.com" onChange={ ( crm_base_url ) => set( { crm_base_url } ) } />
						<div className="wcw-st-row">
							<TextControl { ...FIELD } label={ __( 'API key', 'whatomate-chat-widget' ) } value={ values.crm_api_key } autoComplete="off" onChange={ ( crm_api_key ) => set( { crm_api_key } ) } />
							<TextControl
								{ ...FIELD }
								label={ __( 'API secret', 'whatomate-chat-widget' ) }
								type="password"
								autoComplete="new-password"
								value={ secret }
								placeholder={ values.has_secret ? __( 'Saved. Leave blank to keep it.', 'whatomate-chat-widget' ) : '' }
								onChange={ setSecret }
								help={ __( 'Never shown again after saving.', 'whatomate-chat-widget' ) }
							/>
						</div>
						<ConnectionTest values={ values } secret={ secret } />
						<ToggleControl
							__nextHasNoMarginBottom
							label={ __( 'If a send fails, try again automatically', 'whatomate-chat-widget' ) }
							checked={ values.crm_auto_retry }
							onChange={ ( crm_auto_retry ) => set( { crm_auto_retry } ) }
							help={ sprintf(
								/* translators: 1: number of tries, 2: number of days */
								__( 'Up to %1$d tries, with longer gaps each time, for conversations under %2$d days old.', 'whatomate-chat-widget' ),
								config.autoRetry?.maxAttempts || 5,
								config.autoRetry?.maxAgeDays || 7
							) }
						/>
					</Section>
				</div>

				<aside className="wcw-st__preview" aria-label={ __( 'Preview', 'whatomate-chat-widget' ) }>
					<div className="wcw-st-preview__head">
						<strong>{ __( 'Preview', 'whatomate-chat-widget' ) }</strong>
						<Toggle2
							label={ __( 'Screen', 'whatomate-chat-widget' ) }
							value={ device }
							onChange={ setDevice }
							options={ [
								{ value: 'desktop', label: __( 'Computer', 'whatomate-chat-widget' ) },
								{ value: 'phone', label: __( 'Phone', 'whatomate-chat-widget' ) },
							] }
						/>
						<Toggle2
							label={ __( 'Chat window', 'whatomate-chat-widget' ) }
							value={ open ? 'open' : 'closed' }
							onChange={ ( v ) => setOpen( v === 'open' ) }
							options={ [
								{ value: 'closed', label: __( 'Closed', 'whatomate-chat-widget' ) },
								{ value: 'open', label: __( 'Open', 'whatomate-chat-widget' ) },
							] }
						/>
					</div>
					<WidgetPreview values={ values } device={ device } open={ open } />
					<p className="wcw-st-muted">{ __( 'Updates as you type. Visitors see the change after you save (and clear your page cache, if you use one).', 'whatomate-chat-widget' ) }</p>
				</aside>
			</div>
		</div>
	);
}

const root = document.getElementById( 'wcw-settings-app' );
if ( root ) {
	createRoot( root ).render( <SettingsApp /> );
}
