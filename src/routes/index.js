/**
 * ChatNeo > Route Builder (2.1). A list of routes beside an editor with
 * three tabs: Conversation (questions), Ending (WhatsApp or a contact
 * message) and CRM (where finished conversations go, with the CRM's own
 * fields read live so required ones can be checked before saving).
 *
 * Loads and saves every route at once through chatneo/v1/routes; the
 * server cleans the data with WCW_Routes::sanitize_routes().
 *
 * Uses only long-stable @wordpress/components, so it runs on WordPress 6.8+.
 */
import { createRoot, useState, useEffect, useMemo, useRef, useCallback } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import { addQueryArgs } from '@wordpress/url';
import {
	Button,
	CheckboxControl,
	Modal,
	Notice,
	RadioControl,
	SelectControl,
	Spinner,
	TabPanel,
	TextControl,
	TextareaControl,
	ToggleControl,
} from '@wordpress/components';

import './style.css';

const config = window.wcwRoutes || {};

// Props that keep 6.8-era components quiet about their upcoming defaults.
const FIELD = { __nextHasNoMarginBottom: true, __next40pxDefaultSize: true };

const QUESTION_TYPES = [
	{ value: 'text', label: __( 'Text', 'whatomate-chat-widget' ) },
	{ value: 'phone', label: __( 'Phone number', 'whatomate-chat-widget' ) },
	{ value: 'email', label: __( 'Email address', 'whatomate-chat-widget' ) },
];

// Values a route can send to the CRM besides its own answers.
const BUILT_IN_VALUES = [
	{ key: 'name', label: __( 'Name', 'whatomate-chat-widget' ) },
	{ key: 'first_name', label: __( 'First name (from Name)', 'whatomate-chat-widget' ) },
	{ key: 'last_name', label: __( 'Last name (from Name)', 'whatomate-chat-widget' ) },
	{ key: 'label', label: __( 'Route name', 'whatomate-chat-widget' ) },
];

let uidCounter = 0;
const uid = () => `u${ ++uidCounter }`;

/* ---------- Shape conversion ---------- */

function toEditable( route ) {
	const crm = route.crm || {};
	return {
		_uid: uid(),
		id: route.id || '',
		label: route.label || '',
		questions: ( route.questions || [] ).map( ( q ) => ( { ...q, _uid: uid(), _new: false } ) ),
		final_action: {
			type: 'direct_message' === route.final_action?.type ? 'direct_message' : 'whatsapp',
			message_template: route.final_action?.message_template || '',
			contact_phone: route.final_action?.contact_phone || '',
			contact_email: route.final_action?.contact_email || '',
		},
		crm: {
			enabled: !! crm.enabled,
			connector: crm.connector || ( config.connectors?.[ 0 ]?.id ?? 'erpnext_crm' ),
			doctype: crm.doctype || '',
			lead_owner: crm.lead_owner || '',
			field_map: { ...( crm.field_map || {} ) },
			static_rows: Object.entries( crm.static_fields || {} ).map( ( [ field, value ] ) => ( { _uid: uid(), field, value } ) ),
		},
	};
}

function toSaved( route ) {
	const static_fields = {};
	route.crm.static_rows.forEach( ( row ) => {
		if ( row.field.trim() !== '' ) {
			static_fields[ row.field.trim() ] = row.value;
		}
	} );
	return {
		id: route.id,
		label: route.label,
		questions: route.questions.map( ( { key, type, prompt, required } ) => ( { key, type, prompt, required } ) ),
		final_action: { ...route.final_action },
		crm: {
			enabled: route.crm.enabled,
			connector: route.crm.connector,
			doctype: route.crm.doctype,
			lead_owner: route.crm.lead_owner,
			field_map: route.crm.field_map,
			static_fields,
		},
	};
}

function blankRoute( n ) {
	const route = toEditable( {
		label: sprintf(
			/* translators: %d: route number */
			__( 'New route %d', 'whatomate-chat-widget' ),
			n
		),
		questions: [
			{ key: 'phone', type: 'phone', prompt: __( "What's the best number to reach you on? Please include your country code.", 'whatomate-chat-widget' ), required: true },
		],
		final_action: { type: 'whatsapp', message_template: "Hi, I need help with {label}.\nName: {name}\nPhone: {phone}" },
		crm: { enabled: false },
	} );
	// Nothing saved yet, so its answer names can still change.
	route.questions = route.questions.map( ( q ) => ( { ...q, _new: true, _keyTouched: true } ) );
	return route;
}

/** "What's your budget?" → "whats_your_budget", unique within the route. */
function keyFromPrompt( prompt, taken ) {
	const words = prompt.toLowerCase().replace( /[^a-z0-9\s]/g, '' ).split( /\s+/ ).filter( Boolean ).slice( 0, 3 );
	const base = words.join( '_' ) || 'answer';
	let key = base;
	let i = 2;
	while ( taken.includes( key ) ) {
		key = `${ base }_${ i++ }`;
	}
	return key;
}

/* ---------- Checks ---------- */

function recordTypeOf( route ) {
	const connector = ( config.connectors || [] ).find( ( c ) => c.id === route.crm.connector );
	return route.crm.doctype.trim() || connector?.default_type || '';
}

/**
 * Problems that stop saving (blocking) and CRM mapping warnings (shown,
 * not blocking: the CRM is the final judge, and the field list may be
 * out of date or unavailable).
 *
 * @param {Object}      route  Editable route.
 * @param {Array|null}  fields The CRM's fields for this route's record type, if loaded.
 */
