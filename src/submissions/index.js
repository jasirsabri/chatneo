/**
 * ChatNeo > Submissions, built on WordPress DataViews.
 *
 * Server-side search, filters, sorting and paging through the
 * chatneo/v1 REST API. DataViews comes from the self-contained
 * `@wordpress/dataviews/wp` build, so it doesn't depend on the version of
 * @wordpress/components that the site's WordPress ships.
 */
import { createRoot, useState, useEffect, useCallback, useMemo } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import { addQueryArgs } from '@wordpress/url';
import { dateI18n, getSettings } from '@wordpress/date';
import { Button, Modal, Notice, ExternalLink } from '@wordpress/components';
import { DataViews } from '@wordpress/dataviews/wp';

// DataViews' own stylesheet is copied to build/dataviews.css and enqueued
// from PHP (see tools/copy-dataviews-css.js for why).
import './style.css';

const config = window.wcwSubmissions || {};
const MAX_BATCH = 20;

const STATUS = {
	failed: __( 'Not sent', 'whatomate-chat-widget' ),
	sent: __( 'Sent', 'whatomate-chat-widget' ),
	not_set_up: __( 'CRM not set up', 'whatomate-chat-widget' ),
	unfinished: __( 'Unfinished', 'whatomate-chat-widget' ),
};

const ENDING = {
	whatsapp: __( 'WhatsApp', 'whatomate-chat-widget' ),
	direct_message: __( 'Contact message', 'whatomate-chat-widget' ),
};

/** Short date ("Dec 19, 2026 8:01 pm") in the site's time format. */
function formatDate( iso ) {
	return iso ? dateI18n( 'M j, Y ' + getSettings().formats.time, iso ) : '';
}

/** Only link to plain web addresses; anything else stays text. */
function isWebUrl( value ) {
	return /^https?:\/\//i.test( String( value || '' ) );
}

function chunk( list, size ) {
	const out = [];
	for ( let i = 0; i < list.length; i += size ) {
		out.push( list.slice( i, i + size ) );
	}
	return out;
}

function StatusBadge( { item } ) {
	return (
		<span className={ `wcw-badge wcw-badge--${ item.status }` }>
			{ STATUS[ item.status ] || item.status }
		</span>
	);
}

function StatusCell( { item } ) {
	return (
		<div className="wcw-status-cell">
			<StatusBadge item={ item } />
			{ item.status === 'failed' && item.crm_error && (
				<span className="wcw-status-cell__error">{ item.crm_error }</span>
			) }
		</div>
	);
}

function AnswersCell( { item } ) {
	const entries = Object.entries( item.answers || {} ).filter( ( [ , v ] ) => v !== '' );
	if ( ! entries.length ) {
		return <span className="wcw-muted">—</span>;
	}
	const shown = entries.slice( 0, 3 );
	return (
		<ul className="wcw-answers">
			{ shown.map( ( [ key, value ] ) => (
				<li key={ key }>
					<span className="wcw-answers__key">{ key }:</span> { String( value ) }
				</li>
			) ) }
			{ entries.length > shown.length && (
				<li className="wcw-muted">
					{ sprintf(
						/* translators: %d: number of further answers */
						__( '+%d more', 'whatomate-chat-widget' ),
						entries.length - shown.length
					) }
				</li>
			) }
		</ul>
	);
}

/** Resend items to their CRM, 20 at a time. */
async function retryItems( ids ) {
	const totals = { sent: 0, not_sent: 0, skipped: 0, results: [] };
	for ( const batch of chunk( ids, MAX_BATCH ) ) {
		const res = await apiFetch( {
			path: '/chatneo/v1/submissions/retry',
			method: 'POST',
			data: { ids: batch },
		} );
		totals.sent += res.sent;
		totals.not_sent += res.not_sent;
		totals.skipped += res.skipped;
		totals.results.push( ...res.results );
	}
	return totals;
}

function retryMessage( totals ) {
	const parts = [];
	if ( totals.sent ) {
		parts.push(
			sprintf(
				/* translators: %d: number of submissions */
				_n( '%d submission sent to the CRM.', '%d submissions sent to the CRM.', totals.sent, 'whatomate-chat-widget' ),
				totals.sent
			)
		);
	}
	if ( totals.not_sent ) {
		parts.push(
			sprintf(
				/* translators: %d: number of submissions */
				_n( '%d could not be sent; its CRM column shows why.', '%d could not be sent; the CRM column shows why for each.', totals.not_sent, 'whatomate-chat-widget' ),
				totals.not_sent
			)
		);
	}
	if ( totals.skipped ) {
		parts.push(
			sprintf(
				/* translators: %d: number of submissions */
				_n( '%d skipped (unfinished, already sent, or no CRM set up).', '%d skipped (unfinished, already sent, or no CRM set up).', totals.skipped, 'whatomate-chat-widget' ),
				totals.skipped
			)
		);
	}
	return {
		status: totals.not_sent ? 'warning' : 'success',
		message: parts.join( ' ' ),
	};
}

function ConfirmDelete( { items, closeModal, onActionPerformed, onDone } ) {
	const [ busy, setBusy ] = useState( false );
	const run = async () => {
		setBusy( true );
		let deleted = 0;
		try {
			for ( const batch of chunk( items.map( ( i ) => i.id ), MAX_BATCH ) ) {
				const res = await apiFetch( {
					path: '/chatneo/v1/submissions/delete',
					method: 'POST',
					data: { ids: batch },
				} );
				deleted += res.deleted;
			}
			onDone( {
				status: 'success',
				message: sprintf(
					/* translators: %d: number of submissions */
					_n( '%d submission deleted.', '%d submissions deleted.', deleted, 'whatomate-chat-widget' ),
					deleted
				),
			} );
		} catch ( error ) {
			onDone( { status: 'error', message: error.message || __( 'Could not delete.', 'whatomate-chat-widget' ) } );
		}
		closeModal?.();
		onActionPerformed?.( items );
	};

	return (
		<div className="wcw-confirm">
			<p>
				{ sprintf(
					/* translators: %d: number of submissions */
					_n( 'Delete %d submission? This cannot be undone.', 'Delete %d submissions? This cannot be undone.', items.length, 'whatomate-chat-widget' ),
					items.length
				) }
			</p>
			<div className="wcw-confirm__buttons">
				<Button variant="tertiary" onClick={ closeModal } disabled={ busy } accessibleWhenDisabled>
					{ __( 'Cancel', 'whatomate-chat-widget' ) }
				</Button>
				<Button variant="primary" isDestructive onClick={ run } isBusy={ busy } disabled={ busy } accessibleWhenDisabled>
					{ __( 'Delete', 'whatomate-chat-widget' ) }
				</Button>
			</div>
		</div>
	);
}