function checkRoute( route, fields ) {
	const blocking = [];
	const crm = [];

	if ( route.label.trim() === '' ) {
		blocking.push( __( 'Give the route a name.', 'whatomate-chat-widget' ) );
	}
	route.questions.forEach( ( q, i ) => {
		if ( q.prompt.trim() === '' ) {
			blocking.push(
				sprintf(
					/* translators: %d: question number */
					__( 'Question %d has no text.', 'whatomate-chat-widget' ),
					i + 1
				)
			);
		}
	} );
	if ( route.final_action.message_template.trim() === '' ) {
		blocking.push( __( 'Write the message for the ending.', 'whatomate-chat-widget' ) );
	}

	if ( ! route.crm.enabled || ! fields ) {
		return { blocking, crm, crmChecked: false };
	}

	const byName = Object.fromEntries( fields.map( ( f ) => [ f.name, f ] ) );
	const filled = new Map(); // CRM field → what fills it
	Object.entries( route.crm.field_map ).forEach( ( [ ours, theirs ] ) => {
		if ( theirs ) {
			filled.set( theirs, [ ...( filled.get( theirs ) || [] ), ours ] );
		}
	} );
	route.crm.static_rows.forEach( ( row ) => {
		if ( row.field.trim() ) {
			filled.set( row.field.trim(), [ ...( filled.get( row.field.trim() ) || [] ), '=' ] );
		}
	} );
	if ( route.crm.lead_owner.trim() ) {
		filled.set( 'lead_owner', [ ...( filled.get( 'lead_owner' ) || [] ), 'owner' ] );
	}

	fields.filter( ( f ) => f.required && ! filled.has( f.name ) ).forEach( ( f ) => {
		crm.push(
			sprintf(
				/* translators: 1: CRM field label, 2: CRM field name */
				__( '%1$s (%2$s) is required by the CRM but nothing fills it. Map an answer to it or add a fixed value.', 'whatomate-chat-widget' ),
				f.label,
				f.name
			)
		);
	} );
	filled.forEach( ( sources, name ) => {
		const f = byName[ name ];
		if ( ! f ) {
			crm.push(
				sprintf(
					/* translators: %s: CRM field name */
					__( '"%s" is not a field of this record type. Check the spelling.', 'whatomate-chat-widget' ),
					name
				)
			);
		} else if ( f.read_only ) {
			crm.push(
				sprintf(
					/* translators: 1: CRM field label, 2: CRM field name */
					__( '%1$s (%2$s) is read-only on the CRM form, so the CRM may replace what you send with its own value.', 'whatomate-chat-widget' ),
					f.label,
					name
				)
			);
		}
		if ( sources.length > 1 ) {
			crm.push(
				sprintf(
					/* translators: %s: CRM field name */
					__( '"%s" is filled more than once; only one value will arrive.', 'whatomate-chat-widget' ),
					name
				)
			);
		}
	} );
	route.crm.static_rows.forEach( ( row ) => {
		const f = byName[ row.field.trim() ];
		if ( f && f.choices?.length && row.value && ! f.choices.includes( row.value ) ) {
			crm.push(
				sprintf(
					/* translators: 1: value, 2: CRM field label */
					__( '"%1$s" is not one of the choices for %2$s.', 'whatomate-chat-widget' ),
					row.value,
					f.label
				)
			);
		}
	} );

	return { blocking, crm, crmChecked: true };
}

function placeholdersFor( route ) {
	const list = [ 'name', 'label', ...route.questions.map( ( q ) => q.key ) ];
	if ( route.final_action.type === 'direct_message' ) {
		list.push( 'contact_phone', 'contact_email' );
	}
	return list;
}

function unknownPlaceholders( route ) {
	const known = placeholdersFor( route );
	const used = [ ...route.final_action.message_template.matchAll( /\{([a-z0-9_-]+)\}/gi ) ].map( ( m ) => m[ 1 ] );
	return [ ...new Set( used.filter( ( p ) => ! known.includes( p ) ) ) ];
}

/* ---------- Small pieces ---------- */

function ConfirmModal( { title, message, confirmLabel, onConfirm, onCancel } ) {
	return (
		<Modal title={ title } onRequestClose={ onCancel } size="small">
			<p>{ message }</p>
			<div className="wcw-rb__modal-buttons">
				<Button variant="tertiary" onClick={ onCancel }>
					{ __( 'Cancel', 'whatomate-chat-widget' ) }
				</Button>
				<Button variant="primary" isDestructive onClick={ onConfirm }>
					{ confirmLabel }
				</Button>
			</div>
		</Modal>
	);
}

function MoveButtons( { index, count, onMove, label } ) {
	return (
		<span className="wcw-rb__move">
			<Button
				size="small"
				disabled={ index === 0 }
				accessibleWhenDisabled
				onClick={ () => onMove( index, index - 1 ) }
				label={ sprintf(
					/* translators: %s: item name */
					__( 'Move %s up', 'whatomate-chat-widget' ),
					label
				) }
			>
				↑
			</Button>
			<Button
				size="small"
				disabled={ index === count - 1 }
				accessibleWhenDisabled
				onClick={ () => onMove( index, index + 1 ) }
				label={ sprintf(
					/* translators: %s: item name */
					__( 'Move %s down', 'whatomate-chat-widget' ),
					label
				) }
			>
				↓
			</Button>
		</span>
	);
}