function DetailsModal( { item, onClose, onRetried } ) {
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );

	const retry = async () => {
		setBusy( true );
		setError( '' );
		try {
			const totals = await retryItems( [ item.id ] );
			const result = totals.results[ 0 ];
			if ( result && result.item ) {
				onRetried( result.item );
			}
			// A refused push comes back as the updated record, whose error
			// the CRM box already shows; only say more when there is none.
			if ( ! result ) {
				setError( __( 'Could not send.', 'whatomate-chat-widget' ) );
			} else if ( ! result.success && ! result.item ) {
				setError( result.error || __( 'Could not send.', 'whatomate-chat-widget' ) );
			}
		} catch ( e ) {
			setError( e.message || __( 'Could not send.', 'whatomate-chat-widget' ) );
		}
		setBusy( false );
	};

	const answers = Object.entries( item.answers || {} ).filter( ( [ , v ] ) => v !== '' );

	return (
		<Modal title={ item.name } onRequestClose={ onClose } size="medium" className="wcw-details">
			<p className="wcw-muted">
				{ item.route_label } · { formatDate( item.date ) }
			</p>

			<h2 className="wcw-details__heading">{ __( 'CRM', 'whatomate-chat-widget' ) }</h2>
			<div className={ `wcw-details__crm wcw-details__crm--${ item.status }` }>
				<StatusBadge item={ item } />
				{ item.status === 'sent' && (
					<p>
						{ item.crm_connector &&
							sprintf(
								/* translators: %s: CRM name, e.g. ERPNext CRM */
								__( 'Sent to %s.', 'whatomate-chat-widget' ),
								item.crm_connector
							) }{ ' ' }
						{ item.crm_record_url && isWebUrl( item.crm_record_url ) && (
							<ExternalLink href={ item.crm_record_url }>
								{ sprintf(
									/* translators: %s: CRM record ID */
									__( 'Open %s', 'whatomate-chat-widget' ),
									item.crm_record_id
								) }
							</ExternalLink>
						) }
					</p>
				) }
				{ item.status === 'failed' && <p className="wcw-details__error">{ item.crm_error }</p> }
				{ item.status === 'failed' && item.crm_attempts > 0 && (
					<p className="wcw-muted">
						{ sprintf(
							/* translators: %d: number of tries */
							_n( 'Tried %d time.', 'Tried %d times.', item.crm_attempts, 'whatomate-chat-widget' ),
							item.crm_attempts
						) }{ ' ' }
						{ item.auto_retry
							? __( 'ChatNeo will try again by itself.', 'whatomate-chat-widget' )
							: __( 'No more automatic tries for this one. Resend it by hand once the cause is fixed.', 'whatomate-chat-widget' ) }
					</p>
				) }
				{ item.status !== 'sent' && item.status !== 'failed' && item.retry_blocker && (
					<p>{ item.retry_blocker }</p>
				) }
				{ item.can_retry && (
					<Button variant="primary" onClick={ retry } isBusy={ busy } disabled={ busy } accessibleWhenDisabled>
						{ item.status === 'failed'
							? __( 'Retry now', 'whatomate-chat-widget' )
							: __( 'Send to CRM', 'whatomate-chat-widget' ) }
					</Button>
				) }
				{ error && <p className="wcw-details__error">{ error }</p> }
			</div>

			<h2 className="wcw-details__heading">{ __( 'Answers', 'whatomate-chat-widget' ) }</h2>
			{ answers.length ? (
				<dl className="wcw-details__list">
					{ answers.map( ( [ key, value ] ) => (
						<div key={ key }>
							<dt>{ key }</dt>
							<dd>{ String( value ) }</dd>
						</div>
					) ) }
				</dl>
			) : (
				<p className="wcw-muted">{ __( 'No answers yet.', 'whatomate-chat-widget' ) }</p>
			) }

			<h2 className="wcw-details__heading">{ __( 'Conversation', 'whatomate-chat-widget' ) }</h2>
			<dl className="wcw-details__list">
				<div>
					<dt>{ __( 'Ending', 'whatomate-chat-widget' ) }</dt>
					<dd>{ ENDING[ item.ending ] || __( 'Did not finish', 'whatomate-chat-widget' ) }</dd>
				</div>
				{ item.outcome && (
					<div>
						<dt>{ __( 'Message', 'whatomate-chat-widget' ) }</dt>
						<dd className="wcw-pre">{ item.outcome }</dd>
					</div>
				) }
				{ item.page_url && (
					<div>
						<dt>{ __( 'Started on', 'whatomate-chat-widget' ) }</dt>
						<dd>{ isWebUrl( item.page_url ) ? <ExternalLink href={ item.page_url }>{ item.page_url }</ExternalLink> : item.page_url }</dd>
					</div>
				) }
				{ item.visited_pages.length > 0 && (
					<div>
						<dt>{ __( 'Pages visited', 'whatomate-chat-widget' ) }</dt>
						<dd>
							<ol className="wcw-details__pages">
								{ item.visited_pages.map( ( url, i ) => (
									<li key={ i }>{ url }</li>
								) ) }
							</ol>
						</dd>
					</div>
				) }
			</dl>
		</Modal>
	);
}