function move( list, from, to ) {
	const next = [ ...list ];
	const [ item ] = next.splice( from, 1 );
	next.splice( to, 0, item );
	return next;
}

/* ---------- Tabs ---------- */

function ConversationTab( { route, update } ) {
	const setQuestions = ( questions ) => update( { questions } );

	const updateQuestion = ( index, patch ) => {
		const questions = [ ...route.questions ];
		const before = questions[ index ];
		const q = { ...before, ...patch };
		// New questions get a key from their text until it's set by hand.
		if ( q._new && ! q._keyTouched && patch.prompt !== undefined ) {
			const taken = route.questions.filter( ( _, i ) => i !== index ).map( ( x ) => x.key );
			q.key = keyFromPrompt( q.prompt, taken );
		}
		questions[ index ] = q;
		// Keep the CRM mapping attached when a key changes.
		let field_map = route.crm.field_map;
		if ( before.key !== q.key && field_map[ before.key ] !== undefined ) {
			field_map = { ...field_map, [ q.key ]: field_map[ before.key ] };
			delete field_map[ before.key ];
		}
		update( { questions, crm: { ...route.crm, field_map } } );
	};

	const addQuestion = () => {
		setQuestions( [
			...route.questions,
			{ _uid: uid(), _new: true, key: keyFromPrompt( '', route.questions.map( ( q ) => q.key ) ), type: 'text', prompt: '', required: true },
		] );
	};

	return (
		<div className="wcw-rb__tab">
			<p className="wcw-rb__intro">
				{ __( 'After the visitor gives their name and picks this route, the chat asks these questions in order.', 'whatomate-chat-widget' ) }
			</p>
			{ route.questions.length === 0 && (
				<p className="wcw-muted">{ __( 'No questions: the chat goes straight to the ending.', 'whatomate-chat-widget' ) }</p>
			) }
			<ol className="wcw-rb__questions">
				{ route.questions.map( ( q, i ) => (
					<li key={ q._uid } className="wcw-rb__question">
						<div className="wcw-rb__question-head">
							<strong>
								{ sprintf(
									/* translators: %d: question number */
									__( 'Question %d', 'whatomate-chat-widget' ),
									i + 1
								) }
							</strong>
							<span>
								<MoveButtons
									index={ i }
									count={ route.questions.length }
									label={ sprintf(
										/* translators: %d: question number */
										__( 'question %d', 'whatomate-chat-widget' ),
										i + 1
									) }
									onMove={ ( from, to ) => setQuestions( move( route.questions, from, to ) ) }
								/>
								<Button size="small" isDestructive onClick={ () => setQuestions( route.questions.filter( ( _, j ) => j !== i ) ) }>
									{ __( 'Remove', 'whatomate-chat-widget' ) }
								</Button>
							</span>
						</div>
						<TextareaControl
							{ ...FIELD }
							label={ __( 'What the chat asks', 'whatomate-chat-widget' ) }
							value={ q.prompt }
							rows={ 2 }
							onChange={ ( prompt ) => updateQuestion( i, { prompt } ) }
						/>
						<div className="wcw-rb__row">
							<SelectControl
								{ ...FIELD }
								label={ __( 'Answer type', 'whatomate-chat-widget' ) }
								value={ q.type }
								options={ QUESTION_TYPES }
								onChange={ ( type ) => updateQuestion( i, { type } ) }
							/>
							{ q._new ? (
								<TextControl
									{ ...FIELD }
									label={ __( 'Answer name', 'whatomate-chat-widget' ) }
									value={ q.key }
									onChange={ ( key ) => updateQuestion( i, { key: key.toLowerCase().replace( /[^a-z0-9_-]/g, '' ), _keyTouched: true } ) }
								/>
							) : (
								<div className="wcw-rb__key">
									<span className="wcw-rb__key-label">{ __( 'Answer name', 'whatomate-chat-widget' ) }</span>
									<code>{ q.key }</code>
								</div>
							) }
						</div>
						<CheckboxControl
							__nextHasNoMarginBottom
							label={ __( 'Visitor must answer', 'whatomate-chat-widget' ) }
							checked={ !! q.required }
							onChange={ ( required ) => updateQuestion( i, { required } ) }
						/>
						<p className="wcw-muted wcw-rb__hint">
							{ sprintf(
								/* translators: %s: placeholder such as {phone} */
								__( 'Use %s in the ending message to insert this answer.', 'whatomate-chat-widget' ),
								`{${ q.key }}`
							) }
							{ ! q._new && ' ' + __( 'The answer name of a saved question stays fixed so past submissions keep matching.', 'whatomate-chat-widget' ) }
						</p>
					</li>
				) ) }
			</ol>
			<Button variant="secondary" onClick={ addQuestion }>
				{ __( 'Add question', 'whatomate-chat-widget' ) }
			</Button>
		</div>
	);
}

function EndingTab( { route, update } ) {
	const textareaRef = useRef();
	const fa = route.final_action;
	const setFA = ( patch ) => update( { final_action: { ...fa, ...patch } } );
	const unknown = unknownPlaceholders( route );

	const insert = ( token ) => {
		const el = textareaRef.current;
		const text = fa.message_template;
		const start = el ? el.selectionStart : text.length;
		const end = el ? el.selectionEnd : text.length;
		setFA( { message_template: text.slice( 0, start ) + token + text.slice( end ) } );
		window.requestAnimationFrame( () => {
			if ( el ) {
				el.focus();
				el.setSelectionRange( start + token.length, start + token.length );
			}
		} );
	};

	const sample = {
		name: 'Jordan Lee',
		label: route.label,
		contact_phone: fa.contact_phone || '+971 4 000 0000',
		contact_email: fa.contact_email || 'team@example.com',
	};
	route.questions.forEach( ( q ) => {
		sample[ q.key ] = q.type === 'phone' ? '+971500000000' : q.type === 'email' ? 'jordan@example.com' : `(${ q.key })`;
	} );
	const preview = fa.message_template.replace( /\{([a-z0-9_-]+)\}/gi, ( m, k ) => ( k in sample ? sample[ k ] : m ) );

	return (
		<div className="wcw-rb__tab">
			<RadioControl
				label={ __( 'When the visitor has answered everything', 'whatomate-chat-widget' ) }
				selected={ fa.type }
				options={ [
					{ value: 'whatsapp', label: __( 'Hand over to WhatsApp with this message filled in', 'whatomate-chat-widget' ) },
					{ value: 'direct_message', label: __( 'Show this message in the chat (no WhatsApp)', 'whatomate-chat-widget' ) },
				] }
				onChange={ ( type ) => setFA( { type } ) }
			/>
			{ fa.type === 'whatsapp' && (
				<p className="wcw-muted wcw-rb__hint">
					{ __( 'The visitor taps Send in WhatsApp themselves; WhatsApp does not allow sending for them. All WhatsApp routes use the number in Settings.', 'whatomate-chat-widget' ) }
				</p>
			) }
			{ fa.type === 'direct_message' && (
				<div className="wcw-rb__row">
					<TextControl { ...FIELD } label={ __( 'Team phone', 'whatomate-chat-widget' ) } value={ fa.contact_phone } onChange={ ( contact_phone ) => setFA( { contact_phone } ) } />
					<TextControl { ...FIELD } label={ __( 'Team email', 'whatomate-chat-widget' ) } type="email" value={ fa.contact_email } onChange={ ( contact_email ) => setFA( { contact_email } ) } />
				</div>
			) }
			<TextareaControl
				{ ...FIELD }
				ref={ textareaRef }
				label={ __( 'Message', 'whatomate-chat-widget' ) }
				value={ fa.message_template }
				rows={ 5 }
				onChange={ ( message_template ) => setFA( { message_template } ) }
			/>
			<div className="wcw-rb__chips" role="group" aria-label={ __( 'Insert a value', 'whatomate-chat-widget' ) }>
				<span className="wcw-muted">{ __( 'Insert:', 'whatomate-chat-widget' ) }</span>
				{ placeholdersFor( route ).map( ( p ) => (
					<Button key={ p } size="small" variant="secondary" onClick={ () => insert( `{${ p }}` ) }>
						{ `{${ p }}` }
					</Button>
				) ) }
			</div>
			{ unknown.length > 0 && (
				<Notice status="warning" isDismissible={ false }>
					{ sprintf(
						/* translators: %s: list of placeholders */
						__( 'Not filled in by anything, so visitors will see them as typed: %s', 'whatomate-chat-widget' ),
						unknown.map( ( p ) => `{${ p }}` ).join( ', ' )
					) }
				</Notice>
			) }
			<div className="wcw-rb__preview">
				<span className="wcw-rb__preview-label">{ __( 'Example', 'whatomate-chat-widget' ) }</span>
				<div className="wcw-rb__preview-bubble">{ preview || '—' }</div>
			</div>
		</div>
	);
}

function CrmFieldPicker( { label, value, fields, onChange, hideLabel } ) {
	if ( ! fields ) {
		return (
			<TextControl
				{ ...FIELD }
				label={ label }
				hideLabelFromVision={ hideLabel }
				value={ value }
				placeholder={ __( 'CRM field name', 'whatomate-chat-widget' ) }
				onChange={ ( v ) => onChange( v.trim() ) }
			/>
		);
	}
	const options = [
		{ value: '', label: __( '— Not sent —', 'whatomate-chat-widget' ) },
		...fields
			.filter( ( f ) => ! f.read_only || f.name === value )
			.map( ( f ) => ( { value: f.name, label: `${ f.label } (${ f.name })${ f.required ? ' *' : '' }` } ) ),
	];
	if ( value && ! fields.some( ( f ) => f.name === value ) ) {
		options.push( {
			value,
			label: sprintf(
				/* translators: %s: CRM field name */
				__( '%s (not found in the CRM)', 'whatomate-chat-widget' ),
				value
			),
		} );
	}
	return <SelectControl { ...FIELD } label={ label } hideLabelFromVision={ hideLabel } value={ value } options={ options } onChange={ onChange } />;
}