function filterValue( view, field ) {
	const f = ( view.filters || [] ).find( ( x ) => x.field === field && x.operator === 'is' );
	return f && f.value ? String( f.value ) : '';
}

function SubmissionsApp() {
	const [ view, setView ] = useState( {
		type: 'table',
		perPage: 20,
		page: 1,
		search: '',
		sort: { field: 'date', direction: 'desc' },
		filters: config.initialStatus ? [ { field: 'status', operator: 'is', value: config.initialStatus } ] : [],
		titleField: 'name',
		// Route and date sit under the name so the table fits a laptop
		// screen beside the WordPress menu. Route is still a filter, date is
		// still the sort, and both columns can be switched on in View options.
		descriptionField: 'summary',
		fields: [ 'answers', 'status' ],
		layout: {
			styles: {
				answers: { minWidth: 180, maxWidth: 260 },
				status: { minWidth: 120, maxWidth: 220 },
				date: { minWidth: 130 },
			},
		},
	} );
	const [ items, setItems ] = useState( [] );
	const [ total, setTotal ] = useState( 0 );
	const [ loading, setLoading ] = useState( true );
	const [ notice, setNotice ] = useState( null );
	const [ detail, setDetail ] = useState( null );
	const [ reloadKey, setReloadKey ] = useState( 0 );

	const query = useMemo(
		() => ( {
			page: view.page || 1,
			per_page: view.perPage || 20,
			search: view.search || '',
			route: filterValue( view, 'route' ),
			status: filterValue( view, 'status' ),
			orderby: view.sort && view.sort.field === 'name' ? 'name' : 'date',
			order: view.sort && view.sort.direction === 'asc' ? 'asc' : 'desc',
		} ),
		[ view ]
	);

	useEffect( () => {
		let cancelled = false;
		setLoading( true );
		apiFetch( { path: addQueryArgs( '/chatneo/v1/submissions', query ), parse: false } )
			.then( ( response ) =>
				response.json().then( ( data ) => {
					if ( ! cancelled ) {
						setItems( data );
						setTotal( parseInt( response.headers.get( 'X-WP-Total' ), 10 ) || 0 );
					}
				} )
			)
			.catch( ( error ) => {
				if ( ! cancelled ) {
					setNotice( { status: 'error', message: error.message || __( 'Could not load submissions.', 'whatomate-chat-widget' ) } );
				}
			} )
			.finally( () => ! cancelled && setLoading( false ) );
		return () => {
			cancelled = true;
		};
	}, [ query, reloadKey ] );

	const reload = useCallback( () => setReloadKey( ( k ) => k + 1 ), [] );

	const replaceItem = useCallback( ( updated ) => {
		setItems( ( list ) => list.map( ( i ) => ( i.id === updated.id ? updated : i ) ) );
		setDetail( ( d ) => ( d && d.id === updated.id ? updated : d ) );
	}, [] );

	const fields = useMemo(
		() => [
			{
				id: 'name',
				label: __( 'Name', 'whatomate-chat-widget' ),
				enableHiding: false,
				enableGlobalSearch: true,
				filterBy: false,
				render: ( { item } ) => item.name,
			},
			{
				id: 'route',
				label: __( 'Route', 'whatomate-chat-widget' ),
				getValue: ( { item } ) => item.route_id,
				render: ( { item } ) => item.route_label,
				elements: config.routes || [],
				filterBy: { operators: [ 'is' ] },
				enableSorting: false,
			},
			{
				id: 'summary',
				label: __( 'Route and date', 'whatomate-chat-widget' ),
				render: ( { item } ) => `${ item.route_label } · ${ formatDate( item.date ) }`,
				enableSorting: false,
				enableHiding: false,
				filterBy: false,
			},
			{
				id: 'answers',
				label: __( 'Answers', 'whatomate-chat-widget' ),
				render: AnswersCell,
				enableSorting: false,
				filterBy: false,
			},
			{
				id: 'status',
				label: __( 'CRM', 'whatomate-chat-widget' ),
				getValue: ( { item } ) => item.status,
				render: StatusCell,
				elements: Object.entries( STATUS ).map( ( [ value, label ] ) => ( { value, label } ) ),
				filterBy: { operators: [ 'is' ] },
				enableSorting: false,
			},
			{
				id: 'ending',
				label: __( 'Ending', 'whatomate-chat-widget' ),
				render: ( { item } ) => ENDING[ item.ending ] || __( 'Unfinished', 'whatomate-chat-widget' ),
				enableSorting: false,
				filterBy: false,
			},
			{
				id: 'date',
				label: __( 'Date', 'whatomate-chat-widget' ),
				render: ( { item } ) => formatDate( item.date ),
				filterBy: false,
			},
		],
		[]
	);

	const actions = useMemo( () => {
		const list = [
			{
				id: 'details',
				label: __( 'View details', 'whatomate-chat-widget' ),
				// Not primary: clicking the name opens details too, and a
				// primary text button costs ~110px of table width.
				callback: ( selected ) => setDetail( selected[ 0 ] ),
			},
			{
				id: 'retry',
				label: __( 'Send to CRM', 'whatomate-chat-widget' ),
				supportsBulk: true,
				isEligible: ( item ) => !! item.can_retry,
				callback: async ( selected ) => {
					setNotice( { status: 'info', message: __( 'Sending…', 'whatomate-chat-widget' ) } );
					try {
						const totals = await retryItems( selected.map( ( i ) => i.id ) );
						totals.results.forEach( ( r ) => r.item && replaceItem( r.item ) );
						setNotice( retryMessage( totals ) );
					} catch ( error ) {
						setNotice( { status: 'error', message: error.message || __( 'Could not send.', 'whatomate-chat-widget' ) } );
					}
				},
			},
		];
		if ( config.canManage ) {
			list.push( {
				id: 'delete',
				label: __( 'Delete', 'whatomate-chat-widget' ),
				isDestructive: true,
				supportsBulk: true,
				modalHeader: __( 'Delete submissions', 'whatomate-chat-widget' ),
				RenderModal: ( props ) => (
					<ConfirmDelete
						{ ...props }
						onDone={ ( n ) => {
							setNotice( n );
							reload();
						} }
					/>
				),
			} );
		}
		return list;
	}, [ replaceItem, reload ] );

	const exportUrl = addQueryArgs( config.exportUrl || '', {
		route: query.route || undefined,
		status: query.status || undefined,
		search: query.search || undefined,
		orderby: query.orderby,
		order: query.order,
	} );

	return (
		<>
			{ notice && (
				<Notice status={ notice.status } onRemove={ () => setNotice( null ) } className="wcw-notice">
					{ notice.message }
				</Notice>
			) }
			<div className="wcw-dataviews">
				<DataViews
					view={ view }
					onChangeView={ setView }
					fields={ fields }
					data={ items }
					actions={ actions }
					isLoading={ loading }
					getItemId={ ( item ) => String( item.id ) }
					paginationInfo={ { totalItems: total, totalPages: Math.max( 1, Math.ceil( total / ( view.perPage || 20 ) ) ) } }
					defaultLayouts={ { table: {} } }
					searchLabel={ __( 'Search names and answers', 'whatomate-chat-widget' ) }
					isItemClickable={ () => true }
					onClickItem={ ( item ) => setDetail( item ) }
					header={
						<Button variant="secondary" size="compact" href={ exportUrl }>
							{ __( 'Export CSV', 'whatomate-chat-widget' ) }
						</Button>
					}
				/>
			</div>
			{ detail && <DetailsModal item={ detail } onClose={ () => setDetail( null ) } onRetried={ replaceItem } /> }
		</>
	);
}

const root = document.getElementById( 'wcw-submissions-app' );
if ( root ) {
	createRoot( root ).render( <SubmissionsApp /> );
}