function CrmTab( { route, update, fieldsState, loadFields } ) {
	const crm = route.crm;
	const setCrm = ( patch ) => update( { crm: { ...crm, ...patch } } );
	const connector = ( config.connectors || [] ).find( ( c ) => c.id === crm.connector ) || config.connectors?.[ 0 ];
	const recordType = recordTypeOf( route );
	const knownTypes = Object.keys( connector?.record_types || {} );
	const isOtherType = crm.doctype.trim() !== '' && ! knownTypes.includes( crm.doctype.trim() );
	const [ otherMode, setOtherMode ] = useState( isOtherType );
	const fields = fieldsState?.fields || null;
	const check = checkRoute( route, fields );

	useEffect( () => {
		if ( crm.enabled && config.crmConnected && recordType && ! fieldsState ) {
			loadFields( crm.connector, recordType );
		}
	}, [ crm.enabled, crm.connector, recordType ] ); // eslint-disable-line react-hooks/exhaustive-deps

	if ( ! config.crmConnected ) {
		return (
			<div className="wcw-rb__tab">
				<Notice status="info" isDismissible={ false }>
					{ __( 'No CRM is connected yet. Add your ERPNext site address and API key in Settings; ERPNext CRM and Frappe CRM both use that one connection.', 'whatomate-chat-widget' ) }{ ' ' }
					<a href={ config.settingsUrl }>{ __( 'Open Settings', 'whatomate-chat-widget' ) }</a>
				</Notice>
			</div>
		);
	}

	const mapRows = [
		...BUILT_IN_VALUES,
		...route.questions.map( ( q ) => ( { key: q.key, label: q.prompt.trim() ? q.prompt : q.key } ) ),
	];

	const typeOptions = [
		...knownTypes.map( ( t ) => ( { value: t, label: connector.record_types[ t ] === t ? t : `${ connector.record_types[ t ] } (${ t })` } ) ),
		{ value: '__other', label: __( 'Another DocType…', 'whatomate-chat-widget' ) },
	];

	return (
		<div className="wcw-rb__tab">
			<ToggleControl
				__nextHasNoMarginBottom
				label={ __( 'Send finished conversations to a CRM', 'whatomate-chat-widget' ) }
				checked={ crm.enabled }
				onChange={ ( enabled ) => setCrm( { enabled } ) }
			/>
			{ crm.enabled && (
				<>
					<div className="wcw-rb__row">
						<SelectControl
							{ ...FIELD }
							label={ __( 'Send to', 'whatomate-chat-widget' ) }
							value={ crm.connector }
							options={ ( config.connectors || [] ).map( ( c ) => ( { value: c.id, label: c.label } ) ) }
							onChange={ ( id ) => {
								setOtherMode( false );
								setCrm( { connector: id, doctype: '' } );
							} }
						/>
						<SelectControl
							{ ...FIELD }
							label={ __( 'Create a', 'whatomate-chat-widget' ) }
							value={ otherMode ? '__other' : recordType }
							options={ typeOptions }
							onChange={ ( v ) => {
								if ( v === '__other' ) {
									setOtherMode( true );
								} else {
									setOtherMode( false );
									setCrm( { doctype: v === connector?.default_type ? '' : v } );
								}
							} }
						/>
						{ otherMode && (
							<TextControl
								{ ...FIELD }
								label={ __( 'DocType name', 'whatomate-chat-widget' ) }
								value={ crm.doctype }
								onChange={ ( doctype ) => setCrm( { doctype } ) }
								help={ __( 'Exactly as it appears in your CRM, e.g. Job Applicant.', 'whatomate-chat-widget' ) }
							/>
						) }
					</div>
					{ crm.connector === 'erpnext_crm' && config.connectors?.some( ( c ) => c.id === 'frappe_crm' ) && (
						<p className="wcw-muted wcw-rb__hint">
							{ __( 'If your site copies Leads into Frappe CRM (or the other way round), send each route to only one of them to avoid duplicates.', 'whatomate-chat-widget' ) }
						</p>
					) }

					<div className="wcw-rb__fields-status">
						{ fieldsState?.loading && (
							<span>
								<Spinner /> { __( 'Reading fields from the CRM…', 'whatomate-chat-widget' ) }
							</span>
						) }
						{ fieldsState?.error && (
							<Notice status="warning" isDismissible={ false }>
								{ fieldsState.error }{ ' ' }
								{ __( 'You can still type field names by hand.', 'whatomate-chat-widget' ) }
							</Notice>
						) }
						{ fields && (
							<span className="wcw-muted">
								{ sprintf(
									/* translators: 1: number of fields, 2: record type */
									__( '%1$d fields read from %2$s. * = required by the CRM.', 'whatomate-chat-widget' ),
									fields.length,
									recordType
								) }
							</span>
						) }
						<Button size="small" variant="tertiary" onClick={ () => loadFields( crm.connector, recordType, true ) } disabled={ fieldsState?.loading } accessibleWhenDisabled>
							{ fields ? __( 'Reload fields', 'whatomate-chat-widget' ) : __( 'Read fields from the CRM', 'whatomate-chat-widget' ) }
						</Button>
					</div>

					<h3 className="wcw-rb__subhead">{ __( 'What goes where', 'whatomate-chat-widget' ) }</h3>
					<table className="wcw-rb__map">
						<thead>
							<tr>
								<th scope="col">{ __( 'From the chat', 'whatomate-chat-widget' ) }</th>
								<th scope="col">{ __( 'CRM field', 'whatomate-chat-widget' ) }</th>
							</tr>
						</thead>
						<tbody>
							{ mapRows.map( ( row ) => (
								<tr key={ row.key }>
									<th scope="row">
										{ row.label }
										<code>{ row.key }</code>
									</th>
									<td>
										<CrmFieldPicker
											hideLabel
											label={ sprintf(
												/* translators: %s: value name */
												__( 'CRM field for %s', 'whatomate-chat-widget' ),
												row.label
											) }
											value={ crm.field_map[ row.key ] || '' }
											fields={ fields }
											onChange={ ( v ) => {
												const field_map = { ...crm.field_map };
												if ( v ) {
													field_map[ row.key ] = v;
												} else {
													delete field_map[ row.key ];
												}
												setCrm( { field_map } );
											} }
										/>
									</td>
								</tr>
							) ) }
						</tbody>
					</table>

					<h3 className="wcw-rb__subhead">{ __( 'Fixed values', 'whatomate-chat-widget' ) }</h3>
					<p className="wcw-muted wcw-rb__hint">
						{ __( 'Sent with every conversation from this route, e.g. a Source of "Website". If an answer above goes to the same field, the answer wins.', 'whatomate-chat-widget' ) }
					</p>
					{ crm.static_rows.map( ( row, i ) => {
						const f = fields?.find( ( x ) => x.name === row.field );
						const setRow = ( patch ) => {
							const static_rows = [ ...crm.static_rows ];
							static_rows[ i ] = { ...row, ...patch };
							setCrm( { static_rows } );
						};
						return (
							<div key={ row._uid } className="wcw-rb__row wcw-rb__static">
								<CrmFieldPicker label={ __( 'CRM field', 'whatomate-chat-widget' ) } value={ row.field } fields={ fields } onChange={ ( field ) => setRow( { field } ) } />
								{ f?.choices?.length ? (
									<SelectControl
										{ ...FIELD }
										label={ __( 'Value', 'whatomate-chat-widget' ) }
										value={ row.value }
										options={ [ { value: '', label: __( '— Choose —', 'whatomate-chat-widget' ) }, ...f.choices.map( ( c ) => ( { value: c, label: c } ) ) ] }
										onChange={ ( value ) => setRow( { value } ) }
									/>
								) : (
									<TextControl
										{ ...FIELD }
										label={ __( 'Value', 'whatomate-chat-widget' ) }
										value={ row.value }
										onChange={ ( value ) => setRow( { value } ) }
										help={
											f?.link_to
												? sprintf(
														/* translators: %s: CRM record type, e.g. UTM Source */
														__( 'Must be the name of an existing %s in the CRM.', 'whatomate-chat-widget' ),
														f.link_to
												  )
												: undefined
										}
									/>
								) }
								<Button size="small" isDestructive onClick={ () => setCrm( { static_rows: crm.static_rows.filter( ( _, j ) => j !== i ) } ) }>
									{ __( 'Remove', 'whatomate-chat-widget' ) }
								</Button>
							</div>
						);
					} ) }
					<Button variant="secondary" size="compact" onClick={ () => setCrm( { static_rows: [ ...crm.static_rows, { _uid: uid(), field: '', value: '' } ] } ) }>
						{ __( 'Add fixed value', 'whatomate-chat-widget' ) }
					</Button>

					<h3 className="wcw-rb__subhead">{ __( 'Owner', 'whatomate-chat-widget' ) }</h3>
					<TextControl
						{ ...FIELD }
						label={ __( 'Lead owner', 'whatomate-chat-widget' ) }
						type="email"
						value={ crm.lead_owner }
						onChange={ ( lead_owner ) => setCrm( { lead_owner } ) }
						help={ __( 'Email of the CRM user who should own new records. Leave blank to let the CRM decide. Only for record types with a Lead Owner field.', 'whatomate-chat-widget' ) }
					/>

					<h3 className="wcw-rb__subhead">{ __( 'Check', 'whatomate-chat-widget' ) }</h3>
					{ ! check.crmChecked && (
						<p className="wcw-muted">{ __( 'Read the fields from the CRM to check this mapping.', 'whatomate-chat-widget' ) }</p>
					) }
					{ check.crmChecked && check.crm.length === 0 && (
						<Notice status="success" isDismissible={ false }>
							{ __( 'Everything the CRM requires is filled, and every field exists.', 'whatomate-chat-widget' ) }
						</Notice>
					) }
					{ check.crmChecked && check.crm.length > 0 && (
						<Notice status="warning" isDismissible={ false }>
							<ul className="wcw-rb__issues">
								{ check.crm.map( ( msg ) => (
									<li key={ msg }>{ msg }</li>
								) ) }
							</ul>
						</Notice>
					) }
				</>
			) }
		</div>
	);
}

/* ---------- App ---------- */

function RouteBuilder() {
	const [ routes, setRoutes ] = useState( null );
	const [ savedJson, setSavedJson ] = useState( '' );
	const [ selected, setSelected ] = useState( 0 );
	const [ notice, setNotice ] = useState( null );
	const [ saving, setSaving ] = useState( false );
	const [ confirmDelete, setConfirmDelete ] = useState( false );
	const [ fieldCache, setFieldCache ] = useState( {} );

	// After a save, keep each route's internal id (by position) so the
	// editor stays on the same tab instead of starting over.
	const load = useCallback( ( payload, previous ) => {
		const editable = payload.routes.map( ( r, i ) => {
			const e = toEditable( r );
			if ( previous && previous[ i ] ) {
				e._uid = previous[ i ]._uid;
			}
			return e;
		} );
		setRoutes( editable );
		setSavedJson( JSON.stringify( editable.map( toSaved ) ) );
		config.connectors = payload.connectors;
		config.crmConnected = payload.crm_connected;
	}, [] );

	useEffect( () => {
		apiFetch( { path: '/chatneo/v1/routes' } )
			.then( load )
			.catch( ( e ) => setNotice( { status: 'error', message: e.message || __( 'Could not load the routes.', 'whatomate-chat-widget' ) } ) );
	}, [ load ] );

	const dirty = routes !== null && JSON.stringify( routes.map( toSaved ) ) !== savedJson;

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

	const requested = useRef( {} );
	const loadFields = useCallback( ( connector, recordType, force ) => {
		const key = `${ connector }|${ recordType }`;
		if ( requested.current[ key ] && ! force ) {
			return;
		}
		requested.current[ key ] = true;
		setFieldCache( ( c ) => ( { ...c, [ key ]: { loading: true } } ) );
		apiFetch( { path: addQueryArgs( '/chatneo/v1/crm/fields', { connector, record_type: recordType } ) } )
			.then( ( fields ) => setFieldCache( ( c ) => ( { ...c, [ key ]: { fields } } ) ) )
			.catch( ( e ) => setFieldCache( ( c ) => ( { ...c, [ key ]: { error: e.message || __( 'Could not read the fields.', 'whatomate-chat-widget' ) } } ) ) );
	}, [] );

	// Check every CRM route as soon as the screen opens, so the list can
	// flag a broken mapping without its CRM tab being opened first.
	const routesLoaded = routes !== null;
	useEffect( () => {
		if ( ! routesLoaded || ! config.crmConnected ) {
			return;
		}
		routes.filter( ( r ) => r.crm.enabled && recordTypeOf( r ) ).forEach( ( r ) => loadFields( r.crm.connector, recordTypeOf( r ) ) );
	}, [ routesLoaded ] ); // eslint-disable-line react-hooks/exhaustive-deps

	const fieldsFor = ( route ) => fieldCache[ `${ route.crm.connector }|${ recordTypeOf( route ) }` ];

	const checks = useMemo( () => ( routes || [] ).map( ( r ) => checkRoute( r, r.crm.enabled ? fieldsFor( r )?.fields || null : null ) ), [ routes, fieldCache ] ); // eslint-disable-line react-hooks/exhaustive-deps

	if ( routes === null ) {
		return notice ? <Notice status={ notice.status } isDismissible={ false }>{ notice.message }</Notice> : <Spinner />;
	}

	const route = routes[ selected ] || null;
	const updateRoute = ( patch ) => setRoutes( ( list ) => list.map( ( r, i ) => ( i === selected ? { ...r, ...patch } : r ) ) );

	const save = async () => {
		const problems = checks.flatMap( ( c, i ) => c.blocking.map( ( msg ) => `${ routes[ i ].label.trim() || __( '(unnamed route)', 'whatomate-chat-widget' ) }: ${ msg }` ) );
		if ( routes.length === 0 ) {
			problems.push( __( 'Keep at least one route, or visitors will have nothing to choose.', 'whatomate-chat-widget' ) );
		}
		if ( problems.length ) {
			setNotice( { status: 'error', message: __( 'Not saved yet:', 'whatomate-chat-widget' ), list: problems } );
			return;
		}
		setSaving( true );
		try {
			const payload = await apiFetch( { path: '/chatneo/v1/routes', method: 'POST', data: { routes: routes.map( toSaved ) } } );
			load( payload, routes );
			const crmWarnings = checks.reduce( ( n, c ) => n + c.crm.length, 0 );
			setNotice( {
				status: crmWarnings ? 'warning' : 'success',
				message: crmWarnings
					? __( 'Routes saved. Some CRM mappings still have warnings; check the CRM tab of the routes marked !.', 'whatomate-chat-widget' )
					: __( 'Routes saved. Visitors see the changes straight away (clear your page cache if you use one).', 'whatomate-chat-widget' ),
			} );
		} catch ( e ) {
			setNotice( { status: 'error', message: e.message || __( 'Could not save.', 'whatomate-chat-widget' ) } );
		}
		setSaving( false );
	};

	const addRoute = () => {
		setRoutes( [ ...routes, blankRoute( routes.length + 1 ) ] );
		setSelected( routes.length );
	};

	const duplicate = () => {
		const copy = toEditable( {
			...toSaved( route ),
			id: '',
			label: sprintf(
				/* translators: %s: route name */
				__( '%s (copy)', 'whatomate-chat-widget' ),
				route.label
			),
		} );
		const next = [ ...routes ];
		next.splice( selected + 1, 0, copy );
		setRoutes( next );
		setSelected( selected + 1 );
	};

	const remove = () => {
		setRoutes( routes.filter( ( _, i ) => i !== selected ) );
		setSelected( Math.max( 0, selected - 1 ) );
		setConfirmDelete( false );
	};

	const describe = ( r ) => {
		const parts = [
			sprintf(
				/* translators: %d: number of questions */
				_n( '%d question', '%d questions', r.questions.length, 'whatomate-chat-widget' ),
				r.questions.length
			),
			r.final_action.type === 'whatsapp' ? __( 'WhatsApp', 'whatomate-chat-widget' ) : __( 'Contact message', 'whatomate-chat-widget' ),
		];
		if ( r.crm.enabled ) {
			parts.push( ( config.connectors || [] ).find( ( c ) => c.id === r.crm.connector )?.label || __( 'CRM', 'whatomate-chat-widget' ) );
		}
		return parts.join( ' · ' );
	};

	return (
		<div className="wcw-rb">
			<div className="wcw-rb__bar">
				<span className={ `wcw-rb__state ${ dirty ? 'is-dirty' : '' }` } role="status">
					{ dirty ? __( 'Unsaved changes', 'whatomate-chat-widget' ) : __( 'All changes saved', 'whatomate-chat-widget' ) }
				</span>
				<Button variant="primary" onClick={ save } isBusy={ saving } disabled={ saving || ! dirty } accessibleWhenDisabled>
					{ __( 'Save routes', 'whatomate-chat-widget' ) }
				</Button>
			</div>

			{ notice && (
				<Notice status={ notice.status } onRemove={ () => setNotice( null ) } className="wcw-rb__notice">
					{ notice.message }
					{ notice.list && (
						<ul className="wcw-rb__issues">
							{ notice.list.map( ( m ) => (
								<li key={ m }>{ m }</li>
							) ) }
						</ul>
					) }
				</Notice>
			) }

			<div className="wcw-rb__layout">
				<nav className="wcw-rb__list" aria-label={ __( 'Routes', 'whatomate-chat-widget' ) }>
					<p className="wcw-muted wcw-rb__list-intro">{ __( 'Visitors pick one of these, in this order.', 'whatomate-chat-widget' ) }</p>
					<ul>
						{ routes.map( ( r, i ) => {
							const c = checks[ i ];
							const flagged = c.blocking.length > 0 || c.crm.length > 0;
							return (
								<li key={ r._uid } className={ i === selected ? 'is-selected' : '' }>
									<button type="button" className="wcw-rb__list-item" aria-current={ i === selected ? 'true' : undefined } onClick={ () => setSelected( i ) }>
										<span className="wcw-rb__list-label">
											{ r.label.trim() || __( '(unnamed route)', 'whatomate-chat-widget' ) }
											{ flagged && (
												<span className="wcw-rb__flag" title={ __( 'Needs attention', 'whatomate-chat-widget' ) }>
													!<span className="screen-reader-text">{ __( 'Needs attention', 'whatomate-chat-widget' ) }</span>
												</span>
											) }
										</span>
										<span className="wcw-muted wcw-rb__list-meta">{ describe( r ) }</span>
									</button>
									{ i === selected && routes.length > 1 && (
										<MoveButtons
											index={ i }
											count={ routes.length }
											label={ r.label }
											onMove={ ( from, to ) => {
												setRoutes( move( routes, from, to ) );
												setSelected( to );
											} }
										/>
									) }
								</li>
							);
						} ) }
					</ul>
					<Button variant="secondary" onClick={ addRoute }>
						{ __( 'Add route', 'whatomate-chat-widget' ) }
					</Button>
				</nav>

				{ route && (
					<section className="wcw-rb__editor" aria-label={ __( 'Edit route', 'whatomate-chat-widget' ) }>
						<div className="wcw-rb__editor-head">
							<TextControl
								{ ...FIELD }
								label={ __( 'Route name (the button visitors tap)', 'whatomate-chat-widget' ) }
								value={ route.label }
								onChange={ ( label ) => updateRoute( { label } ) }
							/>
							<div className="wcw-rb__editor-actions">
								<Button variant="tertiary" onClick={ duplicate }>
									{ __( 'Duplicate', 'whatomate-chat-widget' ) }
								</Button>
								<Button variant="tertiary" isDestructive onClick={ () => setConfirmDelete( true ) }>
									{ __( 'Delete', 'whatomate-chat-widget' ) }
								</Button>
							</div>
						</div>
						{ checks[ selected ].blocking.length > 0 && (
							<Notice status="warning" isDismissible={ false }>
								<ul className="wcw-rb__issues">
									{ checks[ selected ].blocking.map( ( m ) => (
										<li key={ m }>{ m }</li>
									) ) }
								</ul>
							</Notice>
						) }
						<TabPanel
							key={ route._uid }
							className="wcw-rb__tabs"
							tabs={ [
								{ name: 'conversation', title: __( 'Conversation', 'whatomate-chat-widget' ) },
								{ name: 'ending', title: __( 'Ending', 'whatomate-chat-widget' ) },
								{ name: 'crm', title: checks[ selected ].crm.length ? __( 'CRM !', 'whatomate-chat-widget' ) : __( 'CRM', 'whatomate-chat-widget' ) },
							] }
						>
							{ ( tab ) => {
								if ( tab.name === 'ending' ) {
									return <EndingTab route={ route } update={ updateRoute } />;
								}
								if ( tab.name === 'crm' ) {
									return <CrmTab key={ route._uid } route={ route } update={ updateRoute } fieldsState={ fieldsFor( route ) } loadFields={ loadFields } />;
								}
								return <ConversationTab route={ route } update={ updateRoute } />;
							} }
						</TabPanel>
						{ route.id === '' && (
							<p className="wcw-muted wcw-rb__hint">{ __( 'New route: its ID is set when you save.', 'whatomate-chat-widget' ) }</p>
						) }
					</section>
				) }
			</div>

			{ confirmDelete && route && (
				<ConfirmModal
					title={ __( 'Delete route', 'whatomate-chat-widget' ) }
					message={ sprintf(
						/* translators: %s: route name */
						__( 'Delete "%s"? Visitors will no longer see it once you save. Past submissions from it are kept.', 'whatomate-chat-widget' ),
						route.label
					) }
					confirmLabel={ __( 'Delete', 'whatomate-chat-widget' ) }
					onConfirm={ remove }
					onCancel={ () => setConfirmDelete( false ) }
				/>
			) }
		</div>
	);
}

const root = document.getElementById( 'wcw-routes-app' );
if ( root ) {
	createRoot( root ).render( <RouteBuilder /> );
}
